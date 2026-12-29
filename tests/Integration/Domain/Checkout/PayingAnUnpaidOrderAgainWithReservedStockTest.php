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

use Propel\Runtime\Connection\ConnectionWrapper;
use Propel\Runtime\Propel;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Thelia\Api\Bridge\Propel\Filter\CustomFilters\Filters\AvailabilityFilter;
use Thelia\Core\Event\Delivery\DeliveryPostageEvent;
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\Event\Order\OrderPaymentEvent;
use Thelia\Core\Event\Payment\IsValidPaymentEvent;
use Thelia\Core\Event\Payment\ManageStockOnCreationEvent;
use Thelia\Core\Event\ProductSaleElement\StockReleasedEvent;
use Thelia\Core\Event\ProductSaleElement\StockReservedEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Catalog\Bundle\BundleCompositionService;
use Thelia\Domain\Catalog\Stock\CallerTransactionInterface;
use Thelia\Domain\Catalog\Stock\DatabaseReservedQuantity;
use Thelia\Domain\Catalog\Stock\Exception\StockReservationRefusedException;
use Thelia\Domain\Catalog\Stock\HeldCartLineReader;
use Thelia\Domain\Catalog\Stock\ReservationDetailReader;
use Thelia\Domain\Catalog\Stock\StockReservationAnnouncer;
use Thelia\Domain\Catalog\Stock\StockReservationLimiter;
use Thelia\Domain\Catalog\Stock\StockReservationService;
use Thelia\Domain\Catalog\Stock\StockRowLocker;
use Thelia\Domain\Catalog\Stock\StockSettings;
use Thelia\Domain\Checkout\CheckoutFacade;
use Thelia\Domain\Checkout\DTO\CheckoutDTO;
use Thelia\Domain\Checkout\Service\ConsentProvider;
use Thelia\Domain\Order\OrderFacade;
use Thelia\Domain\Order\Service\UnpaidOrderStock;
use Thelia\Domain\SaleUnit\SaleUnitContext;
use Thelia\Model\Area;
use Thelia\Model\AreaDeliveryModule;
use Thelia\Model\Cart;
use Thelia\Model\CartItem;
use Thelia\Model\ConfigQuery;
use Thelia\Model\ConsentQuery;
use Thelia\Model\CountryArea;
use Thelia\Model\Map\CartItemTableMap;
use Thelia\Model\Map\OrderTableMap;
use Thelia\Model\Module;
use Thelia\Model\ModuleQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderPostage;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderStatus;
use Thelia\Model\OrderStatusQuery;
use Thelia\Model\Product;
use Thelia\Model\ProductQuery;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Module\BaseModule;
use Thelia\Test\ActionIntegrationTestCase;
use Thelia\Tests\Integration\Domain\Catalog\Bundle\BuildsBundles;
use Thelia\Tests\Support\Order\PlacesBundleOrders;
use Thelia\Tests\Support\Order\RetryingPaymentModule;
use Thelia\Tests\Support\Stock\TestCallerTransaction;

/**
 * A shop that reserves its stock, and a buyer back at the payment of an order they did not pay:
 * the units this order took are out of the stock already, and are not missing to its own cart.
 */
final class PayingAnUnpaidOrderAgainWithReservedStockTest extends ActionIntegrationTestCase
{
    use BuildsBundles;
    use ClockSensitiveTrait;
    use PlacesBundleOrders;

    /** @var list<array{0: string, 1: callable}> */
    private array $registeredListeners = [];

    protected function setUp(): void
    {
        parent::setUp();

        ConfigQuery::write('check-available-stock', '1');
        ConfigQuery::write('allow_negative_stock', '0');
        ConfigQuery::write(StockSettings::RESERVATION_ENABLED, '1');
        ConfigQuery::write(StockSettings::RESERVATION_SCOPE, 'checkout');
        ConfigQuery::write(StockSettings::RESERVATION_DURATION, '15');
        ConfigQuery::resetCache();

        // The transaction this test wraps itself in is not one of a caller: a hold runs in it.
        $this->getService(TestCallerTransaction::class)->ignoreTheLevelsOpenOn($this->connection());
    }

