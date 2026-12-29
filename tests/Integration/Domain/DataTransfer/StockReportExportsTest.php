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

namespace Thelia\Tests\Integration\Domain\DataTransfer;

use PHPUnit\Framework\Attributes\DataProvider;
use Thelia\Core\Serializer\SerializerManager;
use Thelia\Domain\DataTransfer\Export\AbstractExport;
use Thelia\Domain\DataTransfer\Export\Type\DormantStockExport;
use Thelia\Domain\DataTransfer\Export\Type\StockRotationExport;
use Thelia\Domain\DataTransfer\Export\Type\StockValuationExport;
use Thelia\Domain\DataTransfer\ExportHandler;
use Thelia\Model\Currency;
use Thelia\Model\Export;
use Thelia\Model\ExportQuery;
use Thelia\Model\LangQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderStatus;
use Thelia\Model\Product;
use Thelia\Model\ProductPriceQuery;
use Thelia\Model\ProductQuery;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Model\ProductSaleElementsSupplier;
use Thelia\Model\Supplier;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;

/**
 * The stock exports write the rows of the "Reports > Stock" screen. The products are tagged with a
 * reference prefix so that the rows of the test are told apart from the rest of the test database,
 * and the orders are placed in 2001, a year the database holds no order of.
 */
final class StockReportExportsTest extends IntegrationTestCase
{
    private const PREFIX = 'STOCKRPT-';

