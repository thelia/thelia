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

use PHPUnit\Framework\Attributes\DataProvider;
use Thelia\Condition\ConditionCollection;
use Thelia\Condition\ConditionFactory;
use Thelia\Condition\Implementation\MatchForEveryone;
use Thelia\Core\Event\Cart\CartEvent;
use Thelia\Core\Event\Coupon\CouponConsumeEvent;
use Thelia\Core\Event\Delivery\DeliveryPostageEvent;
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\Event\Order\OrderPaymentEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Core\Security\SecurityContext;
use Thelia\Domain\Checkout\DTO\OrderPaymentRequest;
use Thelia\Domain\Checkout\Service\CheckoutPaymentService;
use Thelia\Domain\Checkout\Service\UnpaidOrderCoupons;
use Thelia\Domain\Promotion\Coupon\Type\BuyXGetY;
use Thelia\Domain\Promotion\Coupon\Type\FreeProduct;
use Thelia\Domain\Quote\Enum\QuoteState;
use Thelia\Domain\Shipping\Service\PostageHandler;
use Thelia\Model\Cart;
use Thelia\Model\CartItemQuery;
use Thelia\Model\CartQuery;
use Thelia\Model\Coupon;
use Thelia\Model\Customer;
use Thelia\Model\Module;
use Thelia\Model\ModuleQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderCouponQuery;
use Thelia\Model\OrderPostage;
use Thelia\Model\OrderProductQuery;
use Thelia\Model\Quote;
use Thelia\Module\BaseModule;
use Thelia\Tests\Integration\Domain\Promotion\ActionIntegrationPromotionTestCase;
use Thelia\Tests\Support\Order\RetryingPaymentModule;

/**
 * A buyer comes back to pay an order they placed with a code: the code still counts.
 */
final class UnpaidOrderCouponTest extends ActionIntegrationPromotionTestCase
{
    private Customer $customer;

    /** @var list<array{0: string, 1: callable}> */
    private array $registeredListeners = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->customer = $this->factory->customer($this->factory->customerTitle());
        $this->getService(SecurityContext::class)->setCustomerUser($this->customer);
        $this->listen(TheliaEvents::MODULE_DELIVERY_GET_POSTAGE, static function (DeliveryPostageEvent $event): void {
            $event->setValidModule(true);
            $event->setPostage(new OrderPostage(12.0, 2.0, 'VAT'));
            $event->stopPropagation();
        });
        $this->listen(TheliaEvents::MODULE_PAY, static fn (OrderPaymentEvent $event) => $event->stopPropagation());

        if (null === ModuleQuery::create()->findOneByCode(RetryingPaymentModule::getModuleCode())) {
            (new Module())
                ->setCode(RetryingPaymentModule::getModuleCode())
                ->setFullNamespace(RetryingPaymentModule::class)
                ->setVersion('1.0.0')
                ->setType(BaseModule::PAYMENT_MODULE_TYPE)
                ->setCategory('payment')
                ->setActivate(BaseModule::IS_ACTIVATED)
                ->save($this->getPropelConnection());
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->registeredListeners as [$eventName, $listener]) {
            $this->dispatcher->removeListener($eventName, $listener);
        }

        $this->getService(SecurityContext::class)->clearCustomerUser();

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function paymentModules(): iterable
    {
        yield 'a module that needs a new order' => ['Cheque', false];
        yield 'a module the same order is presented to again' => [RetryingPaymentModule::getModuleCode(), true];
    }

    #[DataProvider('paymentModules')]
    public function testPayingAgainKeepsTheDiscountOfTheCode(string $paymentModuleCode, bool $sameOrder): void
    {
        $cart = $this->cartReadyToPay($paymentModuleCode);
        $coupon = $this->typeACode();
        $first = $this->pay($cart);
        self::assertSame(10.0, (float) $first->getDiscount());
        self::assertSame([], $this->session()->getConsumedCoupons(), 'Placing an order takes the code out of the session.');

        foreach (['second', 'third'] as $attempt) {
            $again = $this->pay($cart);

            self::assertSame(10.0, (float) $again->getDiscount(), $attempt);
            self::assertSame($first->getTotalAmount(), $again->getTotalAmount(), $attempt);
            self::assertSame($sameOrder, $first->getId() === $again->getId(), $attempt);
            self::assertSame([$coupon->getCode()], OrderCouponQuery::create()->filterByOrderId($again->getId())->select('Code')->find()->getData(), $attempt);
            self::assertSame([], $this->session()->getConsumedCoupons(), 'The code does not follow the buyer to their next cart.');
        }
    }

