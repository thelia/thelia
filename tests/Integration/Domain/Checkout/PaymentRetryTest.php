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
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\Event\Order\OrderPaymentEvent;
use Thelia\Core\Event\Order\OrderPayTotalEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Translation\Translator;
use Thelia\Domain\Checkout\DTO\OrderPaymentRequest;
use Thelia\Domain\Checkout\Exception\InvalidPaymentException;
use Thelia\Domain\Checkout\Service\CheckoutPaymentService;
use Thelia\Domain\Order\DTO\OrderEdit;
use Thelia\Domain\Order\Service\OrderEditor;
use Thelia\Model\Cart;
use Thelia\Model\CartItem;
use Thelia\Model\Module;
use Thelia\Model\ModuleQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderProductQuery;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderStatusQuery;
use Thelia\Model\Product;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Module\BaseModule;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;
use Thelia\Tests\Support\Order\RetryingPaymentModule;
use Thelia\Tests\Support\Payment\BalanceChargingTestPaymentModule;
use Thelia\Tests\Support\Payment\InstantTestPaymentModule;
use Thelia\Tests\Support\Payment\UsesInstantPaymentModules;

/**
 * A second payment attempt on a cart that already carries an unpaid order.
 *
 * Nothing changed and the payment module can take the same order twice: the order is
 * reused, only the module is called again, and no second confirmation e-mail goes out.
 * Anything else: the previous order is cancelled through the status flow and one new
 * order is placed. Either way a cart never carries more than one live unpaid order.
 */
final class PaymentRetryTest extends IntegrationTestCase
{
    use ClockSensitiveTrait;
    use UsesInstantPaymentModules;

    private FixtureFactory $factory;

    /** @var list<array{0: string, 1: callable}> */
    private array $registeredListeners = [];

    private int $modulePayDispatches = 0;

    private int $beforePaymentDispatches = 0;