    private FixtureFactory $factory;

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->factory = $this->createFixtureFactory();
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, class-string<AbstractExport>, bool}>
     */
    public static function theExports(): iterable
    {
        yield 'valuation' => ['thelia.export.stock_valuation', StockValuationExport::class, false];
        yield 'rotation' => ['thelia.export.stock_rotation', StockRotationExport::class, true];
        yield 'dormant stock' => ['thelia.export.dormant_stock', DormantStockExport::class, false];
    }

    #[DataProvider('theExports')]
    public function testTheExportIsRegisteredInTheReports(string $ref, string $class, bool $withPeriod): void
    {
        $export = ExportQuery::create()->findOneByRef($ref);

        self::assertNotNull($export);
        self::assertSame($class, $export->getHandleClass());
        self::assertSame('thelia.export.reports', $export->getExportCategory()?->getRef());
        self::assertSame($withPeriod, $export->getHandleClassInstance()->useRangeDate());
        self::assertNotSame('', (string) $export->setLocale('fr_FR')->getTitle());
    }

    public function testTheValuationIsAtCostAndLeavesOutVirtualAndEmptyStock(): void
    {
        $this->product('A', price: 10.0, quantity: 3, purchase: '4.000000');
        $this->product('B', price: 20.0, quantity: 2);
        $supplied = $this->product('SUPPLIED', price: 20.0, quantity: 1);
        $this->mainSupplierPrice($supplied, '6.000000');
        $this->product('EMPTY', price: 20.0, quantity: 0);
        $this->product('VIRTUAL', price: 20.0, quantity: 5, virtual: true);

        [$headers, $rows] = $this->csv(StockValuationExport::class, null);

        self::assertSame(['Reference', 'Product', 'Quantity', 'Cost', 'Selling price excl. tax', 'Value at cost', 'Value at the selling price excl. tax'], $headers);
        self::assertSame([
            [self::PREFIX.'A', 'Product A', '3', '4', '10', '12', '30'],
            [self::PREFIX.'SUPPLIED', 'Product SUPPLIED', '1', '6', '20', '6', '20'],
            [self::PREFIX.'B', 'Product B', '2', '', '20', '', '40'],
        ], $this->mine($rows), 'A cost left empty stays empty, it is not a cost of zero; without purchase price, the main supplier gives the cost.');
    }

    public function testTheValuationFileAddsUpToTheTwoTotalsWithoutASummaryRow(): void
    {
        $this->product('A', price: 8.0, quantity: 10, purchase: '3.000000');
        $this->product('B', price: 20.0, quantity: 5);

        [, $rows] = $this->csv(StockValuationExport::class, null);
        $mine = $this->mine($rows);

        self::assertSame([
            [self::PREFIX.'A', 'Product A', '10', '3', '8', '30', '80'],
            [self::PREFIX.'B', 'Product B', '5', '', '20', '', '100'],
        ], $mine);
        self::assertSame(30.0, array_sum(array_map(floatval(...), array_column($mine, 5))), 'the total at cost');
        self::assertSame(180.0, array_sum(array_map(floatval(...), array_column($mine, 6))), 'the total at the selling price');

        foreach ($rows as $row) {
            self::assertNotNull(ProductSaleElementsQuery::create()->findOneByRef($row[0]), 'every row is a combination, there is no summary row');
        }
    }

    public function testTheValuationFileListsTheLinesWithoutCostAfterTheOnesSortedByValueAtCost(): void
    {
        $this->product('LOW', price: 10.0, quantity: 1, purchase: '5.000000');
        $this->product('NOCOST', price: 20.0, quantity: 5);
        $this->product('HIGH', price: 10.0, quantity: 10, purchase: '3.000000');

        [, $rows] = $this->csv(StockValuationExport::class, null);

        self::assertSame([self::PREFIX.'HIGH', self::PREFIX.'LOW', self::PREFIX.'NOCOST'], array_column($this->mine($rows), 0));
    }

    public function testACombinationWithoutCostNorSellingPriceHasNoValueRatherThanZero(): void
    {
        $priceless = $this->product('PRICELESS', price: 10.0, quantity: 4);
        ProductPriceQuery::create()->filterByProductSaleElementsId($priceless->getDefaultSaleElements()->getId())->delete($this->getPropelConnection());

        [, $rows] = $this->csv(StockValuationExport::class, null);

        self::assertSame([[self::PREFIX.'PRICELESS', 'Product PRICELESS', '4', '', '', '', '']], $this->mine($rows));
    }

    public function testWithoutTheRightOnThePurchasePricesTheCostAndTheValueAtCostAreLeftOut(): void
    {
        $this->product('A', price: 10.0, quantity: 3, purchase: '4.000000');
        $this->product('DORMANT', price: 10.0, quantity: 5, purchase: '2.500000');

        [$headers, $rows] = $this->csv(StockValuationExport::class, null, withPurchasePrices: false);
        self::assertSame(['Reference', 'Product', 'Quantity', 'Selling price excl. tax', 'Value at the selling price excl. tax'], $headers);
        self::assertContains([self::PREFIX.'A', 'Product A', '3', '10', '30'], $this->mine($rows));

        [$headers] = $this->csv(DormantStockExport::class, $this->firstQuarter(), withPurchasePrices: false);
        self::assertSame(['Reference', 'Product', 'Quantity', 'Selling price excl. tax', 'Value at the selling price excl. tax'], $headers);
    }

    public function testWithoutTheRightTheValuationIsSortedByTheValueAtTheSellingPrice(): void
    {
        // At cost A is worth more (3 x 9 = 27 against 2 x 1 = 2); at the selling price B is (2 x 50 = 100 against 3 x 10 = 30).
        $this->product('A', price: 10.0, quantity: 3, purchase: '9.000000');
        $this->product('B', price: 50.0, quantity: 2, purchase: '1.000000');

        [, $rows] = $this->csv(StockValuationExport::class, null);
        self::assertSame([self::PREFIX.'A', self::PREFIX.'B'], array_column($this->mine($rows), 0));

        [, $rows] = $this->csv(StockValuationExport::class, null, withPurchasePrices: false);
        self::assertSame([self::PREFIX.'B', self::PREFIX.'A'], array_column($this->mine($rows), 0), 'the order does not tell the costs');
    }

    public function testTheRotationCountsThePaidSalesOfThePeriodAndListsTheReferencesWithoutSaleAtZero(): void
    {
        $this->product('SLOW', price: 10.0, quantity: 8);
        $this->product('IDLE', price: 10.0, quantity: 5);
        $this->product('GONE', price: 10.0, quantity: 0);
        $this->product('UNPAID', price: 10.0, quantity: 5);
        $this->sell(self::PREFIX.'SLOW', 4, '2001-02-10 10:00:00');
        $this->sell(self::PREFIX.'UNPAID', 4, '2001-02-10 10:00:00', OrderStatus::CODE_NOT_PAID);
        $this->sell(self::PREFIX.'IDLE', 4, '2001-07-10 10:00:00');

        [$headers, $rows] = $this->csv(StockRotationExport::class, $this->firstQuarter());

        self::assertSame(['Reference', 'Product', 'Quantity', 'Quantity sold', 'Rotation'], $headers);
        // The average stock is the stock now plus half of the sales: 8 + 2 = 10, and 4 / 10 = 0.4.
        self::assertSame([
            [self::PREFIX.'IDLE', 'Product IDLE', '5', '0', '0'],
            [self::PREFIX.'UNPAID', 'Product UNPAID', '5', '0', '0'],
            [self::PREFIX.'SLOW', 'Product SLOW', '8', '4', '0.4'],
        ], $this->mine($rows), 'The slowest first; a reference without a sale turns over zero times, one without stock or sale is not listed.');
    }

    public function testASaleInAStatusEquivalentToPaidIsASaleForTheRotationAndTheDormantStock(): void
    {
        $this->factory->orderStatus(['code' => 'stockrpt_custom', 'equivalentCode' => OrderStatus::CODE_PAID]);
        $this->product('PARTIAL', price: 10.0, quantity: 8);
        $this->product('CUSTOM', price: 10.0, quantity: 8);
        $this->product('UNSOLD', price: 10.0, quantity: 8);
        $this->sell(self::PREFIX.'PARTIAL', 4, '2001-02-10 10:00:00', 'partially_shipped');
        $this->sell(self::PREFIX.'CUSTOM', 2, '2001-02-10 10:00:00', 'stockrpt_custom');

        [, $rows] = $this->csv(StockRotationExport::class, $this->firstQuarter());

        self::assertSame([
            [self::PREFIX.'UNSOLD', 'Product UNSOLD', '8', '0', '0'],
            [self::PREFIX.'CUSTOM', 'Product CUSTOM', '8', '2', '0.22'],
            [self::PREFIX.'PARTIAL', 'Product PARTIAL', '8', '4', '0.4'],
        ], $this->mine($rows), 'partially_shipped is equivalent to paid out of the box, a merchant status too');

        $this->sell(self::PREFIX.'UNSOLD', 1, '-10 days', 'stockrpt_custom');
        [, $rows] = $this->csv(DormantStockExport::class, null);

        self::assertNotContains(self::PREFIX.'UNSOLD', array_column($this->mine($rows), 0), 'a sale in a status equivalent to paid is a sale');
    }

    public function testTwoCombinationsSharingARefDoNotShareTheirSales(): void
    {
        $this->product('TWINA', price: 10.0, quantity: 8);
        $twin = $this->product('TWINB', price: 10.0, quantity: 8);
        $twin->getDefaultSaleElements()->setRef(self::PREFIX.'TWINA')->save($this->getPropelConnection());
        $this->sell(self::PREFIX.'TWINA', 4, '2001-02-10 10:00:00', saleElement: $this->saleElementOf('TWINA'));

        [, $rows] = $this->csv(StockRotationExport::class, $this->firstQuarter());
        self::assertSame(['0', '4'], array_column($this->mine($rows), 3), 'one sale, counted once, by the combination it names');

        $this->sell(self::PREFIX.'TWINA', 1, '-10 days', saleElement: $this->saleElementOf('TWINA'));
        [, $rows] = $this->csv(DormantStockExport::class, null);
        self::assertSame(1, \count($this->mine($rows)), 'the twin that sold nothing is dormant, the one that sold is not');
    }

    public function testALineWithoutTheIdOfItsCombinationIsASaleOfTheCombinationOfItsReference(): void
    {
        $this->product('LEGACY', price: 10.0, quantity: 8);
        $this->product('NULLID', price: 10.0, quantity: 8);
        $this->product('IDLE', price: 10.0, quantity: 8);
        $this->sell(self::PREFIX.'LEGACY', 4, '2001-02-10 10:00:00', saleElement: 0);
        $line = $this->sell(self::PREFIX.'NULLID', 2, '2001-02-10 10:00:00')->getOrderProducts()->getFirst();
        // No update(): Propel would empty the instance pool; a wrapping line is saved without id, as here.
        $line->setProductSaleElementsId(null)->save($this->getPropelConnection());

        [, $rows] = $this->csv(StockRotationExport::class, $this->firstQuarter());
        self::assertSame([[self::PREFIX.'IDLE', '0'], [self::PREFIX.'NULLID', '2'], [self::PREFIX.'LEGACY', '4']], array_map(static fn (array $row): array => [$row[0], $row[3]], $this->mine($rows)));

        $this->sell(self::PREFIX.'LEGACY', 1, '-10 days', saleElement: 0);
        $recent = $this->sell(self::PREFIX.'NULLID', 1, '-10 days')->getOrderProducts()->getFirst();
        $recent->setProductSaleElementsId(null)->save($this->getPropelConnection());

        [, $rows] = $this->csv(DormantStockExport::class, null);
        self::assertSame([self::PREFIX.'IDLE'], array_column($this->mine($rows), 0), 'the two sold, with or without the id');
    }

    public function testACombinationMadeAgainWithItsReferenceKeepsItsSales(): void
    {
        $saleElement = $this->product('AGAIN', price: 10.0, quantity: 8)->getDefaultSaleElements();
        $idBefore = (int) $saleElement->getId();
        $this->sell(self::PREFIX.'AGAIN', 4, '2001-02-10 10:00:00', saleElement: $idBefore);
        $this->sell(self::PREFIX.'AGAIN', 1, '-10 days', saleElement: $idBefore);

        // The combinations generated again: the same reference under another id.
        $again = $saleElement->copy();
        $saleElement->delete($this->getPropelConnection());
        $again->save($this->getPropelConnection());
        self::assertNotSame($idBefore, (int) $again->getId());

        [, $rows] = $this->csv(StockRotationExport::class, $this->firstQuarter());
        self::assertSame(['4'], array_column($this->mine($rows), 3));

        $this->product('IDLE', price: 10.0, quantity: 8);
        [, $rows] = $this->csv(DormantStockExport::class, null);
        self::assertSame([self::PREFIX.'IDLE'], array_column($this->mine($rows), 0));
    }

    public function testTheBundlesAreLeftOutOfTheValuationTheRotationAndTheDormantStock(): void
    {
        $bundle = $this->product('BUNDLE', price: 10.0, quantity: 5);
        $bundle->setIsBundle(1)->save($this->getPropelConnection());
        $this->product('PLAIN', price: 10.0, quantity: 5);
        $this->sell(self::PREFIX.'BUNDLE', 1, '2001-02-10 10:00:00', saleElement: $this->saleElementOf('BUNDLE'));
        $this->sell(self::PREFIX.'PLAIN', 1, '2001-02-10 10:00:00');

        [, $rows] = $this->csv(StockValuationExport::class, null);
        self::assertSame([self::PREFIX.'PLAIN'], array_column($this->mine($rows), 0), 'the stock of a bundle is the one of its components');

        [, $rows] = $this->csv(StockRotationExport::class, $this->firstQuarter());
        self::assertSame([self::PREFIX.'PLAIN'], array_column($this->mine($rows), 0));

        [, $rows] = $this->csv(DormantStockExport::class, null);
        self::assertSame([self::PREFIX.'PLAIN'], array_column($this->mine($rows), 0));
    }

    public function testTheCostOfAUnitKeepsFourDecimalsSoThatAVerySmallCostIsNotZero(): void
    {
        $this->product('CHEAP', price: 10.0, quantity: 100, purchase: '0.004200');

        [, $rows] = $this->csv(StockValuationExport::class, null);

        self::assertSame([[self::PREFIX.'CHEAP', 'Product CHEAP', '100', '0.0042', '10', '0.42', '1000']], $this->mine($rows));
    }

    public function testTheRotationLeavesOutVirtualProductsAndKeepsASoldOutReferenceThatSold(): void
    {
        $this->product('FAST', price: 10.0, quantity: 2);
        $this->product('SOLDOUT', price: 10.0, quantity: 0);
        $this->product('VIRTUAL', price: 10.0, quantity: 5, virtual: true);
        $this->sell(self::PREFIX.'FAST', 4, '2001-02-10 10:00:00');
        $this->sell(self::PREFIX.'SOLDOUT', 4, '2001-02-10 10:00:00');
        $this->sell(self::PREFIX.'VIRTUAL', 4, '2001-02-10 10:00:00');

        [, $rows] = $this->csv(StockRotationExport::class, $this->firstQuarter());

        // FAST: 4 / (2 + 4 / 2) = 1; SOLDOUT: 4 / (0 + 4 / 2) = 2; the virtual product is not listed.
        self::assertSame([
            [self::PREFIX.'FAST', 'Product FAST', '2', '4', '1'],
            [self::PREFIX.'SOLDOUT', 'Product SOLDOUT', '0', '4', '2'],
        ], $this->mine($rows));
    }

    public function testTheValuationLeavesOutANegativeStock(): void
    {
        $this->product('NEGATIVE', price: 10.0, quantity: -2);
        $this->product('KEPT', price: 10.0, quantity: 1);

        [, $rows] = $this->csv(StockValuationExport::class, null);

        self::assertSame([self::PREFIX.'KEPT'], array_column($this->mine($rows), 0));
    }

    public function testTheDormantStockListsTheCombinationsWithoutSaleEvenWithAnEmptyStock(): void
    {
        $this->product('SOLD', price: 10.0, quantity: 3);
        $this->product('DORMANT', price: 10.0, quantity: 5, purchase: '2.500000');
        $this->product('EMPTY', price: 10.0, quantity: 0);
        $this->product('VIRTUAL', price: 10.0, quantity: 5, virtual: true);
        $this->sell(self::PREFIX.'SOLD', 1, '-10 days');

        [, $rows] = $this->csv(DormantStockExport::class, null);

        self::assertSame([
            [self::PREFIX.'DORMANT', 'Product DORMANT', '5', '2.5', '10', '12.5', '50'],
            [self::PREFIX.'EMPTY', 'Product EMPTY', '0', '', '10', '0', '0'],
        ], $this->mine($rows));
    }

    public function testTheDormantStockWithoutPeriodNorFilterLooksBackTheDefaultDays(): void
    {
        $this->product('OLD', price: 10.0, quantity: 1);
        $this->product('RECENT', price: 10.0, quantity: 1);
        $this->sell(self::PREFIX.'OLD', 1, '-200 days');
        $this->sell(self::PREFIX.'RECENT', 1, '-10 days');

        [, $rows] = $this->csv(DormantStockExport::class, null);
        self::assertSame([self::PREFIX.'OLD'], array_column($this->mine($rows), 0));

        // A scheduled report or a job carries a period: the dormant stock does not take it, N stays 180.
        [, $rows] = $this->csv(DormantStockExport::class, $this->firstQuarter());
        self::assertSame([self::PREFIX.'OLD'], array_column($this->mine($rows), 0), 'the period of a job is not N');
    }

    public function testTheDaysFilterReplacesThePeriodOfTheJob(): void
    {
        $this->product('D45', price: 10.0, quantity: 1);
        $this->product('D10', price: 10.0, quantity: 1);
        $this->sell(self::PREFIX.'D45', 1, '-45 days');
        $this->sell(self::PREFIX.'D10', 1, '-10 days');
        $this->product('D100', price: 10.0, quantity: 1);
        $this->sell(self::PREFIX.'D100', 1, '-100 days');

        [, $rows] = $this->csv(DormantStockExport::class, $this->firstQuarter(), ['days' => '30']);
        self::assertSame([self::PREFIX.'D100', self::PREFIX.'D45'], array_column($this->mine($rows), 0), 'Thirty days win over the period of the job.');

        [, $rows] = $this->csv(DormantStockExport::class, null, ['days' => '60']);
        self::assertSame([self::PREFIX.'D100'], array_column($this->mine($rows), 0), 'Only the sale of 100 days ago is out of the last 60 days.');
    }

    #[DataProvider('theIgnoredDays')]
    public function testADaysFilterOutOfRangeFallsBackToTheDefaultDays(string $days): void
    {
        $this->product('D45', price: 10.0, quantity: 1);
        $this->sell(self::PREFIX.'D45', 1, '-45 days');
        $this->product('D200', price: 10.0, quantity: 1);
        $this->sell(self::PREFIX.'D200', 1, '-200 days');

        [, $rows] = $this->csv(DormantStockExport::class, $this->firstQuarter(), ['days' => $days]);

        self::assertSame([self::PREFIX.'D200'], array_column($this->mine($rows), 0), 'the last 180 days');
    }

    #[DataProvider('theAcceptedDaysBounds')]
    public function testADaysFilterAtTheBoundsOfTheRangeIsApplied(string $days, bool $dormant): void
    {
        $this->product('D2', price: 10.0, quantity: 1);
        $this->sell(self::PREFIX.'D2', 1, '-2 days');
        $this->product('D400', price: 10.0, quantity: 1);
        $this->sell(self::PREFIX.'D400', 1, '-400 days');
        $this->product('NEVER', price: 10.0, quantity: 1);

        [, $rows] = $this->csv(DormantStockExport::class, null, ['days' => $days]);

        // One day: both sold before it, both dormant. 3650 days: both sold within, none dormant (180 would keep D400).
        self::assertSame($dormant ? [self::PREFIX.'D2', self::PREFIX.'D400', self::PREFIX.'NEVER'] : [self::PREFIX.'NEVER'], array_column($this->mine($rows), 0));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function theAcceptedDaysBounds(): iterable
    {
        yield 'minimum' => ['1', true];
        yield 'maximum' => ['3650', false];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function theIgnoredDays(): iterable
    {
        yield 'zero' => ['0'];
        yield 'above the maximum' => ['3651'];
        yield 'not a number' => ['abc'];
    }

    /**
     * @param list<list<string>> $rows
     *
     * @return list<list<string>>
     */
    private function mine(array $rows): array
    {
        return array_values(array_filter($rows, static fn (array $row): bool => str_starts_with($row[0], self::PREFIX)));
    }

    /**
     * @return array{start: \DateTime, end: \DateTime}
     */
    private function firstQuarter(): array
    {
        return ['start' => new \DateTime('2001-01-01 00:00:00'), 'end' => new \DateTime('2001-03-31 23:59:59')];
    }

    private function product(string $name, float $price, int $quantity, ?string $purchase = null, bool $virtual = false): Product
    {
        $product = $this->factory->product(
            $this->factory->category(),
            $this->factory->taxRule(),
            Currency::getDefaultCurrency(),
            ['ref' => self::PREFIX.$name, 'title' => 'Product '.$name, 'basePrice' => $price, 'baseQuantity' => $quantity],
        );
        $product->setVirtual($virtual ? 1 : 0)->save($this->getPropelConnection());

        $pse = $product->getDefaultSaleElements();
        $pse->setRef(self::PREFIX.$name)->setPurchasePrice($purchase)->save($this->getPropelConnection());

        return $product;
    }

    private function mainSupplierPrice(Product $product, string $price): void
    {
        $supplier = (new Supplier())->setName('Supplier of '.$product->getRef())->setCurrencyId(Currency::getDefaultCurrency()->getId());
        $supplier->save($this->getPropelConnection());
        (new ProductSaleElementsSupplier())
            ->setSupplierId($supplier->getId())
            ->setProductSaleElementsId($product->getDefaultSaleElements()->getId())
            ->setPrice($price)
            ->setIsMain(1)
            ->save($this->getPropelConnection());
    }

    private function saleElementOf(string $name): int
    {
        return (int) ProductQuery::create()->findOneByRef(self::PREFIX.$name)->getDefaultSaleElements()->getId();
    }

    /**
     * @param int|null $saleElement the id the line keeps of its combination: the one holding the reference by default, 0 for a line that kept none
     */
    private function sell(string $combinationRef, int $quantity, string $at, string $status = OrderStatus::CODE_PAID, ?int $saleElement = null): Order
    {
        $order = $this->factory->order($this->factory->customer($this->factory->customerTitle()), ['statusCode' => $status, 'postage' => '0.000000']);
        $order->setCreatedAt(new \DateTime($at));
        $order->save($this->getPropelConnection());
        $this->factory->orderProduct($order, [
            'productSaleElementsRef' => $combinationRef,
            'productSaleElementsId' => $saleElement ?? (int) ProductSaleElementsQuery::create()->findOneByRef($combinationRef)?->getId(),
            'quantity' => $quantity,
        ]);

        return $order;
    }

    /**
     * @param array{start: \DateTime|null, end: \DateTime|null}|null $range
     * @param array<string, scalar>|null                             $filters
     *
     * @return array{list<string>, list<list<string>>} the header and the rows of the CSV file
     */
    private function csv(string $handleClass, ?array $range, ?array $filters = null, bool $withPurchasePrices = true): array
    {
        $export = (new Export())->setRef('stock-report-test')->setHandleClass($handleClass);

        $event = $this->getService(ExportHandler::class)->export(
            $export,
            $this->getService(SerializerManager::class)->get('thelia.csv'),
            null,
            LangQuery::create()->findOneByLocale('en_US'),
            false,
            false,
            $range,
            null,
            null,
            $filters,
            $withPurchasePrices,
        );
        $this->files[] = $event->getFilePath();

        $handle = fopen($event->getFilePath(), 'r');
        $headers = fgetcsv($handle, null, ',', '"', '');
        $rows = [];

        while (false !== ($row = fgetcsv($handle, null, ',', '"', ''))) {
            $rows[] = $row;
        }

        fclose($handle);

        return [$headers, $rows];
    }
}