    protected function tearDown(): void
    {
        foreach ($this->registeredListeners as [$eventName, $listener]) {
            $this->dispatcher->removeListener($eventName, $listener);
        }

        ConfigQuery::resetCache();
        $this->getService(TestCallerTransaction::class)->reset();

        parent::tearDown();
    }

    public function testTheBuyerOfTheLastUnitPaysTheSameOrderAgain(): void
    {
        [$cart, $product] = $this->cartReadyToPay(RetryingPaymentModule::getModuleCode());

        $this->pay($cart);
        self::assertSame(0.0, $this->stockOf($product), 'The order took the last unit.');
        $this->pay($cart);

        self::assertCount(1, $this->ordersOf($cart), 'The same order is paid again.');
        self::assertSame(0.0, $this->stockOf($product), 'The unit is sold once.');
    }

    public function testTheBuyerOfTheLastUnitReplacesTheirOrderWhenTheModuleNeedsANewOne(): void
    {
        $this->takeTheStockAtCreation(true);
        [$cart, $product] = $this->cartReadyToPay('Cheque');

        $this->pay($cart);
        // At once, it would be the order button clicked twice (RepeatedPlacementTest).
        self::mockTime('+2 minutes');
        $this->pay($cart);

        $orders = $this->ordersOf($cart);
        self::assertCount(2, $orders);
        self::assertTrue($orders[0]->isCancelled(), 'The first order gave its unit back.');
        self::assertTrue($orders[1]->isNotPaid());
        self::assertSame(0.0, $this->stockOf($product));
    }

    public function testTheUnitOfAnUnpaidOrderIsStillRefusedToAnotherCart(): void
    {
        $this->takeTheStockAtCreation(true);
        $product = $this->product(1);
        [$cart, $line] = $this->orderedCart($product, 1.0);
        [$otherCart, $otherLine] = $this->cartOf($product, 1.0);

        $this->assertRefused($otherCart, $product);
        $this->hold($cart);

        self::assertFalse($this->isHeld($line), 'Out of the stock with the order: nothing more to hold.');
        $this->assertRefused($otherCart, $product);
        self::assertFalse($this->isHeld($otherLine));
    }

    public function testTheUnitHeldByAnotherCartStaysTheirs(): void
    {
        $this->takeTheStockAtCreation(true);
        $product = $this->product(2);
        [$cart, $line] = $this->orderedCart($product, 1.0);
        [$otherCart] = $this->cartOf($product, 1.0);
        $this->hold($otherCart);

        $this->hold($cart);
        self::assertFalse($this->isHeld($line), 'One unit each: the order has the first.');

        $line->setQuantity(2.0)->save($this->connection());
        $this->assertRefused($cart, $product);
    }

    /**
     * Two units, one in the unpaid order of the first buyer, the last one held by the second: the
     * first coming back to pay takes nothing more, and the second still buys the unit they hold.
     */
    public function testTheReturnOfTheBuyerNeverTakesTheUnitAnotherCartHolds(): void
    {
        [$cart, $product] = $this->cartReadyToPay(RetryingPaymentModule::getModuleCode(), 2);
        $otherCart = $this->payableCart($product, RetryingPaymentModule::getModuleCode());
        $this->pay($cart);
        $this->hold($otherCart);

        $this->hold($cart);
        $this->hold($otherCart);
        $this->pay($cart);
        $this->pay($otherCart);

        self::assertCount(1, $this->ordersOf($cart));
        self::assertCount(1, $this->ordersOf($otherCart));
        self::assertSame(0.0, $this->stockOf($product), 'Two units, sold once each.');
    }

