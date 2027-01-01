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

namespace Thelia\Tests\Integration\Domain\Cart;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\HttpFoundation\RequestStack;
use Thelia\Core\Event\Cart\CartEvent;
use Thelia\Core\Event\Payment\ManageStockOnCreationEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Form\TheliaFormFactory;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Domain\Cart\CartFacade;
use Thelia\Domain\Cart\DTO\CartItemAddDTO;
use Thelia\Domain\Cart\DTO\CartItemUpdateQuantityDTO;
use Thelia\Domain\Cart\Exception\NotEnoughStockException;
use Thelia\Domain\Catalog\Bundle\BundleCompositionService;
use Thelia\Domain\Catalog\DTO\ReferenceQuantity;
use Thelia\Domain\Catalog\DTO\ReferenceQuantityLines;
use Thelia\Domain\Catalog\Stock\SellableStock;
use Thelia\Domain\Catalog\Stock\StockSettings;
use Thelia\Domain\Catalog\Stock\VisitorCart;
use Thelia\Domain\Checkout\CheckoutFacade;
use Thelia\Domain\Order\OrderFacade;
use Thelia\Domain\Promotion\Coupon\OfferedLine\OfferedLineProviderInterface;
use Thelia\Domain\Promotion\Coupon\OfferedLine\OfferedLineRequest;
use Thelia\Domain\Promotion\Coupon\Service\OfferedCartLineService;
use Thelia\Domain\Promotion\Coupon\Type\CouponInterface;
use Thelia\Domain\QuickOrder\DTO\QuickOrderLine;
use Thelia\Domain\QuickOrder\Enum\LineStatus;
use Thelia\Domain\QuickOrder\QuickOrderFacade;
use Thelia\Domain\SaleUnit\SaleUnitContext;
use Thelia\Form\CartAdd;
use Thelia\Model\Cart;
use Thelia\Model\CartItem;
use Thelia\Model\CartItemQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Coupon;
use Thelia\Model\Customer;
use Thelia\Model\Order;
use Thelia\Model\Product;
use Thelia\Test\ActionIntegrationTestCase;
use Thelia\Tests\Integration\Domain\Catalog\Bundle\BuildsBundles;
use Thelia\Tests\Support\Order\PlacesBundleOrders;
use Thelia\Tests\Support\Order\RecordsStatements;
use Thelia\Tests\Support\Stock\TestCallerTransaction;

/**
 * A buyer back on their cart after an order they did not pay: the units this order took are out of
 * the stock already, and are not missing to its own cart. Nobody else gets them.
 */
final class CartOfAnUnpaidOrderTest extends ActionIntegrationTestCase
{
    use BuildsBundles;
    use PlacesBundleOrders;
    use RecordsStatements;

