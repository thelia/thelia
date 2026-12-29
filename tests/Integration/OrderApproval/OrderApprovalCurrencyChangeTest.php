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

use Symfony\Component\HttpFoundation\RequestStack;
use Thelia\Core\Event\Currency\CurrencyChangeEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Domain\Cart\Exception\CartPricesChangedException;
use Thelia\Model\Cart;
use Thelia\Model\CartQuery;
use Thelia\Model\Currency;
use Thelia\Model\ProductPrice;
use Thelia\Model\ProductPriceQuery;

/**
 * A buyer who picks another currency between the approval of an order and its payment.
 */
final class OrderApprovalCurrencyChangeTest extends OrderApprovalTestCase
{
    public function testAnApprovedCartIsPaidInTheCurrencyItWasApprovedIn(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $yen = $this->fixtures->currency(['code' => 'ZYE', 'symbol' => 'Z', 'rate' => 160.0]);
        $request = $this->submit($this->readyCart($buyer, '300', Currency::getDefaultCurrency()), $buyer);
        $this->accept($request, $approver);
        $cart = $this->resume($request, $buyer);

        $this->changeTheCurrencyOfTheVisitor($cart, $yen);
        $order = $this->place($this->reread($cart), $buyer, currency: $yen);

        self::assertSame((int) Currency::getDefaultCurrency()->getId(), (int) $order->getCurrencyId());
        self::assertSame(300.0, (float) $order->getTotalAmount());
        self::assertSame((int) $order->getId(), (int) $this->fresh($request)->getOrderId());
    }

    public function testACartChangedSinceItsApprovalIsPricedInTheCurrencyItIsPaidIn(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $yen = $this->fixtures->currency(['code' => 'ZYE', 'symbol' => 'Z', 'rate' => 160.0]);
        $request = $this->submit($this->readyCart($buyer, '300', Currency::getDefaultCurrency()), $buyer);
        $this->accept($request, $approver);
        $cart = $this->resume($request, $buyer);
        $line = $cart->getCartItems()->getFirst();
        ProductPriceQuery::create()->filterByProductSaleElementsId($line->getProductSaleElementsId())->update(['Price' => '300.000000', 'PromoPrice' => '300.000000']);

        $this->changeTheCurrencyOfTheVisitor($cart, $yen);
        $line->setQuantity(2)->save($this->getPropelConnection());

        try {
            $this->place($this->reread($cart), $buyer, currency: $yen);
            self::fail('The cart was ordered at the figures of another currency.');
        } catch (CartPricesChangedException) {
        }

        $cart = $this->reread($cart);
        self::assertSame((int) $yen->getId(), (int) $cart->getCurrencyId());
        self::assertSame(48000.0, (float) $cart->getCartItems()->getFirst()->getPrice());
        self::assertNull($cart->getOrderApprovalRequestId());
        self::assertSame('96000.000000', $this->submit($cart, $buyer)->getTotalAmount(), 'The limits judge the converted amount.');
    }

    public function testThePostageFollowsTheCurrencyEvenWhenThePriceIsTheSameFigureInBoth(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $yen = $this->fixtures->currency(['code' => 'ZYE', 'symbol' => 'Z', 'rate' => 160.0]);
        $this->carrierPostage = 12.0;
        $request = $this->submit($this->readyCart($buyer, '300', Currency::getDefaultCurrency(), '12'), $buyer);
        $this->accept($request, $approver);
        $cart = $this->resume($request, $buyer);
        $line = $cart->getCartItems()->getFirst();
        (new ProductPrice())
            ->setProductSaleElementsId($line->getProductSaleElementsId())
            ->setCurrencyId($yen->getId())
            ->setPrice('300.000000')
            ->setPromoPrice('300.000000')
            ->setFromDefaultCurrency(false)
            ->save($this->getPropelConnection());
        $line->setQuantity(2)->save($this->getPropelConnection());
        $this->carrierPostage = 1920.0;

        try {
            $this->place($this->reread($cart), $buyer, currency: $yen);
            self::fail('The cart was ordered with the postage of another currency.');
        } catch (CartPricesChangedException) {
        }

        $cart = $this->reread($cart);
        self::assertSame((int) $yen->getId(), (int) $cart->getCurrencyId());
        self::assertSame(1920.0, (float) $cart->getPostage());
    }

    private function reread(Cart $cart): Cart
    {
        $cart->clearCartItems();
        $cart->reload();

        return CartQuery::create()->findPk($cart->getId()) ?? throw new \LogicException('The cart is still there.');
    }

    private function changeTheCurrencyOfTheVisitor(Cart $cart, Currency $currency): void
    {
        $request = $this->getService(RequestStack::class)->getCurrentRequest();
        self::assertNotNull($request);
        $session = $request->getSession();
        self::assertInstanceOf(Session::class, $session);
        $session->setCustomerUser($cart->getCustomer());
        $session->setSessionCart($cart);
        $session->setCurrency($currency);

        try {
            $this->dispatcher->dispatch(new CurrencyChangeEvent($currency, $request), TheliaEvents::CHANGE_DEFAULT_CURRENCY);
        } finally {
            $session->setSessionCart(null);
            $session->setCustomerUser(null);
        }
    }
}