    /** @var list<array{0: int, 1: int}> order id, new status id */
    private array $statusChanges = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->factory = $this->createFixtureFactory();
        $this->registerTheRetryingPaymentModule();
        $this->countTheEventsOfThePlacement();
    }

    protected function tearDown(): void
    {
        foreach ($this->registeredListeners as [$eventName, $listener]) {
            $this->dispatcher()->removeListener($eventName, $listener);
        }
        $this->registeredListeners = [];
        $this->uninstallThePaymentModules(static::getContainer());

        parent::tearDown();
    }

    /**
     * AC4 — same cart, module that supports retries: the unpaid order is reused.
     */
    public function testAC4ASecondAttemptOnAnUnchangedCartReusesTheUnpaidOrder(): void
    {
        [$cart, $product] = $this->cartReadyToPay(RetryingPaymentModule::getModuleCode());
        $stockBefore = $this->stockOf($product);

        $first = $this->pay($cart);
        $second = $this->pay($cart);

        self::assertSame($first->getId(), $second->getId(), 'The very same order is handed back.');
        self::assertSame($first->getRef(), $second->getRef(), 'With the same reference.');
        self::assertCount(1, $this->ordersOf($cart), 'One single order row for the cart.');
        self::assertSame(2, $this->modulePayDispatches, 'The payment module is asked again.');
        self::assertSame(1, $this->beforePaymentDispatches, 'ORDER_BEFORE_PAYMENT is not raised again, so no second confirmation e-mail.');
        self::assertSame($stockBefore - 1.0, $this->stockOf($product), 'The stock moved once, not twice.');
    }

    /**
     * A retry runs without the session that placed the order, as the front API does. The
     * module still prices the cart being paid, as it did on the first attempt.
     */
    public function testARetriedPaymentPricesTheCartBeingPaid(): void
    {
        [$cart] = $this->cartReadyToPay(RetryingPaymentModule::getModuleCode());
        $module = new RetryingPaymentModule();
        $module->setContainer(static::getContainer());

        $amountsSeen = [];
        $this->listen(TheliaEvents::MODULE_PAY, static function () use ($module, &$amountsSeen): void {
            $amountsSeen[] = $module->getCurrentOrderTotalAmount();
        }, priority: 1024);

        $first = $this->pay($cart);
        $second = $this->pay($cart);

        self::assertSame($first->getId(), $second->getId(), 'The second attempt is a retry of the same order.');
        self::assertCount(2, $amountsSeen);
        self::assertGreaterThan(0, $amountsSeen[0], 'The first attempt prices the cart.');
        self::assertEqualsWithDelta($amountsSeen[0], $amountsSeen[1], 0.001, 'The retry prices the same cart.');
    }

    /**
     * The order stops describing its cart as soon as a module rewrites it. A pickup module
     * replaces the delivery address with the store's, which is what every click and collect shop
     * does, and the buyer's address is nowhere on the order any more.
     */
    public function testAnOrderWhoseAddressAModuleRewroteIsStillReused(): void
    {
        [$cart] = $this->cartReadyToPay(RetryingPaymentModule::getModuleCode());

        $first = $this->pay($cart);

        // What Dealer, LocalPickup and the relay modules do on ORDER_PAY.
        $first->getOrderAddressRelatedByDeliveryOrderAddressId()
            ->setAddress1('10 Avenue Gustave Eiffel')
            ->setZipcode('33600')
            ->setCity('Pessac')
            ->save();

        $second = $this->pay($cart);

        self::assertSame($first->getId(), $second->getId(), 'The very same order is handed back.');
        self::assertCount(1, $this->ordersOf($cart), 'One single order row for the cart.');
    }

    /**
     * AC5 (a) — same module, but the cart changed in between: the first order is
     * cancelled through the status flow and exactly one new unpaid order exists.
     */
    public function testAC5AChangedCartCancelsThePreviousOrderAndPlacesOneNewOne(): void
    {
        [$cart, $product] = $this->cartReadyToPay(RetryingPaymentModule::getModuleCode());
        $stockBefore = $this->stockOf($product);

        $first = $this->pay($cart);
        $this->changeTheQuantityInTheCart($cart, 2.0);
        $second = $this->pay($cart);

        $this->assertThePreviousOrderWasReplaced($cart, $first, $second);
        self::assertSame(
            $stockBefore - 2.0,
            $this->stockOf($product),
            'The stock of the cancelled order is given back, and the new order takes its own.',
        );
    }

    /**
     * AC5 (b) — a module that does not declare retry support: the unpaid order is
     * replaced even though nothing changed.
     */
    public function testAC5AModuleWithoutRetrySupportCancelsThePreviousOrderAndPlacesOneNewOne(): void
    {
        [$cart] = $this->cartReadyToPay('Cheque');

        $first = $this->pay($cart);
        $second = $this->pay($cart);

        $this->assertThePreviousOrderWasReplaced($cart, $first, $second);
        self::assertSame(2, $this->beforePaymentDispatches, 'A new order is a new placement, confirmation e-mail included.');
    }

    /**
     * The payment of the first order is confirmed while the buyer pays again: they get the order
     * they paid, and nothing else is ordered nor charged.
     */
    #[DataProvider('statusesAPaymentLeads')]
    public function testAnOrderPaidWhileItIsBeingReplacedIsTheAnswer(string $statusCode): void
    {
        [$cart, $product] = $this->cartReadyToPay('Cheque');
        $first = $this->pay($cart);
        $stock = $this->stockOf($product);
        $this->moveInTheDatabaseBeforeTheCancellationOf($first, $statusCode);

        $second = $this->pay($cart);

        self::assertSame($first->getId(), $second->getId());
        self::assertSame($statusCode, $second->getOrderStatus()->getCode());
        self::assertCount(1, $this->ordersOf($cart));
        self::assertSame(1, $this->modulePayDispatches, 'Nothing is charged a second time.');
        self::assertSame($stock, $this->stockOf($product));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function statusesAPaymentLeads(): iterable
    {
        yield 'paid' => ['paid'];
        yield 'authorized, on hold for capture' => ['awaiting_capture'];
    }

    public function testAnOrderCancelledByAnotherRequestIsReplacedAllTheSame(): void
    {
        [$cart] = $this->cartReadyToPay('Cheque');
        $first = $this->pay($cart);
        $this->moveInTheDatabaseBeforeTheCancellationOf($first, 'canceled');

        self::assertNotSame($first->getId(), $this->pay($cart)->getId());
        self::assertCount(2, $this->ordersOf($cart));
    }

    /**
     * The merchant lowered the price of the order: replacing it by a new one would charge the
     * price of the cart, which never heard of the edit.
     */
    public function testAnOrderTheMerchantEditedIsPresentedAsEdited(): void
    {
        [$cart] = $this->cartReadyToPay('Cheque');
        $first = $this->pay($cart);
        $edited = $this->lowerThePriceOf($first);

        $second = $this->pay($cart);

        self::assertSame($first->getId(), $second->getId());
        self::assertSame($edited, $second->getTotalAmount());
        self::assertCount(1, $this->ordersOf($cart));
        self::assertSame(2, $this->modulePayDispatches);
    }

    /**
     * The module wrote the reference of its first attempt on the order and does not take the same
     * order twice; another module would get a new order. Neither may lose the edit in silence.
     */
    public function testAnEditedOrderThatCannotBePresentedAgainIsKeptAndItsBuyerTold(): void
    {
        [$cart] = $this->cartReadyToPay('Cheque');
        $first = $this->pay($cart);
        $first->setTransactionRef('session-1')->save($this->getPropelConnection());
        $edited = $this->lowerThePriceOf($first);

        foreach (['Cheque', RetryingPaymentModule::getModuleCode()] as $paymentModuleCode) {
            $cart->setPaymentModuleId(ModuleQuery::create()->findOneByCode($paymentModuleCode)?->getId())->save($this->getPropelConnection());

            try {
                $this->pay($cart);
                self::fail('The edited order was replaced: '.$paymentModuleCode);
            } catch (InvalidPaymentException $refusal) {
                self::assertStringContainsString('Contact the shop', $refusal->getMessage());
            }
        }

        $kept = $this->ordersOf($cart);
        self::assertCount(1, $kept);
        self::assertTrue($kept[0]->isNotPaid());
        self::assertSame($edited, $kept[0]->getTotalAmount());
    }

    public function testACartChangedSinceTheOrderWasEditedIsAnotherPurchase(): void
    {
        [$cart] = $this->cartReadyToPay('Cheque');
        $first = $this->pay($cart);
        $this->lowerThePriceOf($first);
        $this->changeTheQuantityInTheCart($cart, 2.0);

        $this->assertThePreviousOrderWasReplaced($cart, $first, $this->pay($cart));
    }

    /**
     * The payment step shows the cart, which never heard of the edit: nothing is charged above it
     * before its buyer has been given the new total.
     */
    #[DataProvider('paymentModulesAnUnpaidOrderIsPresentedTo')]
    public function testAnOrderTheShopRaisedIsNotChargedBeforeItsBuyerIsTold(string $paymentModuleCode): void
    {
        [$cart] = $this->cartReadyToPay($paymentModuleCode);
        $first = $this->pay($cart);
        $raised = $this->setThePriceOf($first, '1000');

        $refusal = $this->refusalOfTheNextPayment($cart);

        self::assertStringContainsString($this->formatted($raised), $refusal->getMessage());
        self::assertSame(1, $this->modulePayDispatches, 'The payment module is not asked.');
        self::assertCount(1, $this->ordersOf($cart));

        $this->letTheBuyerRead();
        $second = $this->pay($cart);

        self::assertSame($first->getId(), $second->getId(), 'The same call goes through next.');
        self::assertSame($raised, $second->getTotalAmount());
        self::assertSame(2, $this->modulePayDispatches);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function paymentModulesAnUnpaidOrderIsPresentedTo(): iterable
    {
        yield 'a module that takes the same order twice' => [RetryingPaymentModule::getModuleCode()];
        yield 'an edited order of another module' => ['Cheque'];
    }

    public function testAButtonPressedTwiceDoesNotChargeATotalNobodyRead(): void
    {
        $clock = self::mockTime();
        [$cart] = $this->cartReadyToPay(RetryingPaymentModule::getModuleCode());
        $first = $this->pay($cart);
        $raised = $this->setThePriceOf($first, '1000');
        $this->refusalOfTheNextPayment($cart);

        $clock->sleep(1);

        self::assertStringContainsString($this->formatted($raised), $this->refusalOfTheNextPayment($cart)->getMessage());
        self::assertSame(1, $this->modulePayDispatches);

        $clock->sleep(2);

        self::assertSame($first->getId(), $this->pay($cart)->getId(), 'The buyer had the time to read the total.');
        self::assertSame(2, $this->modulePayDispatches);
    }

    public function testATotalRaisedAgainIsToldAgain(): void
    {
        [$cart] = $this->cartReadyToPay(RetryingPaymentModule::getModuleCode());
        $first = $this->pay($cart);
        $this->setThePriceOf($first, '1000');
        $this->refusalOfTheNextPayment($cart);
        $raisedAgain = $this->setThePriceOf($first, '2000');

        self::assertStringContainsString($this->formatted($raisedAgain), $this->refusalOfTheNextPayment($cart)->getMessage());
        self::assertSame(1, $this->modulePayDispatches);
    }

    /**
     * The admin API writes the postage of an order without going through the order editor.
     */
    public function testAPostageRaisedOutsideTheOrderEditorIsToldToo(): void
    {
        [$cart] = $this->cartReadyToPay(RetryingPaymentModule::getModuleCode());
        $first = $this->pay($cart);
        $order = OrderQuery::create()->findPk($first->getId(), $this->getPropelConnection()) ?? self::fail('The order is gone.');
        $order->setPostage('50')->save($this->getPropelConnection());

        $this->refusalOfTheNextPayment($cart);

        self::assertSame(1, $this->modulePayDispatches);
    }

    /**
     * With a part already paid another way, what is compared is what the provider would be charged.
     */
    public function testARaisedOrderPaidInPartByAnInstantMeansTellsWhatWouldBeCharged(): void
    {
        $this->installPaymentModule(InstantTestPaymentModule::class, static::getContainer(), $this->getPropelConnection());
        $this->installPaymentModule(BalanceChargingTestPaymentModule::class, static::getContainer(), $this->getPropelConnection());
        InstantTestPaymentModule::$appliedAmount = '5.00';
        [$cart] = $this->cartReadyToPay(BalanceChargingTestPaymentModule::getModuleCode());
        $first = $this->pay($cart);
        $raised = $this->setThePriceOf($first, '1000');

        $refusal = $this->refusalOfTheNextPayment($cart);

        self::assertStringContainsString($this->formatted($raised - 5.0), $refusal->getMessage());
        $this->letTheBuyerRead();
        self::assertSame($first->getId(), $this->pay($cart)->getId());
    }

    /**
     * The shop changed nothing: the fee was asked for at the first attempt already.
     */
    public function testAFeeAModuleAddsToEveryPaymentIsNotARaiseOfTheShop(): void
    {
        $this->listen(TheliaEvents::ORDER_PAY_GET_TOTAL, static fn (OrderPayTotalEvent $event) => $event->setTotal($event->getTotal() + 2.5), priority: 60);
        [$cart] = $this->cartReadyToPay(RetryingPaymentModule::getModuleCode());
        $first = $this->pay($cart);

        self::assertSame($first->getId(), $this->pay($cart)->getId());

        $raised = $this->setThePriceOf($first, '1000');

        self::assertStringContainsString($this->formatted($raised + 2.5), $this->refusalOfTheNextPayment($cart)->getMessage());
        $this->letTheBuyerRead();
        self::assertSame($first->getId(), $this->pay($cart)->getId());
    }

    public function testAnAmountAModuleTakesOffDoesNotHideARaise(): void
    {
        [$cart] = $this->cartReadyToPay(RetryingPaymentModule::getModuleCode());
        $first = $this->pay($cart);
        $raised = $this->setThePriceOf($first, '1000');
        $this->listen(TheliaEvents::ORDER_PAY_GET_TOTAL, static fn (OrderPayTotalEvent $event) => $event->setTotal($event->getTotal() - ($raised - 1.0)), priority: 60);

        self::assertStringContainsString($this->formatted(1.0), $this->refusalOfTheNextPayment($cart)->getMessage());
    }

    /** What another request writes once the order was read, and before its cancellation is. */
    private function moveInTheDatabaseBeforeTheCancellationOf(Order $order, string $statusCode): void
    {
        $statusId = (int) OrderStatusQuery::create()->findOneByCode($statusCode)?->getId();
        $this->listen(TheliaEvents::ORDER_UPDATE_STATUS, function (OrderEvent $event) use ($order, $statusId): void {
            if ((int) $event->getOrder()->getId() === (int) $order->getId()) {
                $this->getPropelConnection()->exec(\sprintf('UPDATE `order` SET `status_id` = %d WHERE `id` = %d', $statusId, (int) $order->getId()));
            }
        }, priority: 1024);
    }

    private function letTheBuyerRead(): void
    {
        self::mockTime('+5 seconds');
    }

    private function refusalOfTheNextPayment(Cart $cart): InvalidPaymentException
    {
        try {
            $this->pay($cart);
        } catch (InvalidPaymentException $refusal) {
            return $refusal;
        }

        self::fail('The order was charged above what the cart shows.');
    }

    private function formatted(float $amount): string
    {
        return (string) (new \NumberFormatter(Translator::getInstance()->getLocale(), \NumberFormatter::CURRENCY))
            ->formatCurrency($amount, 'EUR');
    }

    private function lowerThePriceOf(Order $order): float
    {
        $before = (OrderQuery::create()->findPk($order->getId(), $this->getPropelConnection()) ?? $order)->getTotalAmount();
        $after = $this->setThePriceOf($order, '1');
        self::assertLessThan($before, $after);

        return $after;
    }

    private function setThePriceOf(Order $order, string $unitPrice): float
    {
        $order = OrderQuery::create()->findPk($order->getId(), $this->getPropelConnection()) ?? self::fail('The order is gone.');
        $line = OrderProductQuery::create()->filterByOrderId($order->getId())->findOne();
        $this->getService(OrderEditor::class)->edit($order, new OrderEdit(unitPrices: [(int) $line?->getId() => $unitPrice]));

        return (OrderQuery::create()->findPk($order->getId(), $this->getPropelConnection()) ?? $order)->getTotalAmount();
    }

    private function assertThePreviousOrderWasReplaced(Cart $cart, Order $first, Order $second): void
    {
        self::assertNotSame($first->getId(), $second->getId(), 'A new order is placed.');

        $orders = $this->ordersOf($cart);
        self::assertCount(2, $orders, 'Exactly two orders exist for the cart.');

        $unpaid = array_filter($orders, static fn (Order $order): bool => $order->isNotPaid());
        self::assertCount(1, $unpaid, 'And only one of them is still waiting for its payment.');

        $previous = OrderQuery::create()->findPk($first->getId(), $this->getPropelConnection());
        self::assertNotNull($previous);
        self::assertTrue($previous->isCancelled(), 'The previous order is cancelled.');

        $cancellations = array_filter(
            $this->statusChanges,
            static fn (array $change): bool => $change[0] === $first->getId() && $change[1] === $previous->getStatusId(),
        );
        self::assertCount(1, $cancellations, 'The cancellation went through ORDER_UPDATE_STATUS, where the status listeners are.');
    }

    private function pay(Cart $cart): Order
    {
        return $this->getService(CheckoutPaymentService::class)->payAndReturnOutcome(new OrderPaymentRequest(
            $cart,
            (int) $cart->getAddressDeliveryId(),
            (int) $cart->getAddressInvoiceId(),
            (int) $cart->getDeliveryModuleId(),
            (int) $cart->getPaymentModuleId(),
        ))->placedOrder;
    }

    /**
     * @return list<Order>
     */
    private function ordersOf(Cart $cart): array
    {
        return OrderQuery::create()
            ->filterByCartId($cart->getId())
            ->orderById()
            ->find($this->getPropelConnection())
            ->getData();
    }

    private function changeTheQuantityInTheCart(Cart $cart, float $quantity): void
    {
        /** @var CartItem $item */
        foreach ($cart->getCartItems() as $item) {
            $item->setQuantity($quantity)->save($this->getPropelConnection());
        }
    }

    private function stockOf(Product $product): float
    {
        return (float) ProductSaleElementsQuery::create()
            ->filterByProductId($product->getId())
            ->findOne($this->getPropelConnection())
            ?->getQuantity();
    }

    /**
     * @return array{0: Cart, 1: Product}
     */
    private function cartReadyToPay(string $paymentModuleCode): array
    {
        $country = $this->factory->country();
        $customer = $this->factory->customer($this->factory->customerTitle());

        $deliveryModule = ModuleQuery::create()->findOneByCode('CustomDelivery')
            ?? throw new \RuntimeException('No delivery module installed — run bin/test-prepare.');
        $paymentModule = ModuleQuery::create()->findOneByCode($paymentModuleCode)
            ?? throw new \RuntimeException("No $paymentModuleCode module installed.");

        $product = $this->factory->product(
            $this->factory->category(),
            $this->factory->taxRule(),
            $this->factory->currency(),
            ['baseQuantity' => 100],
        );

        $cart = $this->factory->cart($customer);
        $this->factory->cartItem($cart, $product);

        $cart
            ->setAddressDeliveryId($this->factory->cartAddress(null, $country)->getId())
            ->setAddressInvoiceId($this->factory->cartAddress(null, $country)->getId())
            ->setDeliveryModuleId($deliveryModule->getId())
            ->setPaymentModuleId($paymentModule->getId())
            ->save($this->getPropelConnection());

        return [$cart, $product];
    }

    /**
     * The module row the core instantiates the test module from. Written inside the
     * test transaction, so it is gone with it.
     */
    private function registerTheRetryingPaymentModule(): void
    {
        if (null !== ModuleQuery::create()->findOneByCode(RetryingPaymentModule::getModuleCode())) {
            return;
        }

        (new Module())
            ->setCode(RetryingPaymentModule::getModuleCode())
            ->setFullNamespace(RetryingPaymentModule::class)
            ->setVersion('1.0.0')
            ->setType(BaseModule::PAYMENT_MODULE_TYPE)
            ->setCategory('payment')
            ->setActivate(BaseModule::IS_ACTIVATED)
            ->save($this->getPropelConnection());
    }

    /**
     * MODULE_PAY is counted and stopped: the module would answer with its own page, and
     * that page is not what these tests are about. ORDER_BEFORE_PAYMENT is counted, since
     * it is what sends the confirmation e-mail. ORDER_UPDATE_STATUS is recorded after
     * the core has written the status, to see what went through the flow.
     */
    private function countTheEventsOfThePlacement(): void
    {
        $this->listen(TheliaEvents::MODULE_PAY, function (OrderPaymentEvent $event): void {
            ++$this->modulePayDispatches;
            $event->stopPropagation();
        });
        $this->listen(TheliaEvents::ORDER_BEFORE_PAYMENT, function (): void {
            ++$this->beforePaymentDispatches;
        });
        $this->listen(TheliaEvents::ORDER_UPDATE_STATUS, function (OrderEvent $event): void {
            $this->statusChanges[] = [(int) $event->getOrder()->getId(), (int) $event->getStatus()];
        }, priority: -1024);
    }

    private function listen(string $eventName, callable $listener, int $priority = 512): void
    {
        $this->dispatcher()->addListener($eventName, $listener, $priority);
        $this->registeredListeners[] = [$eventName, $listener];
    }

    private function dispatcher(): EventDispatcherInterface
    {
        return static::getContainer()->get('event_dispatcher');
    }
}
