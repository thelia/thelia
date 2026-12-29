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

namespace Thelia\Tests\Integration\Quote\Acceptance;

use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Lock\LockFactory;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Condition\ConditionCollection;
use Thelia\Condition\ConditionFactory;
use Thelia\Condition\Operators;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Domain\Checkout\Exception\OrderApprovalRequestedException;
use Thelia\Domain\OrderApproval\OrderApprovalActor;
use Thelia\Domain\OrderApproval\Service\OrderApprovalDecider;
use Thelia\Domain\OrderApproval\Service\OrderApprovalHistory;
use Thelia\Domain\OrderApproval\Service\OrderApprovalLineInspector;
use Thelia\Domain\OrderApproval\Service\OrderApprovalLinks;
use Thelia\Domain\OrderApproval\Service\OrderApprovalPlacement;
use Thelia\Domain\OrderApproval\Service\OrderApprovalResumer;
use Thelia\Domain\Quote\Cart\QuoteCartSwitcher;
use Thelia\Domain\Quote\Enum\QuoteState;
use Thelia\Domain\Quote\Exception\QuoteAlreadyOrderedException;
use Thelia\Model\Cart;
use Thelia\Model\CartItemQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Country;
use Thelia\Model\Customer;
use Thelia\Model\OrderApprovalRequest;
use Thelia\Model\OrderApprovalRequestCouponQuery;
use Thelia\Model\OrderQuery;
use Thelia\Model\Quote;

/**
 * A quote whose order an approver has to see first: it stays the order of the quote all the way,
 * through the request, the cart rebuilt from it and the payments that fail.
 */
