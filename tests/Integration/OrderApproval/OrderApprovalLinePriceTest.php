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

use Thelia\Domain\Cart\Service\CartLinePricer;
use Thelia\Domain\Catalog\Bundle\BundleCompositionService;
use Thelia\Domain\OrderApproval\DTO\OrderApprovalLineView;
use Thelia\Domain\OrderApproval\Service\OrderApprovalLineInspector;
use Thelia\Domain\Pricing\PriceList\ApplicablePriceLists;
use Thelia\Domain\Pricing\PriceList\PriceListResolver;
use Thelia\Model\Cart;
use Thelia\Model\CartQuery;
use Thelia\Model\Currency;
use Thelia\Model\Customer;
use Thelia\Model\OrderApprovalRequest;
use Thelia\Model\ProductPriceQuery;
use Thelia\Model\ProductSaleElements;
use Thelia\Tests\Integration\Domain\Catalog\Bundle\BuildsBundles;
use Thelia\Tests\Integration\Domain\Pricing\PriceList\PriceListFixtures;
use Thelia\Tests\Support\Order\PlacesBundleOrders;
use Thelia\Tests\Support\Trait\ResetsPriceMemos;

/**
 * What an approver reads next to the frozen price of a line: what the buyer of the request would
 * pay for it today, which is not the catalog price for a buyer who has prices of their own.
 */
final class OrderApprovalLinePriceTest extends OrderApprovalTestCase
{
    use BuildsBundles;
    use PlacesBundleOrders;
    use PriceListFixtures;
    use ResetsPriceMemos;

    public function testABuyerWithAPriceListReadsNoChangeWhileTheListStands(): void
    {
        [$buyer] = $this->buyerAndApprover();
        $cart = $this->cartAtTheCatalogPrice($buyer, '300');
        $list = $this->priceList();
        $this->priceListItem($list, $this->soldIn($cart), '250');
        $this->assignToCustomer($list, $buyer);

        $line = $this->lineOfTheRequest($this->submitRepriced($cart, $buyer));

        self::assertSame(['250.000000', '250.000000', '0.000000'], [$line->frozenUnitPrice, $line->currentUnitPrice, $line->priceGap]);
    }

    public function testADiscountOfTheBuyerIsNotReadAsAPriceChange(): void
    {
        [$buyer] = $this->buyerAndApprover();
        $buyer->setDiscount('10')->save($this->getPropelConnection());
        $cart = $this->cartAtTheCatalogPrice($buyer, '300');

        $line = $this->lineOfTheRequest($this->submitRepriced($cart, $buyer));

        self::assertSame(['270.000000', '270.000000', '0.000000'], [$line->frozenUnitPrice, $line->currentUnitPrice, $line->priceGap]);
    }

    public function testACatalogPriceThatMovedIsReadWithItsGap(): void
    {
        [$buyer] = $this->buyerAndApprover();
        $cart = $this->cartAtTheCatalogPrice($buyer, '300');
        $saleElements = $this->soldIn($cart);
        $request = $this->submit($cart, $buyer);
        $this->writeCatalogPrice($saleElements, '320');

        $line = $this->lineOfTheRequest($request);

        self::assertSame(['320.000000', '20.000000'], [$line->currentUnitPrice, $line->priceGap]);
    }

    public function testAPriceListThatMovedIsReadWithItsGap(): void
    {
        [$buyer] = $this->buyerAndApprover();
        $cart = $this->cartAtTheCatalogPrice($buyer, '300');
        $list = $this->priceList();
        $item = $this->priceListItem($list, $this->soldIn($cart), '250');
        $this->assignToCustomer($list, $buyer);
        $request = $this->submitRepriced($cart, $buyer);
        $item->setPrice('260')->save($this->getPropelConnection());

        $line = $this->lineOfTheRequest($request);

        self::assertSame(['260.000000', '10.000000'], [$line->currentUnitPrice, $line->priceGap]);
    }

    public function testABundlePricedByItsComponentsReadsNoChange(): void
    {
        [$buyer] = $this->buyerAndApprover('5.000000');
        $example = $this->exampleBundle($this->fixtures, $this->getService(BundleCompositionService::class));
        $cart = $this->readyCart($buyer, '10');
        $cart->getCartItems()->getFirst()->delete();
        // Bike 500, two helmets 30, lock 20, 10 % off the whole.
        $this->addBundleLine($cart, $example['bundle'], [(int) $example['bike']->getId() => '1', (int) $example['helmet']->getId() => '2', (int) $example['lock']->getId() => '1'], 1.0, '580.000000', '522.000000');
        $cart->clearCartItems();

        $line = $this->lineOfTheRequest($this->submit($cart, $buyer));

        self::assertSame(['522.000000', '0.000000'], [$line->currentUnitPrice, $line->priceGap]);
    }

    private function reread(Cart $cart): Cart
    {
        $cart->clearCartItems();

        return CartQuery::create()->findPk($cart->getId()) ?? self::fail('The cart is gone.');
    }

    private function cartAtTheCatalogPrice(Customer $buyer, string $price): Cart
    {
        $cart = $this->readyCart($buyer, $price);
        $this->writeCatalogPrice($this->soldIn($cart), $price);

        return $cart;
    }

    /**
     * Prices the cart the way the shop does before it is paid, then sends it to the approver.
     */
    private function submitRepriced(Cart $cart, Customer $buyer): OrderApprovalRequest
    {
        $this->resetPriceMemos();
        $cart = $this->reread($cart);
        $this->getService(CartLinePricer::class)->reprice($cart, Currency::getDefaultCurrency(), $buyer);

        return $this->submit($this->reread($cart), $buyer);
    }

    private function writeCatalogPrice(ProductSaleElements $saleElements, string $price): void
    {
        ProductPriceQuery::create()
            ->filterByProductSaleElementsId($saleElements->getId())
            ->filterByCurrencyId(Currency::getDefaultCurrency()->getId())
            ->update(['Price' => $price, 'PromoPrice' => $price], $this->getPropelConnection());
    }

    private function lineOfTheRequest(OrderApprovalRequest $request): OrderApprovalLineView
    {
        // Read by the approver in a request of their own.
        $this->resetPriceMemos();
        $this->getService(PriceListResolver::class)->reset();
        $this->getService(ApplicablePriceLists::class)->reset();

        return $this->getService(OrderApprovalLineInspector::class)->linesOf($request)[0];
    }

    private function soldIn(Cart $cart): ProductSaleElements
    {
        return $cart->getCartItems()->getFirst()->getProductSaleElements();
    }
}
