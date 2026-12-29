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

namespace Thelia\Tests\Integration\Domain\Checkout;

use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\EventDispatcher\Event;
use Thelia\Action\Coupon as CouponAction;
use Thelia\Condition\ConditionCollection;
use Thelia\Condition\ConditionFactory;
use Thelia\Condition\Operators;
use Thelia\Core\Event\Delivery\DeliveryPostageEvent;
use Thelia\Core\Event\Order\OrderPaymentEvent;
use Thelia\Core\Event\Payment\IsValidPaymentEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Domain\Checkout\CheckoutFacade;
use Thelia\Domain\Checkout\DTO\CheckoutDTO;
use Thelia\Domain\Checkout\Exception\MissingConsentException;
use Thelia\Domain\Checkout\Service\ConsentAcceptanceStore;
use Thelia\Domain\Checkout\Service\ConsentProvider;
use Thelia\Model\Area;
use Thelia\Model\AreaDeliveryModule;
use Thelia\Model\Cart;
use Thelia\Model\CartItemQuery;
use Thelia\Model\CartQuery;
use Thelia\Model\Consent;
use Thelia\Model\ConsentQuery;
use Thelia\Model\CountryArea;
use Thelia\Model\ModuleQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderCouponQuery;
use Thelia\Model\OrderPostage;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderStatus;
use Thelia\Model\OrderStatusQuery;
use Thelia\Test\ActionIntegrationTestCase;

/**
 * The order button clicked twice: the browser only shows the answer to the second request, which
 * finds the cart ordered and its consents used up. It is answered what the first one was.
 */
final class RepeatedPlacementTest extends ActionIntegrationTestCase
{
    use ClockSensitiveTrait;

    private const string CONSENT = 'terms-test';

    /** @var list<array{0: string, 1: callable}> */
    private array $registeredListeners = [];

    private int $confirmationEmails = 0;

    private int $payments = 0;

    protected function setUp(): void
    {
        parent::setUp();

        ConsentQuery::create()->find($this->getPropelConnection())->delete($this->getPropelConnection());
        (new Consent())
            ->setCode(self::CONSENT)
            ->setMandatory(1)
            ->setActive(1)
            ->setLocale('en_US')
            ->setTitle('The terms of sale')
            ->save($this->getPropelConnection());
        $this->getService(ConsentProvider::class)->forgetCache();
        $this->getService(ConsentAcceptanceStore::class)->clear();

        $this->listen(TheliaEvents::ORDER_SEND_CONFIRMATION_EMAIL, function (): void {
            ++$this->confirmationEmails;
        });
    }

    protected function tearDown(): void
    {
        foreach ($this->registeredListeners as [$eventName, $listener]) {
            $this->dispatcher->removeListener($eventName, $listener);
        }

        $this->getService(ConsentAcceptanceStore::class)->clear();
        $this->getService(ConsentProvider::class)->forgetCache();
        $this->session()->remove(Session::SESSION_CART_ID_NAME);

        parent::tearDown();
    }

    public function testTheOrderOfACartWithACouponIsPlacedOnce(): void
    {
        $this->answerThePaymentWith(null);
        $cart = $this->cartWithACoupon();
        self::assertSame(5.0, (float) $cart->getDiscount(), 'The coupon is taken off the cart.');

        $this->acceptTheTerms(true);

        self::assertNull($this->pay($cart));
        self::assertTrue($this->facade()->isPlacementRepeated($this->reread($cart)));
        self::assertNull($this->pay($cart), 'The second request goes to the confirmation page too.');

        $order = $this->onlyOrderOf($cart);
        self::assertFalse($order->isCancelled(false));
        self::assertSame(5.0, (float) $order->getDiscount());
        self::assertSame(1, OrderCouponQuery::create()->filterByOrderId($order->getId())->count());
        self::assertSame(1, $this->confirmationEmails);
        self::assertSame(1, $this->payments, 'The payment module is asked once.');
    }

    public function testTheBuyerIsSentToTheSamePaymentPage(): void
    {
        $this->answerThePaymentWith(static fn (int $call): Response => new RedirectResponse('https://psp.example.com/pay/'.$call));
        $cart = $this->cart();
        $this->acceptTheTerms(true);

        $this->pay($cart);
        $second = $this->pay($cart);

        self::assertInstanceOf(RedirectResponse::class, $second);
        self::assertSame('https://psp.example.com/pay/1', $second->getTargetUrl());
        self::assertSame(1, $this->payments);
        $this->onlyOrderOf($cart);
    }

