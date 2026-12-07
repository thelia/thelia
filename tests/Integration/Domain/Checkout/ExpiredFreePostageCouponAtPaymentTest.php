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

use Thelia\Condition\ConditionCollection;
use Thelia\Condition\ConditionFactory;
use Thelia\Condition\Implementation\MatchForEveryone;
use Thelia\Core\Event\Cart\CartCheckoutEvent;
use Thelia\Core\Event\Delivery\DeliveryPostageEvent;
use Thelia\Core\Event\Order\OrderPaymentEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Core\Security\SecurityContext;
use Thelia\Domain\Cart\Exception\CartPostageChangedException;
use Thelia\Domain\Cart\Service\CartPostageGuard;
use Thelia\Domain\Checkout\DTO\OrderPaymentRequest;
use Thelia\Domain\Checkout\Service\CheckoutPaymentService;
use Thelia\Domain\Promotion\Coupon\Service\CouponManager;
use Thelia\Domain\Shipping\ProductRule\ShippingSurchargeMode;
use Thelia\Model\Cart;
use Thelia\Model\CartQuery;
use Thelia\Model\Coupon;
use Thelia\Model\Customer;
use Thelia\Model\ModuleQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderCouponQuery;
use Thelia\Model\OrderPostage;
use Thelia\Model\OrderQuery;
use Thelia\Tests\Integration\Domain\Promotion\ActionIntegrationPromotionTestCase;

/**
 * A coupon that offers the delivery leaves the cart with no postage. When it expires before
 * the payment the session drops it without a word, and the order must not be written
 * with the delivery given away and no coupon to say why: the postage is quoted again and
 * the buyer is told, or the order is placed on the postage the coupon no longer covers.
 */
final class ExpiredFreePostageCouponAtPaymentTest extends ActionIntegrationPromotionTestCase
{
    private const QUOTED_POSTAGE = 12.0;

    /** 10.00 of surcharge, taxed at the rate of the carrier's quote (2.00 on 10.00) once the carrier quotes. */
    private const TAXED_SURCHARGE = 12.0;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->customer = $this->factory->customer($this->factory->customerTitle());
        $this->getService(SecurityContext::class)->setCustomerUser($this->customer);

        $this->dispatcher->addListener(
            TheliaEvents::MODULE_DELIVERY_GET_POSTAGE,
            static function (DeliveryPostageEvent $event): void {
                $event->setValidModule(true);
                $event->setPostage(new OrderPostage(self::QUOTED_POSTAGE, 2.0, 'VAT'));
                $event->stopPropagation();
            },
            512,
        );