    public function testTheReturnOfTheBuyerLeavesTheRestOfTheStockOnSale(): void
    {
        $this->takeTheStockAtCreation(true);
        $product = $this->product(3);
        [$cart] = $this->orderedCart($product, 1.0);
        $this->hold($cart);

        [$tooMuch] = $this->cartOf($product, 3.0);
        $this->assertRefused($tooMuch, $product);
        [$otherCart, $otherLine] = $this->cartOf($product, 2.0);
        $this->hold($otherCart);

        self::assertTrue($this->isHeld($otherLine), 'Three units less the one ordered.');
    }

    /** Four units, one ordered, the line raised to two: one more unit is held, and two stay on sale. */
    public function testOnlyTheUnitsAddedSinceTheOrderAreHeld(): void
    {
        $this->takeTheStockAtCreation(true);
        $product = $this->product(4);
        [$cart, $line] = $this->orderedCart($product, 1.0);
        $told = [];
        $this->listen(TheliaEvents::STOCK_RESERVED, static function (StockReservedEvent $event) use (&$told): void {
            $told[] = ['reserved', $event->getLines()[0]->quantity];
        });
        $this->listen(TheliaEvents::STOCK_RELEASED, static function (StockReleasedEvent $event) use (&$told): void {
            $told[] = ['released', $event->getLines()[0]->quantity];
        });
        $line->setQuantity(2.0)->save($this->connection());

        $this->hold($cart);
        $this->hold($cart);

        $saleElementsId = $this->saleElementsIdOf($product);
        self::assertTrue($this->isHeld($line));
        self::assertSame([['reserved', 1.0]], $told);
        self::assertSame(1.0, $this->getService(ReservationDetailReader::class)->detailOf([$saleElementsId])[$saleElementsId]->quantity);
        [$tooMuch] = $this->cartOf($product, 3.0);
        $this->assertRefused($tooMuch, $product);
        [$otherCart, $otherLine] = $this->cartOf($product, 2.0);
        $this->hold($otherCart);
        self::assertTrue($this->isHeld($otherLine));

        $told = [];
        $line->setQuantity(1.0)->save($this->connection());
        $this->hold($cart);

        self::assertFalse($this->isHeld($line), 'Back to what was ordered: nothing more is held.');
        self::assertSame([['released', 1.0]], $told);
    }

    /** Three units, one ordered and one more held: the catalogue still has one to sell. */
    public function testTheCatalogueCountsOnlyTheUnitsAddedSinceTheOrder(): void
    {
        $this->takeTheStockAtCreation(true);
        $product = $this->product(3);
        [$cart, $line] = $this->orderedCart($product, 1.0);
        $line->setQuantity(2.0)->save($this->connection());

        $this->hold($cart);

        $model = ProductQuery::create()->findPk($product->getId(), $this->connection());
        self::assertSame('In stock', $this->getService(AvailabilityFilter::class)->getValue($model, 'en_US')[0]->getTitle());
    }

    /** Two lines of the same sale element: the units of the order are lent once, not to each line. */
    public function testTheUnitsOfTheOrderAreSharedBetweenTheLinesOfTheCart(): void
    {
        $this->takeTheStockAtCreation(true);
        $product = $this->product(3);
        [$cart, $line] = $this->orderedCart($product, 1.0);
        $secondLine = $this->factory->cartItem($cart, $product, null, ['quantity' => 1.0]);

        $this->hold($cart);

        self::assertFalse($this->isHeld($line));
        self::assertTrue($this->isHeld($secondLine));
        [$tooMuch] = $this->cartOf($product, 2.0);
        $this->assertRefused($tooMuch, $product);
    }

    /** The order is cancelled while its buyer is on the payment page, and its unit goes to another cart. */
    public function testAnOrderCancelledDuringThePaymentSendsItsBuyerBackToTheCheckOfTheStock(): void
    {
        [$cart, $product] = $this->cartReadyToPay(RetryingPaymentModule::getModuleCode());
        $otherCart = $this->payableCart($product, RetryingPaymentModule::getModuleCode());
        $this->pay($cart);
        $this->hold($cart);

        $this->ordersOf($cart)[0]->setCancelled($this->dispatcher);
        $this->hold($otherCart);

        try {
            $this->pay($cart);
            self::fail('The unit went to another cart.');
        } catch (StockReservationRefusedException) {
        }

        $this->pay($otherCart);
        self::assertCount(1, $this->ordersOf($cart), 'No second order for the first buyer.');
        self::assertSame(0.0, $this->stockOf($product), 'The unit is sold once.');
    }