    private ?\Closure $stockListener = null;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        ConfigQuery::write('check-available-stock', '1');
        ConfigQuery::write('allow_negative_stock', '0');
        ConfigQuery::write(StockSettings::RESERVATION_ENABLED, '0');
        ConfigQuery::resetCache();
        $this->takeTheStockAtCreation(true);
        $this->getService(VisitorCart::class)->reset();
    }

    protected function tearDown(): void
    {
        $this->forgetTheStockListener();
        ConfigQuery::resetCache();
        $this->getService(TestCallerTransaction::class)->reset();
        $this->getService(VisitorCart::class)->reset();
        $this->session()->remove(Session::SESSION_CART_ID_NAME);

        parent::tearDown();
    }

    public function testTheQuantityIsLoweredThenRaisedBackToWhatTheOrderHolds(): void
    {
        $product = $this->product(2);
        [$cart, $line] = $this->orderedCart($product, 2.0);
        self::assertSame(0.0, $this->stockOfProduct($product), 'The order took the last units.');

        $this->change($cart, $line, 1.0);
        self::assertSame(1.0, $this->quantityOf($line));

        $this->change($cart, $line, 2.0);
        self::assertSame(2.0, $this->quantityOf($line));

        $this->assertChangeRefused($cart, $line, 3.0);
        self::assertSame(0.0, $this->stockOfProduct($product), 'The stock itself does not move.');
    }

    public function testTheUnitsOfTheOrderAddToTheOnesLeft(): void
    {
        $product = $this->product(3);
        [$cart, $line] = $this->orderedCart($product, 2.0);

        self::assertSame(1.0, $this->stockOfProduct($product));

        $this->assertChangeRefused($cart, $line, 4.0);
        self::assertSame(2.0, $this->quantityOf($line));

        $this->change($cart, $line, 3.0);
        self::assertSame(3.0, $this->quantityOf($line), 'Two units of the order and the one left.');
    }

    /** The reservation of the stock counts the units of the order on its own: they are never counted twice. */
    public function testAShopThatReservesItsStockCountsTheUnitsOnce(): void
    {
        $this->reserveTheStock();
        $product = $this->product(3);
        [$cart, $line] = $this->orderedCart($product, 2.0);
        $otherCart = $this->factory->cart(null, ['currency' => $this->factory->currency()]);
        $this->factory->cartItem($otherCart, $product, null, ['quantity' => 1.0]);
        $this->getService(CheckoutFacade::class)->holdStock($otherCart);

        $this->change($cart, $line, 1.0);
        $this->getService(CheckoutFacade::class)->holdStock($cart);
        $this->change($cart, $line, 2.0);
        self::assertSame(2.0, $this->quantityOf($line));

        $this->assertChangeRefused($cart, $line, 3.0);
    }

    public function testAnotherCartNeverGetsTheUnits(): void
    {
        $product = $this->product(2);
        [$cart] = $this->orderedCart($product, 2.0);
        $otherCart = $this->factory->cart(null, ['currency' => $this->factory->currency()]);
        $otherLine = $this->factory->cartItem($otherCart, $product, null, ['quantity' => 2.0]);

        $this->assertChangeRefused($otherCart, $otherLine, 1.0);
        self::assertNotSame($cart->getId(), $otherCart->getId());

        $this->expectException(NotEnoughStockException::class);
        $this->add($this->factory->cart(null, ['currency' => $this->factory->currency()]), $product, 1.0);
    }

    public function testACancelledOrderLendsNothing(): void
    {
        $product = $this->product(2);
        [$cart, $line, $order] = $this->orderedCart($product, 2.0);
        $order->setCancelled($this->dispatcher);
        self::assertSame(2.0, $this->stockOfProduct($product), 'The units are back.');

        $this->assertChangeRefused($cart, $line, 3.0);
    }

    public function testAnOrderThatTookNothingLendsNothing(): void
    {
        $this->takeTheStockAtCreation(false);
        $product = $this->product(2);
        [$cart, $line] = $this->orderedCart($product, 2.0);
        self::assertSame(2.0, $this->stockOfProduct($product));

        $this->assertChangeRefused($cart, $line, 3.0);
    }

    public function testALineRemovedIsAddedBack(): void
    {
        $product = $this->product(2);
        [$cart, $line] = $this->orderedCart($product, 2.0);
        $line->delete();
        $cart->clearCartItems();

        $added = $this->add($cart, $product, 1.0);
        self::assertSame(1.0, $this->quantityOf($added));

        $this->add($cart, $product, 1.0);
        self::assertSame(2.0, $this->quantityOf($added), 'An addition joins the line.');

        $this->add($cart, $product, 1.0);
        self::assertSame(2.0, $this->quantityOf($added), 'Beyond the units of the order, the line keeps what it had.');
    }

    public function testThePackIsLoweredWhenItsOrderHoldsTheLastComponents(): void
    {
        [$cart, $line, $bundle, $component] = $this->orderedCartOfPacks();
        self::assertSame(0.0, $this->stockOfProduct($component));

        $this->change($cart, $line, 1.0);
        self::assertSame(1.0, $this->quantityOf($line));

        $this->add($cart, $bundle, 1.0);
        self::assertSame(2.0, $this->quantityOf($line), 'One pack more joins the line.');

        $this->assertChangeRefused($cart, $line, 3.0);
    }

    /** The order took the last unit inside a pack that is still in the cart: the unit is not lent to a second line. */
    public function testTheUnitOfAPackKeptInTheCartIsNotLentToTheProductAlone(): void
    {
        [$cart, $pack, , $component, $order] = $this->orderedCartOfPacks(1, 1.0);

        try {
            $this->add($cart, $component, 1.0);
            self::fail('The pack uses the unit the order took.');
        } catch (NotEnoughStockException) {
        }

        self::assertSame(1, CartItemQuery::create()->filterByCartId($cart->getId())->count());
        $this->assertTheOrderStands($cart, $order, $component);

        // The pack given up, the unit is free for the product alone.
        $pack->delete();
        $cart->clearCartItems();
        self::assertSame(1.0, $this->quantityOf($this->add($cart, $component, 1.0)));
    }

    public function testTheUnitOfALineKeptInTheCartIsNotLentToAPack(): void
    {
        [$bundle, $component] = $this->packOfOne(1);
        [$cart, , $order] = $this->orderedCart($component, 1.0);

        try {
            $this->add($cart, $bundle, 1.0);
            self::fail('The line uses the unit the order took.');
        } catch (NotEnoughStockException) {
        }

        $this->assertTheOrderStands($cart, $order, $component);
    }

    /** The unit left covers the product alone, but the pack raised since the order uses it. */
    public function testAUnitLeftThatAPackUsesIsNotSoldTwice(): void
    {
        [$cart, $pack, , $component, $order] = $this->orderedCartOfPacks(2, 1.0);
        $this->change($cart, $pack, 2.0);
        self::assertSame(2.0, $this->quantityOf($pack), 'The unit of the order and the one left.');

        try {
            $this->add($cart, $component, 1.0);
            self::fail('Three units asked, two to sell.');
        } catch (NotEnoughStockException) {
        }

        self::assertFalse($order->isCancelled());
        self::assertSame(1.0, $this->stockOfProduct($component));
    }

    public function testThePackAndTheProductAloneShareTheUnitsOfTheOrder(): void
    {
        [$cart, , , $component] = $this->orderedCartOfPacks(3, 1.0);
        $line = $this->add($cart, $component, 1.0);
        $this->change($cart, $line, 2.0);
        self::assertSame(2.0, $this->quantityOf($line), 'One unit in the pack, two alone: the three of the shop.');

        $this->assertChangeRefused($cart, $line, 3.0);
    }

    public function testACartWithoutAnUnpaidOrderKeepsItsLineByLineCheck(): void
    {
        [$bundle, $component] = $this->packOfOne(1);
        $cart = $this->factory->cart(null, ['currency' => $this->factory->currency()]);

        $this->add($cart, $bundle, 1.0);
        $this->add($cart, $component, 1.0);

        self::assertSame(2, CartItemQuery::create()->filterByCartId($cart->getId())->count(), 'The checkout judges the total.');
    }

    #[DataProvider('packsOfTheForm')]
    public function testTheAdditionFormAcceptsThePackTheOrderHolds(float $quantity, bool $valid): void
    {
        [$cart, $line, $bundle] = $this->orderedCartOfPacks();
        $this->change($cart, $line, 1.0);
        $this->session()->set(Session::SESSION_CART_ID_NAME, $cart->getId());

        self::assertSame($valid, $this->isAcceptedByTheForm($bundle, $quantity));
    }

    /**
     * @return iterable<string, array{float, bool}>
     */
    public static function packsOfTheForm(): iterable
    {
        yield 'the pack given up' => [1.0, true];
        yield 'one more' => [2.0, false];
    }

    public function testTheAdditionFormRefusesThePackToAnotherVisitor(): void
    {
        [, , $bundle] = $this->orderedCartOfPacks();
        $this->session()->set(Session::SESSION_CART_ID_NAME, $this->factory->cart(null, ['currency' => $this->factory->currency()])->getId());

        self::assertFalse($this->isAcceptedByTheForm($bundle, 1.0));
    }

    public function testTheQuickOrderAddsThePackTheOrderHolds(): void
    {
        [$cart, $line, $bundle] = $this->orderedCartOfPacks();
        $this->change($cart, $line, 1.0);

        $added = $this->quickOrder($cart, $bundle, 1.0);
        self::assertTrue($added->added, 'Status: '.$added->status->name);
        self::assertSame(2.0, $this->quantityOf($line));

        self::assertFalse($this->quickOrder($cart, $bundle, 1.0)->added);
        self::assertSame(2.0, $this->quantityOf($line));
    }

    public function testTheQuickOrderRefusesTheUnitAPackOfTheCartUses(): void
    {
        [$cart, , , $component, $order] = $this->orderedCartOfPacks(1, 1.0);

        self::assertFalse($this->quickOrder($cart, $component, 1.0)->added);
        $this->assertTheOrderStands($cart, $order, $component);
    }

    /** Each line is covered alone: the second one is refused by the cart, and the first one stays. */
    public function testAQuickOrderOfThePackAndItsComponentSellsTheUnitOnce(): void
    {
        [$cart, $line, $bundle, $component] = $this->orderedCartOfPacks(1, 1.0);
        $line->delete();
        $cart->clearCartItems();

        $table = $this->getService(QuickOrderFacade::class)->addToCart($this->customer, $cart, new ReferenceQuantityLines([
            new ReferenceQuantity((string) $bundle->getDefaultSaleElements()->getRef(), 1.0),
            new ReferenceQuantity((string) $component->getDefaultSaleElements()->getRef(), 1.0),
        ]));

        self::assertTrue($table->lines[0]->added);
        self::assertFalse($table->lines[1]->added);
        self::assertSame(0.0, $table->lines[1]->availableQuantity);
        self::assertSame(1, CartItemQuery::create()->filterByCartId($cart->getId())->count());
    }

    public function testAGiftThatIsAPackTheOrderHoldsStaysInTheCart(): void
    {
        $promotion = $this->factory->coupon();
        [$cart, $line, $bundle] = $this->orderedCartOfPacks(1, 1.0);
        $line->setIsOffered(1)->setOfferedByCouponId($promotion->getId())->save();
        $service = $this->getService(OfferedCartLineService::class);

        try {
            self::assertFalse($service->reconcile([$this->offer($promotion, $bundle)], $cart));
            self::assertSame([], $service->getUnavailablePromotions());
        } finally {
            $service->reset();
        }

        self::assertSame(1.0, $this->quantityOf($line));
    }

    #[DataProvider('quantitiesOfTheForm')]
    public function testTheAdditionFormAcceptsWhatTheOrderHolds(float $quantity, bool $valid): void
    {
        $product = $this->product(2);
        [$cart] = $this->orderedCart($product, 2.0);
        $this->session()->set(Session::SESSION_CART_ID_NAME, $cart->getId());

        self::assertSame($valid, $this->isAcceptedByTheForm($product, $quantity));
    }

    /**
     * @return iterable<string, array{float, bool}>
     */
    public static function quantitiesOfTheForm(): iterable
    {
        yield 'the units of the order' => [2.0, true];
        yield 'one more' => [3.0, false];
    }

    public function testTheAdditionFormRefusesTheUnitsToAnotherVisitor(): void
    {
        $product = $this->product(2);
        $this->orderedCart($product, 2.0);
        $otherCart = $this->factory->cart(null, ['currency' => $this->factory->currency()]);
        $this->session()->set(Session::SESSION_CART_ID_NAME, $otherCart->getId());

        self::assertFalse($this->isAcceptedByTheForm($product, 1.0));
    }

    public function testTheQuickOrderAddsWhatTheOrderHolds(): void
    {
        $product = $this->product(2);
        [$cart, $line] = $this->orderedCart($product, 2.0);
        $line->setQuantity(1.0)->save();

        $added = $this->quickOrder($cart, $product, 1.0);
        self::assertTrue($added->added, 'Status: '.$added->status->name);
        self::assertSame(2.0, $this->quantityOf($line));
    }

    public function testTheQuickOrderTellsWhatIsLeftForTheCart(): void
    {
        $product = $this->product(3);
        [$cart, $line] = $this->orderedCart($product, 2.0);

        $refused = $this->quickOrder($cart, $product, 2.0);

        self::assertFalse($refused->added);
        self::assertSame(LineStatus::QuantityRefused, $refused->status);
        self::assertSame(1.0, $refused->availableQuantity, 'Two of the order and one left, two of them in the line.');
        self::assertSame(2.0, $this->quantityOf($line));
    }

    public function testAGiftTheOrderHoldsStaysInTheCart(): void
    {
        $gift = $this->product(1);
        $promotion = $this->factory->coupon();
        [$this->customer, $currency, $lang] = $this->aBuyer();
        $cart = $this->aCart($this->customer, $currency);
        $line = $this->factory->cartItem($cart, $gift, null, ['quantity' => 1.0, 'isOffered' => 1, 'offeredByCouponId' => $promotion->getId()]);
        $this->placeOrder($cart, $this->customer, $currency, $lang);
        self::assertSame(0.0, $this->stockOfProduct($gift));

        $service = $this->getService(OfferedCartLineService::class);

        try {
            self::assertFalse($service->reconcile([$this->offer($promotion, $gift)], $cart));
            self::assertSame([], $service->getUnavailablePromotions());
        } finally {
            $service->reset();
        }

        self::assertSame(1.0, $this->quantityOf($line));
    }

    public function testTheCartShowsWhatALineMayStillBe(): void
    {
        $product = $this->product(2);
        [$cart, $line] = $this->orderedCart($product, 2.0);

        self::assertSame(2.0, $this->getService(SellableStock::class)->forCart($cart)[(int) $line->getId()]['available']);
    }

    public function testTheLineSurvivesAChangeOfSaleUnit(): void
    {
        [$cart, $line] = $this->orderedCart($this->product(2), 2.0);

        $this->moveToAnotherSaleUnit($cart);

        self::assertSame(2.0, $this->quantityOf($line));
    }

    public function testThePackSurvivesAChangeOfSaleUnit(): void
    {
        [$cart, $line] = $this->orderedCartOfPacks();

        $this->moveToAnotherSaleUnit($cart);

        self::assertSame(2.0, $this->quantityOf($line));
    }

    /** Neither sale unit keeps a stock of its own: the order and the cart draw on the national counter. */
    private function moveToAnotherSaleUnit(Cart $cart): void
    {
        $context = $this->getService(SaleUnitContext::class);
        $saleUnit = $this->factory->saleUnit();
        $context->setSaleUnit($saleUnit);
        $cart->clearCartItems();

        try {
            $this->dispatcher->dispatch(new CartEvent($cart), TheliaEvents::CART_FOLLOW_SALE_UNIT);
        } finally {
            $context->reset();
        }

        self::assertSame($saleUnit->getId(), $cart->getSaleUnitId(), 'Control: the cart moved.');
    }

    /** The stock covers the quantity: whether an order waits for its payment is not even asked. */
    public function testACartTheStockCoversReadsNoOrder(): void
    {
        $product = $this->product(5);
        $cart = $this->factory->cart(null, ['currency' => $this->factory->currency()]);
        $line = $this->factory->cartItem($cart, $product, null, ['quantity' => 1.0]);

        self::assertSame(0, $this->readsOfTheUnpaidOrder(function () use ($cart, $line, $product): void {
            $this->change($cart, $line, 2.0);
            $this->add($cart, $product, 1.0);
            $this->getService(SellableStock::class)->forCart($cart);
        }));
        self::assertSame(1, $this->readsOfTheUnpaidOrder(fn () => $this->assertChangeRefused($cart, $line, 6.0)), 'Control: a short line asks.');
    }

    private function readsOfTheUnpaidOrder(callable $run): int
    {
        return \count(array_filter(
            $this->statementsDuring($run),
            static fn (string $statement): bool => str_contains($statement, 'WHERE `order`.`cart_id`') && str_contains($statement, 'ORDER BY `order`.`id` DESC'),
        ));
    }

    private function change(Cart $cart, CartItem $line, float $quantity): void
    {
        $this->getService(CartFacade::class)->updateItemQuantity(new CartItemUpdateQuantityDTO($cart, (int) $line->getId(), $quantity));
    }

    private function assertChangeRefused(Cart $cart, CartItem $line, float $quantity): void
    {
        $before = $this->quantityOf($line);

        try {
            $this->change($cart, $line, $quantity);
        } catch (NotEnoughStockException) {
            self::assertSame($before, $this->quantityOf($line));

            return;
        }

        self::fail('The stock does not cover this quantity.');
    }

    private function add(Cart $cart, Product $product, float $quantity): CartItem
    {
        return $this->getService(CartFacade::class)->addItem(new CartItemAddDTO($cart, (int) $product->getId(), $this->saleElementsIdOf($product), $quantity));
    }

    private function quickOrder(Cart $cart, Product $product, float $quantity): QuickOrderLine
    {
        $reference = (string) $product->getDefaultSaleElements()->getRef();

        return $this->getService(QuickOrderFacade::class)
            ->addToCart($this->customer, $cart, new ReferenceQuantityLines([new ReferenceQuantity($reference, $quantity)]))
            ->lines[0];
    }

    private function isAcceptedByTheForm(Product $product, float $quantity): bool
    {
        $form = $this->getService(TheliaFormFactory::class)
            ->createForm(CartAdd::class, FormType::class, [], ['csrf_protection' => false])
            ->getForm();
        $form->submit([
            'product' => (string) $product->getId(),
            'product_sale_elements_id' => (string) $this->saleElementsIdOf($product),
            'quantity' => (string) $quantity,
            'append' => '1',
            'newness' => '0',
        ]);

        return $form->isValid();
    }

    /**
     * @return array{0: Cart, 1: CartItem, 2: Order}
     */
    private function orderedCart(Product $product, float $quantity): array
    {
        [$this->customer, $currency, $lang] = $this->aBuyer();
        $cart = $this->aCart($this->customer, $currency);
        $line = $this->factory->cartItem($cart, $product, null, ['quantity' => $quantity]);

        return [$cart, $line, $this->placeOrder($cart, $this->customer, $currency, $lang)];
    }

    /**
     * Packs of one component each, ordered.
     *
     * @return array{0: Cart, 1: CartItem, 2: Product, 3: Product, 4: Order} the cart, its line, the pack, its component and the order
     */
    private function orderedCartOfPacks(int $stock = 2, float $quantity = 2.0): array
    {
        [$bundle, $component, $itemId] = $this->packOfOne($stock);
        [$this->customer, $currency, $lang] = $this->aBuyer();
        $cart = $this->aCart($this->customer, $currency);
        $line = $this->addBundleLine($cart, $bundle, [$itemId => '1'], $quantity);

        return [$cart, $line, $bundle, $component, $this->placeOrder($cart, $this->customer, $currency, $lang)];
    }

    /**
     * @return array{0: Product, 1: Product, 2: int} the pack, its component and the item that holds it
     */
    private function packOfOne(int $stock): array
    {
        $service = $this->getService(BundleCompositionService::class);
        $component = $this->product($stock);
        $bundle = $this->bundleProduct($this->factory, $service);

        return [$bundle, $component, (int) $service->addItem((int) $bundle->getId(), $this->saleElementsIdOf($component), '1')->getId()];
    }

    private function assertTheOrderStands(Cart $cart, Order $order, Product $product): void
    {
        self::assertSame($order->getId(), $this->getService(OrderFacade::class)->findUnpaidOrderOf($cart)?->getId());
        self::assertSame(0.0, $this->stockOfProduct($product), 'The order still holds its unit.');
    }

    private function offer(Coupon $promotion, Product $gift): CouponInterface&OfferedLineProviderInterface
    {
        $offer = $this->createStubForIntersectionOfInterfaces([CouponInterface::class, OfferedLineProviderInterface::class]);
        $offer->method('getOfferedLineRequests')->willReturn([new OfferedLineRequest((int) $gift->getId(), 1, (int) $promotion->getId())]);
        $offer->method('getTitle')->willReturn('Offer');
        $offer->method('getCode')->willReturn('OFFER');

        return $offer;
    }

    private function quantityOf(CartItem $line): float
    {
        return (float) CartItemQuery::create()->filterById($line->getId())->select('Quantity')->findOne();
    }

    private function product(int $stock): Product
    {
        return $this->factory->product($this->factory->category(), $this->factory->taxRule(), $this->factory->currency(), ['baseQuantity' => $stock]);
    }

    private function reserveTheStock(): void
    {
        ConfigQuery::write(StockSettings::RESERVATION_ENABLED, '1');
        ConfigQuery::write(StockSettings::RESERVATION_SCOPE, 'checkout');
        ConfigQuery::write(StockSettings::RESERVATION_DURATION, '15');
        ConfigQuery::resetCache();
        // The transaction this test wraps itself in is not one of a caller: a hold runs in it.
        $this->getService(TestCallerTransaction::class)->ignoreTheLevelsOpenOn($this->getPropelConnection());
    }

    private function takeTheStockAtCreation(bool $atCreation): void
    {
        $this->forgetTheStockListener();
        $this->stockListener = static fn (ManageStockOnCreationEvent $event): ManageStockOnCreationEvent => $event->setManageStock($atCreation);
        $this->dispatcher->addListener(TheliaEvents::getModuleEvent(TheliaEvents::MODULE_PAYMENT_MANAGE_STOCK, 'Cheque'), $this->stockListener, 512);
    }

    private function forgetTheStockListener(): void
    {
        if (null !== $this->stockListener) {
            $this->dispatcher->removeListener(TheliaEvents::getModuleEvent(TheliaEvents::MODULE_PAYMENT_MANAGE_STOCK, 'Cheque'), $this->stockListener);
            $this->stockListener = null;
        }
    }

    private function session(): Session
    {
        $session = $this->getService(RequestStack::class)->getCurrentRequest()?->getSession();
        self::assertInstanceOf(Session::class, $session);

        return $session;
    }
}