        $this->dispatcher->addListener(
            TheliaEvents::MODULE_PAY,
            static fn (OrderPaymentEvent $event) => $event->stopPropagation(),
            512,
        );
    }

    public function testAnExpiredFreeDeliveryCouponGetsThePostageBackBeforeThePayment(): void
    {
        $coupon = $this->freeDeliveryCoupon();
        $cart = $this->cartWithTheCouponApplied($coupon);
        self::assertNull($cart->getPostage(), 'the coupon offers the delivery: the cart carries no postage');

        $this->expire($coupon);

        try {
            $this->pay($cart);
            self::fail('The payment went through with the delivery given away by a coupon that expired.');
        } catch (CartPostageChangedException $refusal) {
            self::assertNotSame('', $refusal->getMessage());
        }

        self::assertGreaterThan(0.0, (float) CartQuery::create()->findPk($cart->getId())?->getPostage(), 'the postage is quoted again');
        self::assertSame([], $this->ordersOf($cart), 'no order is written with the delivery given away');

        $order = $this->pay($cart);

        self::assertGreaterThan(0.0, (float) $order->getPostage());
        self::assertSame(0, OrderCouponQuery::create()->filterByOrderId($order->getId())->count(), 'the coupon that expired is not recorded');
        self::assertCount(1, $this->ordersOf($cart));
    }

    public function testAStillValidFreeDeliveryCouponKeepsThePostageFreeAndIsRecorded(): void
    {
        $coupon = $this->freeDeliveryCoupon();
        $cart = $this->cartWithTheCouponApplied($coupon);

        $order = $this->pay($cart);

        self::assertSame(0.0, (float) $order->getPostage());
        self::assertSame(1, OrderCouponQuery::create()->filterByOrderId($order->getId())->count(), 'the coupon is recorded on the order');
    }

    public function testACartWithNoPostageAndNoCarrierIsNotRefused(): void
    {
        $cart = $this->cartReadyToPay();
        $cart->setDeliveryModuleId(null)->setPostage(null)->setPostageTax(null)->save();

        $order = $this->pay($cart, deliveryModuleId: (int) ModuleQuery::create()->findOneByCode('CustomDelivery')?->getId());

        self::assertSame(0.0, (float) $order->getPostage());
    }

    /**
     * A product with a shipping surcharge: the coupon offers the carrier, not the surcharge, so the cart
     * carries the surcharge alone (not null). Once the coupon expired, the carrier is owed as well.
     */
    public function testAnExpiredFreeDeliveryCouponOnACartWithASurchargeGetsTheCarrierPriceBack(): void
    {
        $coupon = $this->freeDeliveryCoupon();
        $cart = $this->cartWithTheCouponApplied($coupon, surcharge: '10');
        $surchargeAlone = (float) $cart->getPostage();
        self::assertGreaterThan(0.0, $surchargeAlone, 'the coupon leaves the surcharge due');

        $this->expire($coupon);

        try {
            $this->pay($cart);
            self::fail('The payment went through with the carrier given away by a coupon that expired.');
        } catch (CartPostageChangedException $refusal) {
            self::assertNotSame('', $refusal->getMessage());
        }

        $postage = (float) CartQuery::create()->findPk($cart->getId())?->getPostage();
        self::assertEqualsWithDelta(self::QUOTED_POSTAGE + self::TAXED_SURCHARGE, $postage, 0.0001, 'the carrier and the surcharge are due');
        self::assertSame([], $this->ordersOf($cart));

        $order = $this->pay($cart);

        self::assertEqualsWithDelta(self::QUOTED_POSTAGE + self::TAXED_SURCHARGE, (float) $order->getPostage(), 0.0001);
        self::assertSame(0, OrderCouponQuery::create()->filterByOrderId($order->getId())->count());
    }

    public function testAStillValidFreeDeliveryCouponOnACartWithASurchargeLeavesTheSurchargeAloneAndIsRecorded(): void
    {
        $coupon = $this->freeDeliveryCoupon();
        $cart = $this->cartWithTheCouponApplied($coupon, surcharge: '10');
        $surchargeAlone = (float) $cart->getPostage();

        $order = $this->pay($cart);

        self::assertGreaterThan(0.0, $surchargeAlone);
        self::assertEqualsWithDelta($surchargeAlone, (float) $order->getPostage(), 0.0001);
        self::assertSame(1, OrderCouponQuery::create()->filterByOrderId($order->getId())->count());
    }

    /**
     * An order cannot be written without a delivery address at all: only the verdict on the postage is asked here.
     */
    public function testACartWithNoPostageAndNoDeliveryAddressIsNotRefusedForItsPostage(): void
    {
        $cart = $this->cartReadyToPay();
        $cart->setAddressDeliveryId(null)->setPostage(null)->setPostageTax(null)->save();

        $this->getService(CartPostageGuard::class)->settleOrRefuse($cart);

        self::assertNull($cart->getPostage(), 'nothing was quoted for a cart that goes nowhere');
    }

    private function freeDeliveryCoupon(): Coupon
    {
        $conditions = new ConditionCollection();
        $conditions[] = $this->getService(MatchForEveryone::class);

        return $this->factory->coupon([
            'effects' => ['amount' => 1.0],
            'isRemovingPostage' => true,
            'isCumulative' => true,
            'conditions' => $this->getService(ConditionFactory::class)->serializeConditionCollection($conditions),
        ]);
    }

    private function cartReadyToPay(string $surcharge = '0'): Cart
    {
        $cart = $this->newEmptyCart();
        $cart->setCustomerId($this->customer->getId())->save();
        $this->session()->set(Session::SESSION_CART_ID_NAME, $cart->getId());
        $product = $this->product(['basePrice' => 100.0]);
        $product->setShippingSurcharge($surcharge)->setShippingSurchargeMode(ShippingSurchargeMode::PerLine->value)->save();
        $this->addItem($cart, $product);

        $cartAddress = $this->factory->cartAddress($this->factory->address($this->customer));
        $cart
            ->setAddressDeliveryId($cartAddress->getId())
            ->setAddressInvoiceId($cartAddress->getId())
            ->setDeliveryModuleId(ModuleQuery::create()->findOneByCode('CustomDelivery')?->getId())
            ->setPaymentModuleId(ModuleQuery::create()->findOneByCode('Cheque')?->getId())
            ->save();

        $cart->reload();

        return $cart;
    }

    private function cartWithTheCouponApplied(Coupon $coupon, string $surcharge = '0'): Cart
    {
        $cart = $this->cartReadyToPay($surcharge);

        $couponManager = $this->getService(CouponManager::class);
        $couponManager->pushCouponInSession((string) $coupon->getCode());

        // What the carrier step runs: the coupon takes the postage off, as in the buyer's session.
        $this->dispatcher->dispatch(new CartCheckoutEvent($cart), TheliaEvents::CART_SET_POSTAGE);

        $cart->reload();

        return $cart;
    }

    private function expire(Coupon $coupon): void
    {
        $coupon->setExpirationDate(new \DateTime('-1 day'))->save();
        $this->getService(CouponManager::class)->invalidateCurrentCoupons();
    }

    private function pay(Cart $cart, ?int $deliveryModuleId = null): Order
    {
        $cart = CartQuery::create()->findPk($cart->getId());

        return $this->getService(CheckoutPaymentService::class)->payAndReturnOutcome(new OrderPaymentRequest(
            $cart,
            (int) $cart->getAddressDeliveryId(),
            (int) $cart->getAddressInvoiceId(),
            $deliveryModuleId ?? (int) $cart->getDeliveryModuleId(),
            (int) $cart->getPaymentModuleId(),
        ))->placedOrder;
    }

    /**
     * @return list<Order>
     */
    private function ordersOf(Cart $cart): array
    {
        return OrderQuery::create()->filterByCartId($cart->getId())->orderById()->find()->getData();
    }
}