    public function testAnOrderCancelledDuringThePaymentIsPlacedAgainWhenTheUnitIsStillThere(): void
    {
        [$cart, $product] = $this->cartReadyToPay(RetryingPaymentModule::getModuleCode());
        $this->pay($cart);
        $this->hold($cart);
        $this->ordersOf($cart)[0]->setCancelled($this->dispatcher);

        $this->hold($cart);
        $line = $cart->getCartItems()->getFirst();
        self::assertTrue($this->isHeld($line), 'The unit is back in the stock: held like any other.');
        $this->pay($cart);

        self::assertCount(2, $this->ordersOf($cart));
        self::assertSame(0.0, $this->stockOf($product));
    }

    /** A line the order covers starts no hold: the steps of the checkout spend nothing for it. */
    public function testComingBackToPaySpendsNoneOfTheBudgetOfHolds(): void
    {
        $this->takeTheStockAtCreation(true);
        $product = $this->product(5);
        [$cart, $line] = $this->orderedCart($product, 1.0);
        $limiter = static fn (string $id): RateLimiterFactory => new RateLimiterFactory(['id' => $id, 'policy' => 'sliding_window', 'limit' => 1, 'interval' => '1 hour'], new InMemoryStorage());
        $service = new StockReservationService(
            $this->getService(StockSettings::class),
            $this->getService(DatabaseReservedQuantity::class),
            $this->getService(StockRowLocker::class),
            $this->getService(CallerTransactionInterface::class),
            new StockReservationLimiter($limiter('cart'), $limiter('client'), new RequestStack()),
            $this->getService(StockReservationAnnouncer::class),
            $this->getService(HeldCartLineReader::class),
            $this->getService(UnpaidOrderStock::class),
        );

        $service->holdForCheckout($cart);
        $service->holdForCheckout($cart);
        $line->setQuantity(2.0)->save($this->connection());
        $service->holdForCheckout($cart);

        self::assertTrue($this->isHeld($line), 'The one hold of the budget was left for the unit added.');
    }

    public function testACancelledOrderLendsNothingToItsCart(): void
    {
        $this->takeTheStockAtCreation(true);
        $product = $this->product(1);
        [$cart, , $order] = $this->orderedCart($product, 1.0);
        $order->setCancelled($this->dispatcher);
        [$otherCart] = $this->cartOf($product, 1.0);
        $this->hold($otherCart);

        $this->assertRefused($cart, $product);
    }

    public function testAnOrderWhoseStockIsTakenAtThePaymentLendsNothingToItsCart(): void
    {
        $this->takeTheStockAtCreation(false);
        $product = $this->product(1);
        [$cart] = $this->orderedCart($product, 1.0);
        self::assertSame(1.0, $this->stockOf($product), 'Nothing left the stock yet.');
        [$otherCart] = $this->cartOf($product, 1.0);
        $this->hold($otherCart);

        $this->assertRefused($cart, $product);
    }

    /** Cancelled, then put back to not paid by the merchant: the order stands again, without the units it gave back. */
    public function testAnOrderReopenedAfterItsCancellationLendsNothingToItsCart(): void
    {
        $this->takeTheStockAtCreation(true);
        $product = $this->product(1);
        [$cart, , $order] = $this->orderedCart($product, 1.0);

        // Read again, as the request of the merchant does: the order just placed does not version its changes.
        OrderTableMap::clearInstancePool();
        $order = OrderQuery::create()->findPk($order->getId(), $this->connection());

        foreach ([OrderStatus::CODE_CANCELED, OrderStatus::CODE_NOT_PAID] as $code) {
            $this->dispatcher->dispatch(
                (new OrderEvent($order))->setStatus((int) OrderStatusQuery::create()->findOneByCode($code)?->getId())->forceStatusTransition(),
                TheliaEvents::ORDER_UPDATE_STATUS,
            );
        }

        self::assertSame(1.0, $this->stockOf($product));
        self::assertNotNull($this->getService(OrderFacade::class)->findUnpaidOrderOf($cart), 'It waits for its payment again.');
        [$otherCart] = $this->cartOf($product, 1.0);
        $this->hold($otherCart);

        $this->assertRefused($cart, $product);
    }