    public function testACodeWithdrawnSinceIsNotGivenBack(): void
    {
        $cart = $this->cartReadyToPay('Cheque');
        $coupon = $this->typeACode();
        $this->pay($cart);
        $coupon->setIsEnabled(false)->save($this->getPropelConnection());

        self::assertSame(0.0, (float) $this->pay($cart)->getDiscount());
    }

    public function testACodeTheBuyerTakesOffIsNotGivenBackTwice(): void
    {
        $cart = $this->cartReadyToPay('Cheque');
        $coupon = $this->typeACode();
        $this->pay($cart);

        $this->getService(UnpaidOrderCoupons::class)->giveBackTo($cart);
        self::assertSame([$coupon->getCode()], array_values($this->session()->getConsumedCoupons()));
        self::assertSame(10.0, (float) $cart->getDiscount());

        $this->session()->setConsumedCoupons([]);
        $this->recomputeDiscount();

        self::assertSame(0.0, (float) $this->pay($cart)->getDiscount());
    }

    #[DataProvider('paymentModules')]
    public function testPayingAgainKeepsTheGiftOfTheCode(string $paymentModuleCode, bool $sameOrder): void
    {
        $gift = $this->product(['basePrice' => 7.0]);
        $cart = $this->cartReadyToPay($paymentModuleCode);
        $trigger = CartItemQuery::create()->filterByCartId($cart->getId())->findOne() ?? self::fail('The cart is empty.');
        $this->typeACode(['type' => 'thelia.coupon.type.free_product', 'effects' => [
            FreeProduct::PRODUCTS_LIST => [$trigger->getProductId()],
            FreeProduct::CATEGORY_ID => 0,
            FreeProduct::OFFERED_PRODUCT_ID => $gift->getId(),
            FreeProduct::OFFERED_CATEGORY_ID => 0,
        ]]);
        $first = $this->pay($cart);
        self::assertSame(2, OrderProductQuery::create()->filterByOrderId($first->getId())->count());

        $again = $this->pay($cart);

        self::assertSame($sameOrder, $first->getId() === $again->getId());
        self::assertSame(2, OrderProductQuery::create()->filterByOrderId($again->getId())->count());
        self::assertSame($first->getTotalAmount(), $again->getTotalAmount());
    }

    #[DataProvider('paymentModules')]
    public function testPayingAgainKeepsTheLineTheCodeOffers(string $paymentModuleCode, bool $sameOrder): void
    {
        $gift = $this->product(['basePrice' => 7.0]);
        $cart = $this->cartReadyToPay($paymentModuleCode);
        $trigger = CartItemQuery::create()->filterByCartId($cart->getId())->findOne() ?? self::fail('The cart is empty.');
        $this->typeACode(['type' => 'thelia.coupon.type.buy_x_get_y', 'effects' => [
            BuyXGetY::TRIGGER_SCOPE_FIELD => BuyXGetY::TRIGGER_SCOPE_PRODUCT,
            BuyXGetY::TRIGGER_IDS_FIELD => [$trigger->getProductId()],
            BuyXGetY::TRIGGER_QUANTITY_FIELD => 1,
            BuyXGetY::TARGET_MODE_FIELD => BuyXGetY::TARGET_MODE_PRODUCT,
            BuyXGetY::TARGET_PRODUCT_ID_FIELD => $gift->getId(),
            BuyXGetY::OFFERED_QUANTITY_FIELD => 1,
            BuyXGetY::DISCOUNT_TYPE_FIELD => BuyXGetY::DISCOUNT_TYPE_FREE,
            BuyXGetY::DISCOUNT_VALUE_FIELD => 0.0,
        ]]);
        $this->dispatcher->dispatch(new CartEvent($cart), TheliaEvents::CART_LINES_REPRICED);
        $first = $this->pay($cart);
        self::assertSame(2, OrderProductQuery::create()->filterByOrderId($first->getId())->count(), 'Control: the first order holds the gift.');

        $again = $this->pay($cart);

        self::assertSame(2, OrderProductQuery::create()->filterByOrderId($again->getId())->count());
        self::assertSame($first->getTotalAmount(), $again->getTotalAmount());
        self::assertSame($sameOrder, $first->getId() === $again->getId());
    }

    /**
     * The buyer passed by the delivery step in between, where the carrier was quoted without the code.
     */
    #[DataProvider('paymentModules')]
    public function testPayingAgainKeepsTheFreeDeliveryOfTheCode(string $paymentModuleCode, bool $sameOrder): void
    {
        $cart = $this->cartReadyToPay($paymentModuleCode);
        $this->typeACode(['effects' => ['amount' => 10.0], 'isRemovingPostage' => true]);
        $this->getService(PostageHandler::class)->handlePostageOnCart($cart);
        $first = $this->pay($cart);
        self::assertSame(0.0, (float) $first->getPostage());

        $cart = CartQuery::create()->findPk($cart->getId()) ?? self::fail('The cart is gone.');
        $this->getService(PostageHandler::class)->handlePostageOnCart($cart);
        self::assertSame(12.0, (float) $cart->getPostage());
        $again = $this->pay($cart);

        self::assertSame(0.0, (float) $again->getPostage());
        self::assertSame($first->getTotalAmount(), $again->getTotalAmount());
        self::assertSame($sameOrder, $first->getId() === $again->getId());
    }