    public function testThePaymentFormIsAnsweredAgain(): void
    {
        $this->answerThePaymentWith(static fn (int $call): Response => new Response('<form>'.$call.'</form>'));
        $cart = $this->cart();
        $this->acceptTheTerms(true);

        $this->pay($cart);
        $second = $this->pay($cart);

        self::assertSame('<form>1</form>', $second?->getContent());
        self::assertSame(200, $second->getStatusCode());
        self::assertSame(1, $this->payments);
    }

    public function testAnErrorPageOfThePaymentModuleIsNotGivenAgainToABuyerWhoTriesAgain(): void
    {
        ConsentQuery::create()->update(['Active' => 0], $this->getPropelConnection());
        $this->getService(ConsentProvider::class)->forgetCache();
        $this->answerThePaymentWith(static fn (int $call): Response => new Response(1 === $call ? 'The provider does not answer.' : '<form></form>'));
        $cart = $this->cart();

        self::assertSame('The provider does not answer.', $this->pay($cart)?->getContent());
        self::mockTime('+10 seconds');

        self::assertSame('<form></form>', $this->pay($cart)?->getContent());
    }

    public function testTheBuyerIsStillSentToTheSamePaymentPageTenSecondsLater(): void
    {
        $this->answerThePaymentWith(static fn (int $call): Response => new RedirectResponse('https://psp.example.com/pay/'.$call));
        $cart = $this->cart();
        $this->acceptTheTerms(true);
        $this->pay($cart);
        self::mockTime('+10 seconds');

        $second = $this->pay($cart);

        self::assertInstanceOf(RedirectResponse::class, $second);
        self::assertSame('https://psp.example.com/pay/1', $second->getTargetUrl());
    }

    public function testACartChangedSinceIsAskedForItsConsentsAgain(): void
    {
        $this->answerThePaymentWith(null);
        $cart = $this->cart();
        $this->acceptTheTerms(true);
        $this->pay($cart);

        CartItemQuery::create()->findOneByCartId($cart->getId())?->setQuantity(3)->save($this->getPropelConnection());

        $this->expectException(MissingConsentException::class);
        $this->pay($cart);
    }

    public function testAConsentDeclinedSinceIsRefused(): void
    {
        $this->answerThePaymentWith(null);
        $cart = $this->cart();
        $this->acceptTheTerms(true);
        $this->pay($cart);
        $this->acceptTheTerms(false);

        $this->expectException(MissingConsentException::class);
        $this->pay($cart);
    }

    public function testABuyerWhoAcceptsTheTermsAgainPaysAgain(): void
    {
        $this->answerThePaymentWith(static fn (int $call): Response => new RedirectResponse('https://psp.example.com/pay/'.$call));
        $cart = $this->cart();
        $this->acceptTheTerms(true);
        $this->pay($cart);
        $this->acceptTheTerms(true);

        $second = $this->pay($cart);

        self::assertInstanceOf(RedirectResponse::class, $second);
        self::assertSame('https://psp.example.com/pay/2', $second->getTargetUrl());
    }

    public function testABuyerBackLaterIsAskedForTheirConsentsAgain(): void
    {
        $this->answerThePaymentWith(null);
        $cart = $this->cart();
        $this->acceptTheTerms(true);
        $this->pay($cart);
        self::mockTime('+2 minutes');

        $this->expectException(MissingConsentException::class);
        $this->pay($cart);
    }

    public function testAPaidOrderIsNotAnsweredAgain(): void
    {
        $this->answerThePaymentWith(null);
        $cart = $this->cart();
        $this->acceptTheTerms(true);
        $this->pay($cart);
        $this->onlyOrderOf($cart)
            ->setStatusId((int) OrderStatusQuery::create()->findOneByCode(OrderStatus::CODE_PAID)?->getId())
            ->save($this->getPropelConnection());

        self::assertFalse($this->facade()->isPlacementRepeated($this->reread($cart)));
    }

    public function testAConsentNeverGivenIsStillRefused(): void
    {
        $this->expectException(MissingConsentException::class);

        $this->pay($this->cart());
    }

    private function facade(): CheckoutFacade
    {
        return $this->getService(CheckoutFacade::class);
    }

    private function pay(Cart $cart): ?Response
    {
        return $this->facade()->pay(new CheckoutDTO($this->reread($cart)));
    }