    public function testAQuantityRaisedSinceTheOrderIsHeldOnlyWithinTheStockLeft(): void
    {
        $this->takeTheStockAtCreation(true);
        $product = $this->product(3);
        [$cart, $line] = $this->orderedCart($product, 2.0);

        $line->setQuantity(3.0)->save($this->connection());
        $this->hold($cart);
        self::assertTrue($this->isHeld($line), 'Two units of the order and the one left.');

        $line->setQuantity(4.0)->save($this->connection());
        $this->assertRefused($cart, $product);
    }

    public function testTheUnitsAreLentOnTheStockTheOrderTookThemFrom(): void
    {
        $this->takeTheStockAtCreation(true);
        $product = $this->product(0);
        $saleUnit = $this->factory->saleUnit();
        $this->factory->saleUnitProductSaleElements($saleUnit, $product->getDefaultSaleElements(), 1.0);
        $context = $this->getService(SaleUnitContext::class);
        $context->setSaleUnit($saleUnit);

        try {
            [$cart, $line] = $this->orderedCart($product, 1.0, (int) $saleUnit->getId());
            $this->hold($cart);
            self::assertFalse($this->isHeld($line), 'Accepted, with nothing more to hold.');
        } finally {
            $context->reset();
        }

        // Moved to the national counter, which the order took nothing from.
        $cart->setSaleUnitId(null)->save($this->connection());
        $this->assertRefused($cart, $product);
    }

    /** The order took two units, one inside the pack and one alone: both would come back with it. */
    public function testTheComponentsOfAPackCountAsUnitsTheOrderTook(): void
    {
        $this->takeTheStockAtCreation(true);
        $service = $this->getService(BundleCompositionService::class);
        $product = $this->product(2);
        $bundle = $this->bundleProduct($this->factory, $service);
        $item = $service->addItem((int) $bundle->getId(), $this->saleElementsIdOf($product), '1');
        [$customer, $currency, $lang] = $this->aBuyer();
        $cart = $this->aCart($customer, $currency);
        $pack = $this->addBundleLine($cart, $bundle, [(int) $item->getId() => '1']);
        $line = $this->addSimpleLine($cart, $product);
        $this->placeOrder($cart, $customer, $currency, $lang);
        self::assertSame(0.0, $this->stockOf($product));

        $this->hold($cart);
        self::assertFalse($this->isHeld($line), 'Accepted, with nothing more to hold.');

        // The pack given up for a second unit bought alone.
        $pack->delete($this->connection());
        $line->setQuantity(2.0)->save($this->connection());
        $this->hold($cart);
        self::assertFalse($this->isHeld($line), 'Accepted, with nothing more to hold.');

        $line->setQuantity(3.0)->save($this->connection());
        $this->assertRefused($cart, $product);
    }

    /** The pack stays in the cart and uses the unit the order took: the product alone has none. */
    public function testTheUnitAPackUsesIsNotLentToTheProductAlone(): void
    {
        $this->takeTheStockAtCreation(true);
        $service = $this->getService(BundleCompositionService::class);
        $product = $this->product(1);
        $bundle = $this->bundleProduct($this->factory, $service);
        $item = $service->addItem((int) $bundle->getId(), $this->saleElementsIdOf($product), '1');
        [$customer, $currency, $lang] = $this->aBuyer();
        $cart = $this->aCart($customer, $currency);
        $this->addBundleLine($cart, $bundle, [(int) $item->getId() => '1']);
        $this->placeOrder($cart, $customer, $currency, $lang);
        $line = $this->addSimpleLine($cart, $product);

        $this->assertRefused($cart, $product);
        self::assertFalse($this->isHeld($line));

        // One unit back in stock: the product alone takes it, and holds it against the other carts.
        ProductSaleElementsQuery::create()->findPk($this->saleElementsIdOf($product))?->setQuantity(1)->save($this->connection());
        $this->hold($cart);
        self::assertTrue($this->isHeld($line));
        [$otherCart] = $this->cartOf($product, 1.0);
        $this->assertRefused($otherCart, $product);
    }