final class QuoteOrderApprovalTest extends QuoteAcceptanceTestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function modesThatTakeAQuote(): iterable
    {
        yield 'next to the ordinary orders' => ['alongside'];
        yield 'instead of the ordinary orders' => ['only'];
    }

    #[DataProvider('modesThatTakeAQuote')]
    public function testTheApprovedOrderIsTheOrderOfTheQuote(string $quoteMode): void
    {
        ConfigQuery::write('quote_mode', $quoteMode);
        ConfigQuery::resetCache();
        [$quote, $buyer, $approver] = $this->quoteOverTheLimitOfItsBuyer();
        $request = $this->submit($this->quotes->accept($quote, $buyer, 2));
        self::assertSame('1620.000000', $request->getTotalAmount());

        $rebuilt = $this->approveAndResume($request, $approver, $buyer);
        self::assertSame(2, $rebuilt->getQuoteRevision(), 'the revision that was accepted, whatever the shop writes next');
        $order = $this->pay($rebuilt, $buyer);

        self::assertSame($quote->getId(), $order->getQuoteId());
        self::assertSame(1620.0, round($order->getTotalAmount(), 2), 'what was negotiated, and what the approver saw');
        self::assertSame(QuoteState::Ordered->value, $this->reread($quote)->getState());
        self::assertSame((int) $order->getId(), (int) $this->fresh($request)->getOrderId());
    }

    public function testAQuoteSentToTheApproverTwiceGivesOneOrder(): void
    {
        [$quote, $buyer, $approver] = $this->quoteOverTheLimitOfItsBuyer();
        $first = $this->submit($this->quotes->accept($quote, $buyer, 2));
        $second = $this->submit($this->quotes->accept($quote, $buyer, 2));
        $firstCart = $this->approveAndResume($first, $approver, $buyer);
        $secondCart = $this->approveAndResume($second, $approver, $buyer);
        $this->pay($firstCart, $buyer);

        try {
            $this->pay($secondCart, $buyer);
            self::fail('A quote gave two orders.');
        } catch (QuoteAlreadyOrderedException) {
        }

        self::assertSame(1, OrderQuery::create()->filterByQuoteId($quote->getId())->count());
        self::assertSame(0, OrderQuery::create()->filterByCartId($secondCart->getId())->count());
    }

    public function testThePaymentThatFailsIsTriedAgainWithoutAnotherApprovalNorAnotherQuote(): void
    {
        [$quote, $buyer, $approver] = $this->quoteOverTheLimitOfItsBuyer();
        $request = $this->submit($this->quotes->accept($quote, $buyer, 2));
        $rebuilt = $this->approveAndResume($request, $approver, $buyer);
        $failed = $this->pay($rebuilt, $buyer);
        $failed->setCancelled($this->getService(EventDispatcherInterface::class));
        self::assertSame(QuoteState::Accepted->value, $this->reread($quote)->getState());

        $order = $this->pay($rebuilt, $buyer);

        self::assertNotSame($failed->getId(), $order->getId());
        self::assertSame($quote->getId(), $order->getQuoteId());
        self::assertSame(QuoteState::Ordered->value, $this->reread($quote)->getState());
        self::assertSame((int) $order->getId(), (int) $this->fresh($request)->getOrderId());
    }

    public function testTheBuyerWaitsWithTheirOwnCartAndNotWithTheEmptyCartOfTheQuote(): void
    {
        [$quote, $buyer] = $this->quoteOverTheLimitOfItsBuyer();
        $own = $this->cartOf($buyer, [[$this->product('10', 'Something else'), 1.0, '10']]);
        $quoteCart = $this->quotes->accept($quote, $buyer, 2);
        $session = $this->session();
        $session->setCustomerUser($buyer);
        $session->setSessionCart($own);
        self::assertTrue($this->getService(QuoteCartSwitcher::class)->putInSession($quoteCart, $session));

        $this->submit($quoteCart);

        self::assertSame((int) $own->getId(), (int) $session->get(Session::SESSION_CART_ID_NAME), 'the cart set aside for the quote comes back');
        self::assertNull($this->reloaded($quoteCart)->getQuoteId(), 'the emptied cart is an ordinary cart, which takes lines again');
    }

    public function testThePromoCodeOfTheCartSetAsideIsNotFrozenWithTheQuote(): void
    {
        [$quote, $buyer] = $this->quoteOverTheLimitOfItsBuyer();
        $quoteCart = $this->quotes->accept($quote, $buyer, 2);
        $conditions = new ConditionCollection();
        $conditions[] = $this->getService(ConditionFactory::class)->build('thelia.condition.match_for_x_articles', ['quantity' => Operators::SUPERIOR_OR_EQUAL], ['quantity' => 1]);
        $coupon = $this->fixtures->coupon([
            'code' => 'ASIDE-'.uniqid(),
            'effects' => ['amount' => 7.0],
            'conditions' => $this->getService(ConditionFactory::class)->serializeConditionCollection($conditions),
        ]);
        $session = $this->session();
        $session->setCustomerUser($buyer);
        $session->setSessionCart($this->reloaded($quoteCart));
        $session->setConsumedCoupons([$coupon->getCode()]);

        $request = $this->submit($quoteCart);

        self::assertSame('30.000000', $request->getDiscount(), 'the discount of the quote');
        self::assertSame(0, OrderApprovalRequestCouponQuery::create()->filterByOrderApprovalRequestId($request->getId())->count());
        self::assertSame([$coupon->getCode()], array_values($session->getConsumedCoupons()), 'the buyer keeps the code they typed for their own cart');
    }

    /**
     * @return array{0: Quote, 1: Customer, 2: Customer}
     */
    private function quoteOverTheLimitOfItsBuyer(): array
    {
        $company = $this->company();
        $buyer = $this->buyerOf($company, 'buyer', null, '100');
        $this->fixtures->address($buyer, Country::getDefaultCountry())->setIsDefault(1)->save($this->getPropelConnection());

        return [$this->quotedScenario($buyer)['quote'], $buyer, $this->buyerOf($company, 'approver')];
    }

    private function submit(Cart $cart): OrderApprovalRequest
    {
        try {
            $this->pay($cart);
        } catch (OrderApprovalRequestedException $requested) {
            self::assertSame(0, CartItemQuery::create()->filterByCartId($cart->getId())->count());

            return $requested->request;
        }

        self::fail('The payment did not stop on an approval.');
    }

    private function approveAndResume(OrderApprovalRequest $request, Customer $approver, Customer $buyer): Cart
    {
        $this->getService(OrderApprovalDecider::class)->accept((int) $request->getId(), OrderApprovalActor::customer($approver));
        $links = $this->getService(OrderApprovalLinks::class);

        // Without a client address: the count of the links followed is not what is tested.
        return (new OrderApprovalResumer(
            $links,
            $this->getService(OrderApprovalLineInspector::class),
            $this->getService(OrderApprovalPlacement::class),
            $this->getService(OrderApprovalHistory::class),
            $this->getService(LockFactory::class),
            $this->getService(ClockInterface::class),
            new RequestStack(),
        ))->resume($links->resumeUrl($this->fresh($request)), $buyer);
    }

    private function fresh(OrderApprovalRequest $request): OrderApprovalRequest
    {
        $request->reload();

        return $request;
    }

    private function session(): Session
    {
        $session = $this->getService(RequestStack::class)->getMainRequest()?->getSession();
        self::assertInstanceOf(Session::class, $session);

        return $session;
    }
}
