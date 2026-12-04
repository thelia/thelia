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
use Thelia\Model\CustomerGroup;
use Thelia\Model\Product;
use Thelia\Model\ProductPrice;
use Thelia\Model\ProductSaleElements;
use Thelia\Test\ActionIntegrationTestCase;

/**
 * A tier belongs to the currency of its list: a cart in another currency does not reach it.
 *
 * Catalog price 100 in the default currency and 120 in USD; the list of the group, in the
 * default currency, prices 5 units at 90 and 10 units at 85.
 */
final class PriceListCartCurrencyTest extends ActionIntegrationTestCase
{
    use PriceListFixtures;

    private Currency $currency;

    private Currency $dollar;

    private CustomerGroup $group;

    private Customer $member;

    private Product $product;

    private ProductSaleElements $pse;

    protected function setUp(): void
    {
        parent::setUp();

        $this->currency = Currency::getDefaultCurrency();
        $this->dollar = $this->factory->currency(['code' => 'USD', 'symbol' => '$', 'rate' => 1.2]);
        $this->group = $this->factory->customerGroup('pro');
        $this->member = $this->memberOf($this->group);
        $this->product = $this->pricedProduct();
        $this->pse = $this->product->getDefaultSaleElements();
        (new ProductPrice())
            ->setProductSaleElementsId($this->pse->getId())
            ->setCurrencyId($this->dollar->getId())
            ->setPrice('120')
            ->setPromoPrice('120')
            ->save($this->getPropelConnection());
        $list = $this->priceList('EUR-ONLY', $this->currency);
        $this->assignToGroup($list, $this->group);
        $this->priceListItem($list, $this->pse, '90', 5);
        $this->priceListItem($list, $this->pse, '85', 10);
        $this->forgetRequestMemos();
    }

    protected function tearDown(): void
    {
        $this->forgetRequestMemos();

        parent::tearDown();
    }

    public function testACartInAnotherCurrencyThanTheListIsPricedAtTheCatalogOfThatCurrency(): void
    {
        $cart = $this->factory->cart($this->member, ['currency' => $this->dollar]);

        $line = $this->addToCart($cart, 10);

        self::assertSame('120.000000', $line->getPrice());
        self::assertSame('120.000000', $line->getPromoPrice());
        self::assertNull($this->reloadedLine($line)->getPriceListId(), 'no tier of the list of another currency');
    }

    public function testAListInTheCurrencyOfTheCartAddsItsTier(): void
    {
        $dollarList = $this->priceList('USD', $this->dollar);
        $this->assignToGroup($dollarList, $this->group);
        $this->priceListItem($dollarList, $this->pse, '105', 10);
        $this->forgetRequestMemos();
        $cart = $this->factory->cart($this->member, ['currency' => $this->dollar]);

        $line = $this->addToCart($cart, 10);

        self::assertSame('105.000000', $line->getPrice(), 'the tier of the list in USD');
        self::assertSame((int) $dollarList->getId(), (int) $this->reloadedLine($line)->getPriceListId());

        $euroCart = $this->factory->cart($this->member, ['currency' => $this->currency]);
        self::assertSame('85.000000', $this->addToCart($euroCart, 10)->getPrice(), 'the list in the default currency keeps its own tier');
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

    private function reloadedLine(CartItem $line): CartItem
    {
        return CartItemQuery::create()->findPk($line->getId()) ?? self::fail('The line is gone.');
    }
}