    /** Refused at the hold, before the payment replaces the unpaid order: the buyer keeps it. */
    public function testACartThatAsksMoreThanItsOrderTookLeavesTheOrderStanding(): void
    {
        $this->takeTheStockAtCreation(true);
        [$cart, $product] = $this->cartReadyToPay('Cheque');
        $this->pay($cart);
        $service = $this->getService(BundleCompositionService::class);
        $bundle = $this->bundleProduct($this->factory, $service);
        $item = $service->addItem((int) $bundle->getId(), $this->saleElementsIdOf($product), '1');
        $this->addBundleLine($cart, $bundle, [(int) $item->getId() => '1']);
        $cart->clearCartItems();

        try {
            $this->pay($cart);
            self::fail('Two units asked, one to sell.');
        } catch (StockReservationRefusedException) {
        }

        $orders = $this->ordersOf($cart);
        self::assertCount(1, $orders);
        self::assertFalse($orders[0]->isCancelled());
        self::assertSame(0.0, $this->stockOf($product));
    }

    private function hold(Cart $cart): void
    {
        $this->getService(CheckoutFacade::class)->holdStock($cart);
    }

    private function assertRefused(Cart $cart, Product $product): void
    {
        try {
            $this->hold($cart);
        } catch (StockReservationRefusedException $refusal) {
            self::assertSame($product->getRef(), $refusal->productReference);

            return;
        }

        self::fail('The stock does not cover this cart.');
    }

    /**
     * @return array{0: Cart, 1: CartItem, 2: Order}
     */
    private function orderedCart(Product $product, float $quantity, ?int $saleUnitId = null): array
    {
        [$customer, $currency, $lang] = $this->aBuyer();
        $cart = $this->aCart($customer, $currency);
        $cart->setSaleUnitId($saleUnitId)->save($this->connection());
        $line = $this->factory->cartItem($cart, $product, null, ['quantity' => $quantity]);

        return [$cart, $line, $this->placeOrder($cart, $customer, $currency, $lang)];
    }

    /**
     * @return array{0: Cart, 1: CartItem}
     */
    private function cartOf(Product $product, float $quantity): array
    {
        $cart = $this->factory->cart(null, ['currency' => $this->factory->currency()]);

        return [$cart, $this->factory->cartItem($cart, $product, null, ['quantity' => $quantity])];
    }

    private function isHeld(CartItem $line): bool
    {
        return 1 === (int) $this->connection()->query('SELECT COALESCE(reserved_until > NOW(), 0) FROM cart_item WHERE id = '.(int) $line->getId())->fetchColumn();
    }

    private function pay(Cart $cart): void
    {
        $this->getService(CheckoutFacade::class)->pay(new CheckoutDTO(
            $cart,
            deliveryAddressId: (int) $cart->getAddressDeliveryId(),
            invoiceAddressId: (int) $cart->getAddressInvoiceId(),
        ));
    }

    /**
     * @return array{0: Cart, 1: Product}
     */
    private function cartReadyToPay(string $paymentModuleCode, int $stock = 1): array
    {
        $this->openTheCheckout();
        $product = $this->product($stock);

        return [$this->payableCart($product, $paymentModuleCode), $product];
    }

