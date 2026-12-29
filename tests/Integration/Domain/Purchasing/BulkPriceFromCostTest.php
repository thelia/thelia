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
use Thelia\Domain\Catalog\Bundle\BundleCompositionResolver;
use Thelia\Domain\Catalog\Bundle\BundleCompositionService;
use Thelia\Domain\Catalog\Bundle\BundlePriceMode;
use Thelia\Domain\Pricing\CurrencyConverter;
use Thelia\Domain\Purchasing\Cost\ReferenceCostProvider;
use Thelia\Domain\Purchasing\Enum\PriceMode;
use Thelia\Domain\Purchasing\Exception\StalePricePreviewException;
use Thelia\Domain\Purchasing\Margin\BulkPriceFromCost;
use Thelia\Domain\Purchasing\Margin\BulkPriceSkippedLine;
use Thelia\Domain\Purchasing\Margin\PriceTarget;
use Thelia\Model\Currency;
use Thelia\Model\Product;
use Thelia\Model\ProductPriceQuery;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsSupplierQuery;
use Thelia\Test\IntegrationTestCase;
use Thelia\Tests\Integration\Domain\Catalog\Bundle\BuildsBundles;

final class BulkPriceFromCostTest extends IntegrationTestCase
{
    use BuildsBundles;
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

        $this->bulk = new BulkPriceFromCost(new ReferenceCostProvider(new CurrencyConverter()), $dispatcher);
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
        self::assertSame(BulkPriceSkippedLine::REASON_NO_COST, $preview->skipped[0]->reason);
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

    public function testAZeroCostIsLeftAsideAsACostOfZeroInsteadOfGivingAPriceOfZero(): void
    {
        [$free, $costed] = $this->products([10, 10]);
        $this->costOf($free, '0');
        $this->costOf($costed, '4');

        $preview = $this->bulk->preview($this->ids($free, $costed), new PriceTarget(PriceMode::Coefficient, '2'));

        self::assertCount(1, $preview->lines);
        self::assertSame($this->pseOf($costed)->getId(), $preview->lines[0]->saleElementsId);
        self::assertCount(1, $preview->skipped);
        self::assertSame($this->pseOf($free)->getId(), $preview->skipped[0]->saleElementsId);
        self::assertSame(BulkPriceSkippedLine::REASON_ZERO_COST, $preview->skipped[0]->reason);

        $this->bulk->apply($preview);
        self::assertSame('10.000000', $this->priceOf($free), 'the price of an article that costs nothing is left as it is');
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

    public function testABundleIsPricedFromTheCostOfItsDefaultComposition(): void
    {
        $factory = $this->createFixtureFactory();
        $example = $this->exampleBundle($factory, $this->getService(BundleCompositionService::class), BundlePriceMode::Fixed);
        $this->costOf($example['bikeProduct'], '100');
        $this->costOf($example['helmetProduct'], '10');
        $this->costOf($example['lockProduct'], '7');
        // A cost on the combination of the bundle itself is not its cost.
        $this->costOf($example['bundle'], '5');
        $bulk = new BulkPriceFromCost(new ReferenceCostProvider(new CurrencyConverter()), new EventDispatcher(), $this->getService(BundleCompositionResolver::class));

        $preview = $bulk->preview($this->ids($example['bundle']), new PriceTarget(PriceMode::Coefficient, '2'));

        self::assertCount(1, $preview->lines);
        self::assertSame('120.000000', $preview->lines[0]->cost, 'One bike at 100 and two helmets at 10; the optional lock is out of the default composition.');
        self::assertSame('240.000000', $preview->lines[0]->newPrice);
    }

    public function testABundleIsLeftAloneWithoutAResolverOfCompositions(): void
    {
        $example = $this->exampleBundle($this->createFixtureFactory(), $this->getService(BundleCompositionService::class));
        $this->costOf($example['bundle'], '5');

        $preview = $this->bulk->preview($this->ids($example['bundle']), new PriceTarget(PriceMode::Coefficient, '2'));

        self::assertSame([], $preview->lines);
        self::assertCount(1, $preview->skipped);
    }

    public function testABundleWithAComputedPriceIsLeftAlone(): void
    {
        $factory = $this->createFixtureFactory();
        $example = $this->exampleBundle($factory, $this->getService(BundleCompositionService::class), BundlePriceMode::Computed);
        $this->costOf($example['bikeProduct'], '100');
        $this->costOf($example['helmetProduct'], '10');
        $bulk = new BulkPriceFromCost(new ReferenceCostProvider(new CurrencyConverter()), new EventDispatcher(), $this->getService(BundleCompositionResolver::class));

        $preview = $bulk->preview($this->ids($example['bundle']), new PriceTarget(PriceMode::Coefficient, '2'));

        self::assertSame([], $preview->lines, 'A computed bundle sells at the sum of its components: a price written on it sells nothing.');
        self::assertCount(1, $preview->skipped);
        self::assertSame(BulkPriceSkippedLine::REASON_COMPUTED_PRICE, $preview->skipped[0]->reason);
    }

    public function testAPreviewWhoseCostsChangedIsRefused(): void
    {
        [$product] = $this->products([10]);
        $this->costOf($product, '10');
        $target = new PriceTarget(PriceMode::Coefficient, '2');
        $seen = $this->bulk->preview($this->ids($product), $target)->fingerprint();

        $this->bulk->preview($this->ids($product), $target)->assertSameAs($seen);
        ProductSaleElementsSupplierQuery::create()->filterByProductSaleElementsId($this->pseOf($product)->getId())->update(['Price' => '12.000000']);

        $this->expectException(StalePricePreviewException::class);
        $this->bulk->preview($this->ids($product), $target)->assertSameAs($seen);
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
