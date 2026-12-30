<?php

declare(strict_types=1);

/*
 * This file is part of the Thelia package.
 * http://www.thelia.net
 *
 * (c) OpenStudio <info@thelia.net>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Thelia\Tests\Integration\OrderApproval;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Lock\LockFactory;
use Thelia\Domain\Cart\Exception\CartPricesChangedException;
use Thelia\Domain\Cart\Service\CartLinePricer;
use Thelia\Domain\OrderApproval\OrderApprovalActor;
use Thelia\Domain\OrderApproval\OrderApprovalStatus;
use Thelia\Domain\OrderApproval\Service\OrderApprovalAccess;
use Thelia\Domain\OrderApproval\Service\OrderApprovalCoupons;
use Thelia\Domain\OrderApproval\Service\OrderApprovalDecider;
use Thelia\Domain\OrderApproval\Service\OrderApprovalExpiry;
use Thelia\Domain\OrderApproval\Service\OrderApprovalHistory;
use Thelia\Domain\OrderApproval\Service\OrderApprovalLineInspector;
use Thelia\Domain\OrderApproval\Service\OrderApprovalNotifier;
use Thelia\Domain\OrderApproval\Service\OrderApprovalPlacement;
use Thelia\Domain\Pricing\CustomerPrice\CustomerPriceContextInterface;
use Thelia\Model\Cart;
use Thelia\Model\CartItem;
use Thelia\Model\CartItemQuery;
use Thelia\Model\CartQuery;
use Thelia\Model\Customer;

/**
 * An approved cart the buyer changed is an ordinary cart again: it leaves the prices of its approval
 * for those of the day, in a shop where no customer group prices anything too.
 */
final class OrderApprovalChangedCartPriceTest extends OrderApprovalTestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function todaysPrices(): iterable
    {
        yield 'the price went up' => ['500.000000'];
        yield 'the price went down' => ['210.000000'];
    }

    #[DataProvider('todaysPrices')]
    public function testAChangedCartIsPricedAgainAndTheBuyerIsTold(string $price): void
    {
        [$buyer, $cart] = $this->approvedCartWhosePriceMoved($price);
        $this->lineOf($cart)->setQuantity(2)->save($this->getPropelConnection());

        try {
            $this->checkout($this->reread($cart), $buyer);
            self::fail('The changed cart was judged at the prices of its approval.');
        } catch (CartPricesChangedException) {
        }

        self::assertSame($price, $this->lineOf($cart)->getPrice());
        self::assertEqualsWithDelta(2 * (float) $price, (float) $this->submit($this->reread($cart), $buyer)->getTotalAmount(), 0.0001);
    }

    public function testACartHoldingWhatWasApprovedKeepsItsPrices(): void
    {
        [$buyer, $cart] = $this->approvedCartWhosePriceMoved('500.000000');

        self::assertSame(300.0, (float) $this->place($this->reread($cart), $buyer)->getTotalAmount());
    }

    public function testAChangedCartLeftForAnotherOneIsPricedAgainToo(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $request = $this->submit($this->readyCart($buyer, '300'), $buyer);
        $this->accept($request, $approver);
        $changed = $this->resume($request, $buyer);
        $this->theCatalogAsks('500.000000', $changed);
        $this->lineOf($changed)->setQuantity(2)->save($this->getPropelConnection());

        $rebuilt = $this->resume($request, $buyer);

        self::assertNotSame($changed->getId(), $rebuilt->getId());
        self::assertSame('300.000000', $this->lineOf($rebuilt)->getPrice(), 'What was approved.');
        self::assertSame('500.000000', $this->lineOf($changed)->getPrice(), 'An ordinary cart, which the session may take back.');
    }

    #[DataProvider('todaysPrices')]
    public function testTheCartOfAClosedRequestIsPricedAtTodaysPrices(string $price): void
    {
        [, $cart] = $this->approvedCartWhosePriceMoved($price);

        $this->getService(OrderApprovalDecider::class)->cancel((int) $cart->getOrderApprovalRequestId(), OrderApprovalActor::system(), 'No longer needed.');

        $cart->reload();
        self::assertNull($cart->getOrderApprovalRequestId());
        self::assertSame($price, $this->lineOf($cart)->getPrice());
    }

    public function testARequestIsClosedEvenWhenItsCartCannotBePriced(): void
    {
        [, $cart] = $this->approvedCartWhosePriceMoved('500.000000');
        $requestId = (int) $cart->getOrderApprovalRequestId();
        $prices = $this->createStub(CustomerPriceContextInterface::class);
        $prices->method('resolve')->willThrowException(new \RuntimeException('The prices cannot be read.'));

        $request = (new OrderApprovalDecider(
            $this->getService(LockFactory::class),
            $this->getService(OrderApprovalAccess::class),
            $this->getService(OrderApprovalExpiry::class),
            $this->getService(OrderApprovalLineInspector::class),
            $this->getService(OrderApprovalHistory::class),
            $this->getService(OrderApprovalNotifier::class),
            $this->dispatcher,
            new NativeClock(),
            new OrderApprovalPlacement($this->getService(OrderApprovalHistory::class), $this->getService(OrderApprovalCoupons::class), null, new CartLinePricer($prices)),
        ))->cancel($requestId, OrderApprovalActor::system(), 'No longer needed.');

        self::assertSame(OrderApprovalStatus::Cancelled->value, $request->getStatus());
        $cart->reload();
        self::assertNull($cart->getOrderApprovalRequestId());
    }

    /**
     * @return array{Customer, Cart}
     */
    private function approvedCartWhosePriceMoved(string $price): array
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $request = $this->submit($this->readyCart($buyer, '300'), $buyer);
        $this->accept($request, $approver);
        $cart = $this->resume($request, $buyer);
        $this->theCatalogAsks($price, $cart);

        return [$buyer, $cart];
    }

    private function lineOf(Cart $cart): CartItem
    {
        $line = CartItemQuery::create()->filterByCartId($cart->getId())->findOne($this->getPropelConnection()) ?? self::fail('The cart is empty.');
        $line->reload();

        return $line;
    }

    private function reread(Cart $cart): Cart
    {
        $cart->clearCartItems();
        $cart->reload();

        return CartQuery::create()->findPk($cart->getId()) ?? self::fail('The cart is gone.');
    }
}