    private function openTheCheckout(): void
    {
        $this->registerTheRetryingPaymentModule();
        $this->listen(TheliaEvents::MODULE_PAY, static fn (OrderPaymentEvent $event) => $event->stopPropagation());
        $this->listen(TheliaEvents::MODULE_PAYMENT_IS_VALID, static function (IsValidPaymentEvent $event): void {
            $event->setValidModule(true);
            $event->stopPropagation();
        });
        $this->listen(TheliaEvents::MODULE_DELIVERY_GET_POSTAGE, static function (DeliveryPostageEvent $event): void {
            $event->setValidModule(true);
            $event->setPostage(new OrderPostage(0.0, 0.0, 'VAT'));
            $event->stopPropagation();
        });

        foreach (ConsentQuery::create()->filterByMandatory(1)->find($this->connection()) as $consent) {
            $consent->setActive(0)->save($this->connection());
        }
        $this->getService(ConsentProvider::class)->forgetCache();

        $area = (new Area())->setName('Unpaid order test area');
        $area->save($this->connection());
        (new CountryArea())->setAreaId($area->getId())->setCountryId($this->buyerCountry()->getId())->save($this->connection());
        (new AreaDeliveryModule())->setAreaId($area->getId())->setDeliveryModuleId($this->deliveryModuleId())->save($this->connection());
    }

    private function deliveryModuleId(): int
    {
        return (int) ModuleQuery::create()->findOneByCode('CustomDelivery')?->getId();
    }

    private function payableCart(Product $product, string $paymentModuleCode, float $quantity = 1.0): Cart
    {
        [$customer, $currency] = $this->aBuyer();
        $cart = $this->aCart($customer, $currency);
        $this->factory->cartItem($cart, $product, null, ['quantity' => $quantity]);
        $cart
            ->setAddressDeliveryId($this->factory->cartAddress(null, $this->buyerCountry())->getId())
            ->setAddressInvoiceId($this->factory->cartAddress(null, $this->buyerCountry())->getId())
            ->setDeliveryModuleId($this->deliveryModuleId())
            ->setPaymentModuleId(ModuleQuery::create()->findOneByCode($paymentModuleCode)?->getId())
            ->setPostage('0')
            ->setPostageTax('0')
            ->save($this->connection());

        return $cart;
    }

    /** The module row the core instantiates the test module from, written in the transaction of the test. */
    private function registerTheRetryingPaymentModule(): void
    {
        (new Module())
            ->setCode(RetryingPaymentModule::getModuleCode())
            ->setFullNamespace(RetryingPaymentModule::class)
            ->setVersion('1.0.0')
            ->setType(BaseModule::PAYMENT_MODULE_TYPE)
            ->setCategory('payment')
            ->setActivate(BaseModule::IS_ACTIVATED)
            ->save($this->connection());
        static::getContainer()->set('module.'.RetryingPaymentModule::getModuleCode(), new RetryingPaymentModule());
    }

    private function takeTheStockAtCreation(bool $atCreation): void
    {
        $this->listen(
            TheliaEvents::getModuleEvent(TheliaEvents::MODULE_PAYMENT_MANAGE_STOCK, 'Cheque'),
            static fn (ManageStockOnCreationEvent $event): ManageStockOnCreationEvent => $event->setManageStock($atCreation),
        );
    }

    private function listen(string $eventName, callable $listener): void
    {
        $this->dispatcher->addListener($eventName, $listener, 512);
        $this->registeredListeners[] = [$eventName, $listener];
    }

    private function product(int $stock): Product
    {
        return $this->factory->product($this->factory->category(), $this->factory->taxRule(), $this->factory->currency(), ['baseQuantity' => $stock]);
    }

    /**
     * @return list<Order>
     */
    private function ordersOf(Cart $cart): array
    {
        return OrderQuery::create()->filterByCartId($cart->getId())->orderById()->find($this->connection())->getData();
    }

    private function stockOf(Product $product): float
    {
        return (float) $this->connection()->query('SELECT quantity FROM product_sale_elements WHERE id = '.$this->saleElementsIdOf($product))->fetchColumn();
    }

    private function connection(): ConnectionWrapper
    {
        return Propel::getWriteConnection(CartItemTableMap::DATABASE_NAME);
    }
}
