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

namespace Thelia\Tests\Integration\Domain\Purchasing;

use Symfony\Component\EventDispatcher\EventDispatcher;
use Thelia\Action\ProductSaleElement;
use Thelia\Core\Event\ProductSaleElement\ProductSaleElementUpdateEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Pricing\CurrencyConverter;
use Thelia\Domain\Purchasing\Cost\ReferenceCostProvider;
use Thelia\Domain\Purchasing\Enum\PriceMode;
use Thelia\Domain\Purchasing\Margin\BulkPriceFromCost;
use Thelia\Domain\Purchasing\Margin\PriceTarget;
use Thelia\Model\Currency;
use Thelia\Model\Product;
use Thelia\Model\ProductPriceQuery;
use Thelia\Model\ProductSaleElements;
use Thelia\Test\IntegrationTestCase;

final class BulkPriceFromCostTest extends IntegrationTestCase
{
    use PurchasingFixtures;

    /** @var list<int> */
    private array $seen = [];

    private BulkPriceFromCost $bulk;

    protected function setUp(): void
    {
        parent::setUp();

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(TheliaEvents::PRODUCT_UPDATE_PRODUCT_SALE_ELEMENT, function (ProductSaleElementUpdateEvent $event): void {
            $this->seen[] = $event->getProductSaleElementId();
        }, 1000);
        // The real handler of the price update, so the prices are really written.
        $dispatcher->addListener(TheliaEvents::PRODUCT_UPDATE_PRODUCT_SALE_ELEMENT, [$this->getService(ProductSaleElement::class), 'update'], 128);

        $this->bulk = new BulkPriceFromCost(new ReferenceCostProvider(new CurrencyConverter(), false), $dispatcher);
    }

    public function testThePreviewShowsOldAndNewPricesAndLeavesAsideTheArticlesWithoutCost(): void
    {
        [$first, $second, $unknown] = $this->products([10, 10, 10]);
        $this->costOf($first, '10');
        $this->costOf($second, '4');

        $preview = $this->bulk->preview($this->ids($first, $second, $unknown), new PriceTarget(PriceMode::Coefficient, '2'));

        self::assertCount(2, $preview->lines);
        self::assertSame('10.000000', $preview->lines[0]->oldPrice);
        self::assertSame('20.000000', $preview->lines[0]->newPrice);
        self::assertSame('8.000000', $preview->lines[1]->newPrice);
        self::assertCount(1, $preview->skipped);
        self::assertSame($this->pseOf($unknown)->getId(), $preview->skipped[0]->saleElementsId);
        self::assertSame([], $this->seen, 'a preview writes nothing');
        self::assertSame('10.000000', $this->priceOf($first));
    }

    public function testFourOfFiveProductsAreRepricedAndOneWithoutCostIsLeftAside(): void
    {
        $products = $this->products([10, 10, 10, 10, 10]);
        foreach (\array_slice($products, 0, 4) as $product) {
            $this->costOf($product, '10');
        }

        $preview = $this->bulk->preview($this->ids(...$products), new PriceTarget(PriceMode::Coefficient, '2'));

        self::assertCount(4, $preview->lines);
        self::assertCount(1, $preview->skipped);
    }

    public function testApplyWritesThroughTheEventOfThePriceUpdateAndKeepsThePromotionAndTheOtherFields(): void
    {
        [$product] = $this->products([10]);
        $this->costOf($product, '10');
        $pse = $this->pseOf($product);
        $pse->setPromo(1)->setWeight(1.5)->save($this->getPropelConnection());
        ProductPriceQuery::create()->filterByProductSaleElementsId($pse->getId())->update(['PromoPrice' => '9']);

        $count = $this->bulk->apply($this->bulk->preview($this->ids($product), new PriceTarget(PriceMode::MarkupRate, '60')));

        self::assertSame(1, $count);
        self::assertSame([$pse->getId()], $this->seen, 'the modules see the change through the event');
        self::assertSame('25.000000', $this->priceOf($product));
        self::assertSame('9.000000', ProductPriceQuery::create()->filterByProductSaleElementsId($pse->getId())->findOne()->getPromoPrice());
        $reloaded = $this->pseOf($product, true);
        self::assertSame(1, (int) $reloaded->getPromo());
        self::assertEqualsWithDelta(1.5, (float) $reloaded->getWeight(), 0.0001);
    }

    public function testThePreviewFlagsAPriceOrAPromotionUnderTheCost(): void
    {
        [$product] = $this->products([10]);
        $this->costOf($product, '10');
        $pse = $this->pseOf($product);
        $pse->setPromo(1)->save($this->getPropelConnection());
        ProductPriceQuery::create()->filterByProductSaleElementsId($pse->getId())->update(['PromoPrice' => '9']);

        $line = $this->bulk->preview($this->ids($product), new PriceTarget(PriceMode::Coefficient, '0.5'))->lines[0];

        self::assertTrue($line->newPriceBelowCost);
        self::assertTrue($line->salePriceBelowCost);
        self::assertSame('9.000000', $line->salePrice);
    }

    public function testOnlyTheDefaultCurrencyIsPriced(): void
    {
        [$product] = $this->products([10]);
        $this->costOf($product, '10');
        $pse = $this->pseOf($product);
        $other = $this->createFixtureFactory()->currency(['code' => 'QQQ', 'symbol' => 'Q', 'rate' => 2.0, 'byDefault' => 0]);
        $foreign = new \Thelia\Model\ProductPrice();
        $foreign->setProductSaleElementsId($pse->getId())->setCurrencyId($other->getId())->setPrice('77')->setPromoPrice('0')->setFromDefaultCurrency(0)->save($this->getPropelConnection());

        $this->bulk->apply($this->bulk->preview($this->ids($product), new PriceTarget(PriceMode::Coefficient, '3')));

        self::assertSame('30.000000', $this->priceOf($product));
        self::assertSame('77.000000', ProductPriceQuery::create()->filterByProductSaleElementsId($pse->getId())->filterByCurrencyId($other->getId())->findOne()->getPrice());
    }

    public function testAnUnchangedPriceIsNotWritten(): void
    {
        [$product] = $this->products([30]);
        $this->costOf($product, '10');

        self::assertSame(0, $this->bulk->apply($this->bulk->preview($this->ids($product), new PriceTarget(PriceMode::Coefficient, '3'))));
        self::assertSame([], $this->seen);
    }

    /**
     * @param list<int> $prices
     *
     * @return list<Product>
     */
    private function products(array $prices): array
    {
        $factory = $this->createFixtureFactory();
        $category = $factory->category();
        $taxRule = $factory->taxRule();

        return array_map(
            static fn (int $price): Product => $factory->product($category, $taxRule, Currency::getDefaultCurrency(), ['basePrice' => (float) $price]),
            $prices,
        );
    }

    private function pseOf(Product $product, bool $fresh = false): ProductSaleElements
    {
        $pse = $product->getDefaultSaleElements();

        return $fresh ? $pse->reload() ?? $pse : $pse;
    }

    private function costOf(Product $product, string $cost): void
    {
        $this->link($this->supplier(), $this->pseOf($product), ['price' => $cost, 'isMain' => 1]);
    }

    /**
     * @return list<int>
     */
    private function ids(Product ...$products): array
    {
        return array_map(static fn (Product $product): int => (int) $product->getId(), $products);
    }

    private function priceOf(Product $product): string
    {
        return (string) ProductPriceQuery::create()
            ->filterByProductSaleElementsId($this->pseOf($product)->getId())
            ->filterByCurrencyId(Currency::getDefaultCurrency()->getId())
            ->findOne()
            ->getPrice();
    }
}
