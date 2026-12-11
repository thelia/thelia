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

namespace Thelia\Tests\Integration\Domain\Pricing\PriceList;

use Thelia\Core\Event\Cart\CartEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Model\Cart;
use Thelia\Model\CartItem;
use Thelia\Model\CartItemQuery;
use Thelia\Model\Currency;
use Thelia\Model\Customer;
use Thelia\Model\Product;
use Thelia\Model\ProductSaleElements;
use Thelia\Test\ActionIntegrationTestCase;

/**
 * A line that loses quantity steps down tier by tier, to the catalog price under the first tier.
 *
 * List of the group: 5 units at 90, 10 units at 85; catalog price 100.
 */
final class PriceListCartTierDescentTest extends ActionIntegrationTestCase
{
    use PriceListFixtures;

    private Customer $member;

    private Product $product;

    private ProductSaleElements $pse;

    protected function setUp(): void
    {
        parent::setUp();

        $group = $this->factory->customerGroup('pro');
        $this->member = $this->memberOf($group);
        $this->product = $this->pricedProduct();
        $this->pse = $this->product->getDefaultSaleElements();
        $list = $this->priceList('DESCENT', Currency::getDefaultCurrency());
        $this->assignToGroup($list, $group);
        $this->priceListItem($list, $this->pse, '90', 5);
        $this->priceListItem($list, $this->pse, '85', 10);
        $this->forgetRequestMemos();
    }

    protected function tearDown(): void
    {
        $this->forgetRequestMemos();

        parent::tearDown();
    }

    public function testAQuantityLoweredStepByStepWalksDownTheTiersToTheCatalogPrice(): void
    {
        $cart = $this->factory->cart($this->member, ['currency' => Currency::getDefaultCurrency()]);
        $line = $this->addToCart($cart, 12);
        self::assertSame('85.000000', $line->getPrice(), '12 units');

        foreach ([7 => '90.000000', 2 => '100.000000'] as $quantity => $price) {
            $event = new CartEvent($cart);
            $event->setCartItemId($line->getId())->setQuantity($quantity);
            $this->dispatch($event, TheliaEvents::CART_UPDATEITEM);

            $reloaded = CartItemQuery::create()->findPk($line->getId()) ?? self::fail('The line is gone.');
            self::assertSame($price, $reloaded->getPrice(), \sprintf('%d units', $quantity));
            self::assertSame($price, $reloaded->getPromoPrice(), \sprintf('%d units', $quantity));
        }
    }

    public function testTheSameCombinationAddedTwiceStaysOneLinePricedOnItsTotalQuantity(): void
    {
        $cart = $this->factory->cart($this->member, ['currency' => Currency::getDefaultCurrency()]);

        $this->addToCart($cart, 4);
        $line = $this->addToCart($cart, 6);

        $lines = CartItemQuery::create()->filterByCartId($cart->getId())->find();
        self::assertCount(1, $lines);
        $stored = $lines->getFirst() ?? self::fail('The line is gone.');
        self::assertSame($line->getId(), $stored->getId());
        self::assertSame(10.0, (float) $stored->getQuantity());
        self::assertSame('85.000000', $stored->getPrice());

        $smallCart = $this->factory->cart($this->member, ['currency' => Currency::getDefaultCurrency()]);

        $this->addToCart($smallCart, 3);
        $this->addToCart($smallCart, 3);

        $smallLines = CartItemQuery::create()->filterByCartId($smallCart->getId())->find();
        self::assertCount(1, $smallLines);
        $smallLine = $smallLines->getFirst() ?? self::fail('The line is gone.');
        self::assertSame(6.0, (float) $smallLine->getQuantity());
        self::assertSame('90.000000', $smallLine->getPrice());
    }

    private function addToCart(Cart $cart, int $quantity): CartItem
    {
        $event = new CartEvent($cart);
        $event
            ->setProductId($this->product->getId())
            ->setProductSaleElementsId($this->pse->getId())
            ->setQuantity($quantity)
            ->setNewness(true)
            ->setAppend(true);
        $this->dispatch($event, TheliaEvents::CART_ADDITEM);

        return $event->getCartItem() ?? self::fail('The line was not added.');
    }
}