    public function testTheCodeGivenBackStaysWithTheCartOfItsOrder(): void
    {
        $cart = $this->cartReadyToPay('Cheque');
        $this->typeACode();
        $this->pay($cart);
        $this->getService(UnpaidOrderCoupons::class)->giveBackTo($cart);

        $this->session()->clearSessionCart($this->dispatcher);

        self::assertSame([], $this->session()->getConsumedCoupons());
    }

    public function testAModuleThatEmptiesTheCartOfAnOrderPaidAgainLeavesNoCodeToTheNextCart(): void
    {
        $cart = $this->cartReadyToPay(RetryingPaymentModule::getModuleCode());
        $this->typeACode();
        $this->pay($cart);
        $this->listen(TheliaEvents::MODULE_PAY, function (OrderPaymentEvent $event): void {
            $this->dispatcher->dispatch(new OrderEvent($event->getOrder()), TheliaEvents::ORDER_CART_CLEAR);
        }, 1024);

        $this->pay($cart);

        self::assertSame([], $this->session()->getConsumedCoupons());
    }

    public function testPayingTheOrderOfAQuoteAgainLeavesTheCodesOfTheOrdinaryCart(): void
    {
        $cart = $this->cartReadyToPay(RetryingPaymentModule::getModuleCode());
        $coupon = $this->typeACode();
        $quote = (new Quote())
            ->setRef('QUO00000001')
            ->setCustomerId($this->customer->getId())
            ->setState(QuoteState::Ordered->value)
            ->setCurrentRevision(1)
            ->setCurrencyId($cart->getCurrencyId());
        $quote->save($this->getPropelConnection());
        $cart->setQuoteId($quote->getId())->save($this->getPropelConnection());

        $this->getService(UnpaidOrderCoupons::class)->takeAwayFrom($cart);

        self::assertSame([$coupon->getCode()], array_values($this->session()->getConsumedCoupons()));
    }

    private function cartReadyToPay(string $paymentModuleCode): Cart
    {
        $cart = $this->newEmptyCart();
        $cart->setCustomerId($this->customer->getId())->setCurrencyId($this->factory->currency()->getId())->save();
        $this->session()->setCurrency($this->factory->currency());
        $this->session()->set(Session::SESSION_CART_ID_NAME, $cart->getId());
        $this->addItem($cart, $this->product(['basePrice' => 100.0]));
        $address = $this->factory->cartAddress($this->factory->address($this->customer));
        $cart
            ->setAddressDeliveryId($address->getId())
            ->setAddressInvoiceId($address->getId())
            ->setDeliveryModuleId(ModuleQuery::create()->findOneByCode('CustomDelivery')?->getId())
            ->setPaymentModuleId(ModuleQuery::create()->findOneByCode($paymentModuleCode)?->getId())
            ->setPostage('12')
            ->setPostageTax('2')
            ->save();

        return $cart;
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function typeACode(array $overrides = []): Coupon
    {
        $conditions = new ConditionCollection();
        $conditions[] = $this->getService(MatchForEveryone::class);
        $coupon = $this->factory->coupon($overrides + [
            'effects' => ['amount' => 10.0],
            'conditions' => $this->getService(ConditionFactory::class)->serializeConditionCollection($conditions),
        ]);
        $consumed = new CouponConsumeEvent($coupon->getCode());
        $this->dispatcher->dispatch($consumed, TheliaEvents::COUPON_CONSUME);
        self::assertTrue($consumed->getIsValid());

        return $coupon;
    }

    private function pay(Cart $cart): Order
    {
        $cart = CartQuery::create()->findPk($cart->getId()) ?? self::fail('The cart is gone.');
        $cart->reload(true);

        return $this->getService(CheckoutPaymentService::class)->payAndReturnOutcome(new OrderPaymentRequest(
            $cart,
            (int) $cart->getAddressDeliveryId(),
            (int) $cart->getAddressInvoiceId(),
            (int) $cart->getDeliveryModuleId(),
            (int) $cart->getPaymentModuleId(),
        ))->placedOrder;
    }

    private function listen(string $eventName, callable $listener, int $priority = 512): void
    {
        $this->dispatcher->addListener($eventName, $listener, $priority);
        $this->registeredListeners[] = [$eventName, $listener];
    }
}