    /** The cart as another request reads it. */
    private function reread(Cart $cart): Cart
    {
        return CartQuery::create()->findPk($cart->getId()) ?? self::fail('The cart is gone.');
    }

    private function onlyOrderOf(Cart $cart): Order
    {
        $orders = OrderQuery::create()->filterByCartId($cart->getId())->find($this->getPropelConnection());
        self::assertCount(1, $orders, 'One order, cancelled ones included.');

        return $orders->getFirst();
    }

    private function cartWithACoupon(): Cart
    {
        $cart = $this->cart();
        $conditions = new ConditionCollection();
        $conditions[] = $this->getService(ConditionFactory::class)->build('thelia.condition.match_for_x_articles', ['quantity' => Operators::SUPERIOR_OR_EQUAL], ['quantity' => 1]);
        $coupon = $this->factory->coupon(['conditions' => $this->getService(ConditionFactory::class)->serializeConditionCollection($conditions)]);

        $this->session()->setConsumedCoupons([$coupon->getCode()]);
        $this->getService(CouponAction::class)->updateOrderDiscount(new Event(), 'test.recompute', $this->dispatcher);

        return $this->reread($cart);
    }

    private function cart(): Cart
    {
        $delivery = ModuleQuery::create()->findOneByCode('CustomDelivery') ?? self::fail('No delivery module installed: run bin/test-prepare.');
        $payment = ModuleQuery::create()->findOneByCode('Cheque') ?? self::fail('No payment module installed: run bin/test-prepare.');
        $country = $this->factory->country();

        $area = (new Area())->setName('Repeated placement test area');
        $area->save($this->getPropelConnection());
        (new CountryArea())->setAreaId($area->getId())->setCountryId($country->getId())->save($this->getPropelConnection());
        (new AreaDeliveryModule())->setAreaId($area->getId())->setDeliveryModuleId($delivery->getId())->save($this->getPropelConnection());

        $this->listen(TheliaEvents::MODULE_DELIVERY_GET_POSTAGE, static function (DeliveryPostageEvent $event): void {
            $event->setValidModule(true);
            $event->setPostage(new OrderPostage(0.0, 0.0, 'VAT'));
            $event->stopPropagation();
        }, 512);
        $this->listen(TheliaEvents::MODULE_PAYMENT_IS_VALID, static function (IsValidPaymentEvent $event): void {
            $event->setValidModule(true);
            $event->stopPropagation();
        }, 512);

        $customer = $this->factory->customer($this->factory->customerTitle());
        $address = $this->factory->address($customer, $country);
        $cart = $this->factory->cart($customer);
        $this->factory->cartItem($cart, $this->factory->product($this->factory->category(), $this->factory->taxRule(), $this->factory->currency(), ['baseQuantity' => 100, 'basePrice' => 50.0]));
        $cart
            ->setAddressDeliveryId($this->factory->cartAddress($address, $country)->getId())
            ->setAddressInvoiceId($this->factory->cartAddress($address, $country)->getId())
            ->setDeliveryModuleId($delivery->getId())
            ->setPaymentModuleId($payment->getId())
            ->setPostage('0')
            ->setPostageTax('0')
            ->save($this->getPropelConnection());

        $session = $this->session();
        $session->setCustomerUser($customer);
        $session->setSessionCart($cart);
        $session->setCurrency($this->factory->currency());

        return $cart;
    }

    /**
     * @param (callable(int): Response)|null $answer told the number of the call
     */
    private function answerThePaymentWith(?callable $answer): void
    {
        $this->listen(TheliaEvents::MODULE_PAY, function (OrderPaymentEvent $event) use ($answer): void {
            ++$this->payments;

            if (null !== $answer) {
                $event->setResponse($answer($this->payments));
            }

            $event->stopPropagation();
        }, 512);
    }

    private function acceptTheTerms(bool $accepted): void
    {
        $this->getService(ConsentAcceptanceStore::class)->replace([
            self::CONSENT => ['accepted' => $accepted, 'title' => 'The terms of sale', 'description' => ''],
        ]);
    }

    private function listen(string $eventName, callable $listener, int $priority = 0): void
    {
        $this->dispatcher->addListener($eventName, $listener, $priority);
        $this->registeredListeners[] = [$eventName, $listener];
    }

    private function session(): Session
    {
        $session = static::getContainer()->get('request_stack')->getCurrentRequest()?->getSession();
        self::assertInstanceOf(Session::class, $session);

        return $session;
    }
}
