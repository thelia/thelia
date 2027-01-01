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

namespace Thelia\Tests\Integration\Api;

use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\Payment\ManageStockOnCreationEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Model\Cart;
use Thelia\Model\CartItem;
use Thelia\Model\CartItemQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Customer;
use Thelia\Model\Map\CartItemTableMap;
use Thelia\Model\Map\ProductSaleElementsTableMap;
use Thelia\Model\Product;
use Thelia\Test\ApiTestCase;
use Thelia\Test\FixtureFactory;
use Thelia\Tests\Support\Order\PlacesBundleOrders;

/**
 * The front API lets a buyer change the cart of an order they did not pay within the units this
 * order took from the stock.
 */
final class CartItemOfAnUnpaidOrderTest extends ApiTestCase
{
    use PlacesBundleOrders;

    private FixtureFactory $factory;

    private EventDispatcherInterface $dispatcher;

    private \Closure $stockListener;

    /** @var array<string, string|null> */
    private array $settingsBefore = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['check-available-stock', 'allow_negative_stock'] as $name) {
            $this->settingsBefore[$name] = ConfigQuery::create()->findOneByName($name)?->getValue();
        }

        ConfigQuery::write('check-available-stock', '1');
        ConfigQuery::write('allow_negative_stock', '0');
        ConfigQuery::resetCache();
        $this->factory = $this->createFixtureFactory();
        $this->dispatcher = $this->getService('event_dispatcher');
        $this->stockListener = static fn (ManageStockOnCreationEvent $event): ManageStockOnCreationEvent => $event->setManageStock(true);
        $this->dispatcher->addListener(self::stockEvent(), $this->stockListener, 512);
    }

    protected function tearDown(): void
    {
        $this->dispatcher->removeListener(self::stockEvent(), $this->stockListener);

        foreach ($this->settingsBefore as $name => $value) {
            ConfigQuery::write($name, $value ?? '');
        }

        ConfigQuery::resetCache();

        parent::tearDown();
    }

    public function testTheBuyerLowersTheirLineThenAddsTheUnitBack(): void
    {
        [$customer, $cart, $product, $line] = $this->orderedCart();
        $token = $this->authenticateAsCustomer($customer);

        $lowered = $this->jsonRequest('PUT', '/api/front/cart_items/'.$line->getId(), ['quantity' => 1], $token);
        self::assertSame(200, $lowered->getStatusCode(), (string) $lowered->getContent());
        self::assertSame(1.0, $this->quantityOf($line));

        self::assertSame(201, $this->add($cart, $product, $token));
        self::assertSame(2.0, $this->quantityOf($line));

        self::assertSame(422, $this->add($cart, $product, $token), 'The order holds two units, not three.');
        self::assertSame(2.0, $this->quantityOf($line));
    }

    public function testAnotherCustomerIsRefusedTheUnits(): void
    {
        [, , $product] = $this->orderedCart();
        $other = $this->factory->customer($this->factory->customerTitle(), ['password' => 'password']);
        $cart = $this->factory->cart($other);

        self::assertSame(422, $this->add($cart, $product, $this->authenticateAsCustomer($other)));
        self::assertSame(0, CartItemQuery::create()->filterByCartId($cart->getId())->count());
    }

    private function add(Cart $cart, Product $product, string $token): int
    {
        return $this->jsonRequest('POST', '/api/front/cart_items', [
            'cart' => '/api/front/carts/'.$cart->getId(),
            'productSaleElements' => '/api/front/product_sale_elements/'.$this->saleElementsIdOf($product),
            'quantity' => 1,
        ], $token)->getStatusCode();
    }

    /**
     * @return array{0: Customer, 1: Cart, 2: Product, 3: CartItem}
     */
    private function orderedCart(): array
    {
        $customer = $this->factory->customer($this->factory->customerTitle(), ['password' => 'password']);
        $currency = $this->factory->currency();
        $cart = $this->aCart($customer, $currency);
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), $currency, ['baseQuantity' => 2]);
        $line = $this->factory->cartItem($cart, $product, null, ['quantity' => 2.0]);
        $this->placeOrder($cart, $customer, $currency, $this->factory->lang());
        // Read again, as the next request of the buyer does.
        CartItemTableMap::clearInstancePool();
        ProductSaleElementsTableMap::clearInstancePool();
        self::assertSame(0.0, $this->stockOfProduct($product), 'The order took the last units.');

        return [$customer, $cart, $product, $line];
    }

    private function quantityOf(CartItem $line): float
    {
        return (float) CartItemQuery::create()->filterById($line->getId())->select('Quantity')->findOne();
    }

    private static function stockEvent(): string
    {
        return TheliaEvents::getModuleEvent(TheliaEvents::MODULE_PAYMENT_MANAGE_STOCK, 'Cheque');
    }
}
