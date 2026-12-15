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

use Thelia\Domain\Catalog\Stock\OutOfStockPolicy;
use Thelia\Domain\Purchasing\Replenishment\OverstockCalculator;
use Thelia\Domain\Purchasing\Replenishment\OverstockRow;
use Thelia\Domain\Purchasing\Replenishment\ReplenishmentSettings;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderReceiver;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderService;
use Thelia\Model\ConfigQuery;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderStatus;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\SupplierOrderLineQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;

final class OverstockCalculatorTest extends IntegrationTestCase
{
    use PurchasingFixtures;

    private FixtureFactory $factory;

    private OverstockCalculator $calculator;

    private \DateTimeImmutable $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->factory = $this->createFixtureFactory();
        $this->calculator = $this->getService(OverstockCalculator::class);
        $this->today = new \DateTimeImmutable('today');
        ConfigQuery::write('replenishment_forecast_days', '90');
        ConfigQuery::write('sales_forecast_mode', 'simple');
    }

    protected function tearDown(): void
    {
        ConfigQuery::resetCache();

        parent::tearDown();
    }

    public function testAnItemSoldOncePerDayWithFourHundredInStockCoversFourHundredDays(): void
    {
        $item = $this->selling(400.0);

        $row = $this->rowOf($item, 180);

        self::assertNotNull($row, 'it is listed');
        self::assertEqualsWithDelta(400.0, $row->coverageDays, 0.0001);
        self::assertEqualsWithDelta(220.0, $row->surplus, 0.0001);
        self::assertEqualsWithDelta(1.0, $row->perDay, 0.0001);
    }

    public function testTheSameItemWithOneHundredFiftyInStockIsNotListedUntilAnOrderInProgressIsExpected(): void
    {
        $item = $this->selling(150.0);

        self::assertNull($this->rowOf($item, 180), '150 days of sales are under the 180 allowed');

        $order = $this->sentOrder($item, 100.0);
        $row = $this->rowOf($item, 180);

        self::assertNotNull($row, '150 in stock and 100 expected cover 250 days');
        self::assertEqualsWithDelta(70.0, $row->surplus, 0.0001);
        self::assertEqualsWithDelta(100.0, $row->expected, 0.0001);
        self::assertCount(1, $row->openOrders);
        self::assertSame($order->getId(), $row->openOrders[0]->supplierOrderId);
        self::assertSame($order->getRef(), $row->openOrders[0]->reference);
        self::assertEqualsWithDelta(100.0, $row->openOrders[0]->quantity, 0.0001);
    }

    public function testADraftIsNotOrderedYetAndCountsForNothing(): void
    {
        $item = $this->selling(150.0);
        $service = $this->getService(SupplierOrderService::class);
        $draft = $service->createDraft($this->supplier()->getId());
        $service->addLine($draft->getId(), $item->getId(), 100.0, 'en_US');

        self::assertNull($this->rowOf($item, 180));
    }

    public function testADraftNextToASentOrderAddsNothingToTheQuantityOrdered(): void
    {
        $item = $this->selling(150.0);
        $this->sentOrder($item, 100.0);
        $service = $this->getService(SupplierOrderService::class);
        $draft = $service->createDraft($this->supplier()->getId());
        $service->addLine($draft->getId(), $item->getId(), 50.0, 'en_US');

        $row = $this->rowOf($item, 180);

        self::assertNotNull($row);
        self::assertEqualsWithDelta(100.0, $row->expected, 0.0001, 'the 50 of the draft are not ordered');
        self::assertEqualsWithDelta(70.0, $row->surplus, 0.0001);
    }

    public function testASentOrderPartiallyReceivedIsOrderedForWhatRemains(): void
    {
        $item = $this->selling(0.0);
        $order = $this->sentOrder($item, 10.0);
        $line = SupplierOrderLineQuery::create()->filterBySupplierOrderId($order->getId())->findOne();
        $this->getService(SupplierOrderReceiver::class)->receive($order->getId(), [$line?->getId() => 6.0], null);

        $row = $this->rowOf($item, 1);

        self::assertNotNull($row);
        self::assertEqualsWithDelta(4.0, $row->expected, 0.0001, '10 ordered, 6 received: 4 remain');
        self::assertCount(1, $row->openOrders);
        self::assertEqualsWithDelta(4.0, $row->openOrders[0]->quantity, 0.0001);
    }

    public function testAnItemWithoutForecastSalesIsNeverListedWhateverItsStock(): void
    {
        $dormant = $this->stocked(100000.0);
        $soldOnlyLongAgo = $this->stocked(100000.0);
        $this->sold($soldOnlyLongAgo, 50.0, 200);
        $unpaid = $this->stocked(100000.0);
        $this->sold($unpaid, 90.0, 10, OrderStatus::CODE_NOT_PAID);

        self::assertNull($this->rowOf($dormant, 1));
        self::assertNull($this->rowOf($soldOnlyLongAgo, 1), 'sold out of the window of the forecast');
        self::assertNull($this->rowOf($unpaid, 1), 'an unpaid order is no sale');
    }

    public function testAnItemWithoutAnyCostHasAnUnknownValueNeverZero(): void
    {
        $item = $this->selling(400.0);

        $row = $this->rowOf($item, 180);

        self::assertNotNull($row);
        self::assertNull($row->cost);
        self::assertNull($row->surplusValue, 'unknown, not 0.000000');
    }

    public function testTheValueIsTheSurplusAtTheReferenceCost(): void
    {
        $item = $this->selling(400.0);
        $this->link($this->supplier(), $item, ['isMain' => 1, 'price' => '2.500000']);

        $row = $this->rowOf($item, 180);

        self::assertSame('2.500000', $row?->cost);
        self::assertSame('550.000000', $row?->surplusValue, '220 units at 2.5');
    }

    public function testTheDurationOfTheReportDecidesWhatIsListed(): void
    {
        $item = $this->selling(400.0);

        self::assertNull($this->rowOf($item, 500));
        self::assertEqualsWithDelta(300.0, $this->rowOf($item, 100)?->surplus, 0.0001);
        self::assertSame(180, (new ReplenishmentSettings())->overstockCoverageDays(), 'the shop default');

        ConfigQuery::write('overstock_coverage_days', '30');

        self::assertSame(30, (new ReplenishmentSettings())->overstockCoverageDays());

        ConfigQuery::write('overstock_coverage_days', 'many');

        self::assertSame(180, (new ReplenishmentSettings())->overstockCoverageDays(), 'an invalid value reads as the default');
    }

    public function testTheLargestValueOfSurplusComesFirstAndTheUnknownOnesLast(): void
    {
        $cheap = $this->selling(400.0);
        $dear = $this->selling(400.0);
        $unknown = $this->selling(1000.0);
        $this->link($this->supplier(), $cheap, ['isMain' => 1, 'price' => '1.000000']);
        $this->link($this->supplier(), $dear, ['isMain' => 1, 'price' => '9.000000']);
        $ids = [$cheap->getId(), $dear->getId(), $unknown->getId()];

        $listed = array_values(array_filter(
            $this->calculator->compute(180, null, 'en_US', $this->today),
            static fn (OverstockRow $row): bool => \in_array($row->productSaleElementsId, $ids, true),
        ));

        self::assertSame([$dear->getId(), $cheap->getId(), $unknown->getId()], array_map(static fn (OverstockRow $row): int => $row->productSaleElementsId, $listed));
    }

    public function testTheSeasonalForecastOverMoreThanAYearKeepsItsDailyRate(): void
    {
        ConfigQuery::write('sales_forecast_mode', 'seasonal');
        $item = $this->stocked(2000.0);
        $item->getProduct()?->setCreatedAt($this->today->modify('-500 days'))->save($this->getPropelConnection());
        $this->sold($item, 365.0, 265);
        $this->sold($item, 90.0, 10);
        $this->sold($item, 90.0, 375);

        $row = $this->rowOf($item, 730);

        // 455 sold over the 365 days since a year ago, as many as the days read: 455 / 365 a day.
        self::assertNotNull($row);
        self::assertEqualsWithDelta(455.0 / 365.0, $row->perDay, 0.0001, 'not diluted over 730 days that are half to come');
        self::assertEqualsWithDelta(2000.0 - 455.0 / 365.0 * 730, $row->surplus, 0.01);
    }

    public function testTheSurplusIsInWholeUnitsAndTheValueFollowsIt(): void
    {
        // 91 sold over 90 days, 100 days allowed: 101.11 sold expected, 300 in stock leaves 198.89.
        $item = $this->stocked(300.0);
        $this->sold($item, 91.0, 10);
        $this->link($this->supplier(), $item, ['isMain' => 1, 'price' => '2.000000']);

        $row = $this->rowOf($item, 100);

        self::assertSame(198.0, $row?->surplus, 'rounded down to the piece');
        self::assertSame('396.000000', $row?->surplusValue, '198 at 2, not 198.89');

        $almost = $this->stocked(102.0);
        $this->sold($almost, 91.0, 10);

        self::assertNull($this->rowOf($almost, 100), 'a surplus under one piece is no surplus');
    }

    public function testAnItemCountedByWeightKeepsTheDecimalsOfItsStock(): void
    {
        $item = $this->stocked(300.0);
        $item->setQuantityDecimals(3)->save($this->getPropelConnection());
        $this->sold($item, 91.0, 10);

        self::assertEqualsWithDelta(198.888, $this->rowOf($item, 100)?->surplus, 0.0001, 'rounded down to the gram');
    }

    public function testBundlesVirtualProductsAndItemsOrderedAtEachSaleAreLeftOut(): void
    {
        $virtual = $this->selling(400.0);
        $virtual->getProduct()?->setVirtual(1)->save($this->getPropelConnection());
        $bundle = $this->selling(400.0);
        $bundle->getProduct()?->setIsBundle(1)->save($this->getPropelConnection());
        $atEachSale = $this->selling(400.0);
        $atEachSale->setOutOfStockPolicy(OutOfStockPolicy::OrderFromSupplier->value)->save($this->getPropelConnection());

        self::assertNull($this->rowOf($virtual, 180));
        self::assertNull($this->rowOf($bundle, 180));
        self::assertNull($this->rowOf($atEachSale, 180));
    }

    public function testAnItemWithNoStockLeftButAnOrderInProgressIsListedWhenTheOrderCoversTooMuch(): void
    {
        $item = $this->selling(0.0);
        $this->sentOrder($item, 400.0);

        self::assertEqualsWithDelta(220.0, $this->rowOf($item, 180)?->surplus, 0.0001);
    }

    public function testASaleUnitReachesTheItemsSoldOnIt(): void
    {
        $item = $this->selling(400.0);
        $other = $this->selling(400.0);
        $saleUnit = $this->factory->saleUnit();
        $order = $this->factory->order(null, ['statusCode' => OrderStatus::CODE_PAID]);
        $order->setSaleUnitId($saleUnit->getId())->setCreatedAt($this->today->modify('-10 days'))->save($this->getPropelConnection());
        $this->factory->orderProduct($order, ['productSaleElementsId' => $item->getId(), 'quantity' => 1.0, 'lineType' => OrderProduct::LINE_TYPE_PRODUCT]);

        $ids = array_map(static fn (OverstockRow $row): int => $row->productSaleElementsId, $this->calculator->compute(180, [(int) $saleUnit->getId()], 'en_US', $this->today));

        self::assertSame([$item->getId()], $ids, 'the item sold on the unit, with the forecast of the whole shop');
        self::assertContains($other->getId(), array_map(static fn (OverstockRow $row): int => $row->productSaleElementsId, $this->calculator->compute(180, null, 'en_US', $this->today)));
        self::assertSame([], $this->calculator->compute(180, [], 'en_US', $this->today));
    }

    public function testTheTitleIsTheOneOfTheLanguage(): void
    {
        $item = $this->selling(400.0);
        $item->getProduct()?->setLocale('en_US')->setTitle('Linen shirt')->save($this->getPropelConnection());
        $item->getProduct()?->setLocale('fr_FR')->setTitle('Chemise en lin')->save($this->getPropelConnection());

        self::assertSame('Linen shirt', $this->rowOf($item, 180)?->title);
        self::assertSame('Chemise en lin', $this->rowOf($item, 180, 'fr_FR')?->title);
        self::assertSame('Linen shirt', $this->rowOf($item, 180, 'de_DE')?->title, 'a language without title falls back on the default one');
    }

    private function rowOf(ProductSaleElements $item, int $days, string $locale = 'en_US'): ?OverstockRow
    {
        foreach ($this->calculator->compute($days, null, $locale, $this->today) as $row) {
            if ($row->productSaleElementsId === $item->getId()) {
                return $row;
            }
        }

        return null;
    }

    private function sentOrder(ProductSaleElements $item, float $quantity): \Thelia\Model\SupplierOrder
    {
        $service = $this->getService(SupplierOrderService::class);
        $order = $service->createDraft($this->supplier()->getId());
        $service->addLine($order->getId(), $item->getId(), $quantity, 'en_US');

        return $service->markSent($order->getId(), $this->today);
    }

    /**
     * An item that sells once a day over the 90 days of the forecast.
     */
    private function selling(float $stock): ProductSaleElements
    {
        $item = $this->stocked($stock);
        $this->sold($item, 90.0, 10);

        return $item;
    }

    private function stocked(float $stock): ProductSaleElements
    {
        [$item] = $this->saleElements($this->factory);
        $item->setQuantity($stock)->setOutOfStockPolicy(OutOfStockPolicy::Refuse->value)->save($this->getPropelConnection());

        return $item;
    }

    private function sold(ProductSaleElements $item, float $quantity, int $daysAgo, string $status = OrderStatus::CODE_PAID): void
    {
        $order = $this->factory->order(null, ['statusCode' => $status]);
        $order->setCreatedAt($this->today->modify(\sprintf('-%d days', $daysAgo)))->save($this->getPropelConnection());
        $this->factory->orderProduct($order, ['productSaleElementsId' => $item->getId(), 'quantity' => $quantity, 'lineType' => OrderProduct::LINE_TYPE_PRODUCT]);
    }
}
