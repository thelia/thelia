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

namespace Thelia\Tests\Unit\Domain\DataTransfer\Export;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Propel\Runtime\Adapter\AdapterInterface;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Connection\StatementInterface;
use Propel\Runtime\Propel;
use Thelia\Core\Translation\Translator;
use Thelia\Domain\DataTransfer\Exception\DataTransferNoDataFoundException;
use Thelia\Domain\DataTransfer\Export\AbstractExport;
use Thelia\Domain\DataTransfer\Export\Type\AbstractStockReportExport;
use Thelia\Domain\DataTransfer\Export\Type\DormantStockExport;
use Thelia\Domain\DataTransfer\Export\Type\StockRotationExport;
use Thelia\Domain\DataTransfer\Export\Type\StockValuationExport;
use Thelia\Domain\Purchasing\Cost\ReferenceCostProvider;
use Thelia\Model\Currency;
use Thelia\Model\Lang;
use Thelia\Model\OrderStatus;

/**
 * The stock exports without a database: the connection answers from a fake statement that records
 * the SQL and the values bound to it.
 */
final class StockReportExportsTest extends TestCase
{
    private const DATASOURCE = 'unit_stock_reports';

    private const PRICE = 'IF(pse.promo = 1 AND pp.promo_price IS NOT NULL, pp.promo_price, pp.price)';

    private const SALES_JOIN = 'JOIN `order` o ON o.id = op.order_id AND o.created_at BETWEEN :from AND :to
        JOIN order_status os ON os.id = o.status_id
            AND IF(os.protected_status = 1, os.code, COALESCE(NULLIF(os.equivalent_code, \'\'), os.code)) IN (:status0, :status1, :status2)';

    private const SOLD = 'COALESCE((SELECT SUM(op.quantity) FROM order_product op '.self::SALES_JOIN.' WHERE op.product_sale_elements_id = pse.id), 0)
        + COALESCE((SELECT SUM(op.quantity) FROM order_product op '.self::SALES_JOIN.' WHERE op.product_sale_elements_ref = pse.ref AND NOT EXISTS (SELECT 1 FROM product_sale_elements named WHERE named.id = op.product_sale_elements_id)), 0)';

    private const WITHOUT_SALE = 'NOT EXISTS (SELECT 1 FROM order_product op '.self::SALES_JOIN.' WHERE op.product_sale_elements_id = pse.id)
        AND NOT EXISTS (SELECT 1 FROM order_product op '.self::SALES_JOIN.' WHERE op.product_sale_elements_ref = pse.ref AND NOT EXISTS (SELECT 1 FROM product_sale_elements named WHERE named.id = op.product_sale_elements_id))';

    private string $previousDatasource;

    private ?Translator $previousTranslator;

    private string $preparedSql = '';

    /** @var list<array{string, mixed}> */
    private array $bound = [];

    private int $executions = 0;

    protected function setUp(): void
    {
        $container = Propel::getServiceContainer();
        $this->previousDatasource = $container->getDefaultDatasource();
        $this->previousTranslator = (new \ReflectionProperty(Translator::class, 'instance'))->getValue();

        $container->setAdapter(self::DATASOURCE, $this->createStub(AdapterInterface::class));
        $container->setDefaultDatasource(self::DATASOURCE);
        $this->answerWith([['reference' => 'A']]);

        $currency = new Currency();
        $currency->setId(7)->setRate(1.0);
        (new \ReflectionProperty(Currency::class, 'defaultCurrency'))->setValue(null, $currency);
    }

    protected function tearDown(): void
    {
        Propel::getServiceContainer()->setDefaultDatasource($this->previousDatasource);
        (new \ReflectionProperty(Translator::class, 'instance'))->setValue(null, $this->previousTranslator);
        Currency::resetDefaultCurrencyCache();
    }

    public function testTheDormantCombinationsAreReadWithTheirSales(): void
    {
        $this->read(DormantStockExport::class);

        $this->assertSql(self::valuedCombinations('p.virtual = 0 AND p.is_bundle = 0 AND '.self::WITHOUT_SALE).' ORDER BY t.quantity DESC, t.reference');
        self::assertSame(1, $this->executions);
    }

    public function testTheValuationIsSortedByTheValueAtCostOnlyForWhoMaySeeTheCosts(): void
    {
        $this->read(StockValuationExport::class, null, true);

        $this->assertSql(self::valuedCombinations('p.virtual = 0 AND p.is_bundle = 0 AND pse.quantity > 0', false).' ORDER BY value DESC, t.reference');
    }

    public function testTheRotationReadsTheSalesOfEveryCombination(): void
    {
        $this->read(StockRotationExport::class);

        $this->assertSql(
            'SELECT t.reference, t.title, t.quantity, t.sold,
                ROUND(t.sold / NULLIF(t.quantity + t.sold / 2, 0), 2) AS rotation
            FROM (
                SELECT pse.ref AS reference, pi.title AS title, pse.quantity AS quantity, '.self::SOLD.' AS sold
                FROM product_sale_elements pse
                JOIN product p ON p.id = pse.product_id
                LEFT JOIN product_i18n pi ON pi.id = p.id AND pi.locale = :locale
                WHERE p.virtual = 0 AND p.is_bundle = 0
            ) t
            WHERE t.sold > 0 OR t.quantity > 0
            ORDER BY rotation ASC, t.sold DESC, t.reference',
        );
    }

    public function testTheValuationReadsTheStockInHandWithoutAPeriod(): void
    {
        $this->read(StockValuationExport::class);

        $this->assertSql(self::valuedCombinations('p.virtual = 0 AND p.is_bundle = 0 AND pse.quantity > 0', false).' ORDER BY selling_value DESC, t.reference', 'told nothing, the order does not follow the costs');
        self::assertSame([[':locale', 'fr_FR']], $this->bound, 'A period is bound only for a period report.');
    }

    public function testAPeriodReportBindsTheLocaleThePeriodAndTheSaleStatuses(): void
    {
        $this->read(StockRotationExport::class, ['start' => new \DateTime('2024-01-02 03:04:05'), 'end' => new \DateTimeImmutable('2024-02-03 04:05:06')]);

        self::assertSame([
            [':locale', 'fr_FR'],
            [':from', '2024-01-02 03:04:05'],
            [':to', '2024-02-03 04:05:06'],
            [':status0', OrderStatus::CODE_PAID],
            [':status1', OrderStatus::CODE_PROCESSING],
            [':status2', OrderStatus::CODE_SENT],
        ], $this->bound);
    }

    public function testAJobWithoutAPeriodGoesFromTheFirstOrderUntilTheEndOfToday(): void
    {
        $this->read(StockRotationExport::class);

        self::assertSame('1970-01-01 00:00:00', $this->bound[1][1]);
        self::assertSame(date('Y-m-d').' 23:59:59', $this->bound[2][1]);
    }

    public function testABoundThatIsNotADateKeepsItsDefault(): void
    {
        $this->read(StockRotationExport::class, ['start' => '2024-01-02', 'end' => null]);
        self::assertSame('1970-01-01 00:00:00', $this->bound[1][1]);
        self::assertSame(date('Y-m-d').' 23:59:59', $this->bound[2][1]);

        $this->read(StockRotationExport::class, ['end' => new \DateTime('2024-02-03 04:05:06')]);
        self::assertSame('1970-01-01 00:00:00', $this->bound[1][1]);
        self::assertSame('2024-02-03 04:05:06', $this->bound[2][1]);

        $this->read(StockRotationExport::class, ['start' => new \DateTime('2024-01-02 03:04:05')]);
        self::assertSame('2024-01-02 03:04:05', $this->bound[1][1]);
        self::assertSame(date('Y-m-d').' 23:59:59', $this->bound[2][1]);
    }

    public function testTheDormantPeriodDefaultsToTheLastHundredAndEightyDays(): void
    {
        $before = (new \DateTimeImmutable('-180 days'))->getTimestamp();
        $this->read(DormantStockExport::class);
        $after = (new \DateTimeImmutable('-180 days'))->getTimestamp();

        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $this->bound[1][1]);
        self::assertGreaterThanOrEqual($before, strtotime($this->bound[1][1]));
        self::assertLessThanOrEqual($after, strtotime($this->bound[1][1]));
    }

    public function testTheDaysOfTheScreenAreTheDaysWithoutSale(): void
    {
        foreach ([1, 30, DormantStockExport::DAYS_MAX] as $days) {
            $export = new DormantStockExport();
            $export->filterWith([DormantStockExport::FILTER_DAYS => (string) $days]);

            self::assertSame($days, $export->days());
        }
    }

    public function testThePeriodOfAJobIsNotTheDaysWithoutSale(): void
    {
        $this->bound = [];
        $export = new DormantStockExport();
        $language = new Lang();
        $language->setLocale('fr_FR');
        (new \ReflectionProperty(AbstractExport::class, 'language'))->setValue($export, $language);
        $export->setRangeDate(['start' => new \DateTime('2001-01-01'), 'end' => new \DateTime('2001-03-31')]);
        $export->filterWith([DormantStockExport::FILTER_DAYS => '30']);
        $before = (new \DateTimeImmutable('-30 days'))->getTimestamp();

        (new \ReflectionMethod($export, 'getData'))->invoke($export);

        self::assertGreaterThanOrEqual($before, strtotime($this->bound[1][1]), 'the start is 30 days ago, not 2001');
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function filtersThatFallBackToTheDefaultDays(): iterable
    {
        yield 'no filter' => [[]];
        yield 'zero' => [[DormantStockExport::FILTER_DAYS => '0']];
        yield 'negative' => [[DormantStockExport::FILTER_DAYS => '-5']];
        yield 'over the maximum' => [[DormantStockExport::FILTER_DAYS => (string) (DormantStockExport::DAYS_MAX + 1)]];
        yield 'not a number' => [[DormantStockExport::FILTER_DAYS => 'abc']];
        yield 'a number followed by text' => [[DormantStockExport::FILTER_DAYS => '30 days']];
    }

    /**
     * @param array<string, mixed> $filters
     */
    #[DataProvider('filtersThatFallBackToTheDefaultDays')]
    public function testAFilterOutOfRangeFallsBackToTheDefaultDays(array $filters): void
    {
        $export = new DormantStockExport();
        $export->filterWith([DormantStockExport::FILTER_DAYS => '30']);
        $export->filterWith($filters);

        self::assertSame(DormantStockExport::DAYS_DEFAULT, $export->days());
        self::assertNull(DormantStockExport::validDays($filters[DormantStockExport::FILTER_DAYS] ?? null));
    }

    public function testAmountsAreWrittenAsNumbersWithTwoDecimalsAtMostAndTheUnitCostWithFour(): void
    {
        $this->answerWith([[
            'reference' => 'SKU',
            'quantity' => '3',
            'cost' => '12.3456',
            'selling_price' => '1.239',
            'value' => '-0.001',
            'selling_value' => '7',
            'rotation' => '0.5',
            'sold' => '4',
        ]]);

        $rows = $this->read(StockRotationExport::class);

        self::assertSame(12.3456, $rows[0]['cost']);
        self::assertSame(1.24, $rows[0]['selling_price']);
        self::assertSame('0', (string) $rows[0]['value'], 'A negative zero is written as zero.');
        self::assertSame(7.0, $rows[0]['selling_value']);
        self::assertSame(0.5, $rows[0]['rotation']);
        self::assertSame('SKU', $rows[0]['reference']);
        self::assertSame('3', $rows[0]['quantity']);
        self::assertSame('4', $rows[0]['sold']);
    }

    public function testAnEmptyAmountStaysEmpty(): void
    {
        $this->answerWith([['reference' => 'SKU', 'cost' => null, 'value' => null]]);

        $row = $this->read(StockValuationExport::class)[0];
        self::assertNull($row['cost']);
        self::assertNull($row['value'], 'No cost and no selling price: the value is unknown, not zero.');
    }

    public function testNoRowIsNoExport(): void
    {
        $this->answerWith([]);
        $translator = $this->createMock(Translator::class);
        $translator->expects(self::once())->method('trans')->with('No data found for your export.')->willReturn('Rien à exporter.');
        (new \ReflectionProperty(Translator::class, 'instance'))->setValue(null, $translator);

        $this->expectException(DataTransferNoDataFoundException::class);
        $this->expectExceptionMessage('Rien à exporter.');

        $this->read(StockValuationExport::class);
    }

    public function testAFormulaInTheReferenceOrTheTitleIsNeutralizedAndNothingElse(): void
    {
        $row = (new StockValuationExport())->beforeSerialize([
            'reference' => '=CMD()',
            'title' => '+SUM(A1)',
            'quantity' => '=1+1',
            'created' => new \DateTime('2024-01-02 03:04:05'),
        ]);

        self::assertSame("'=CMD()", $row['reference']);
        self::assertSame("'+SUM(A1)", $row['title']);
        self::assertSame('=1+1', $row['quantity']);
        self::assertSame('2024-01-02 03:04:05', $row['created'], 'The parent still formats the dates.');
    }

    /**
     * @param array{start?: mixed, end?: mixed}|null $period
     *
     * @return list<array<string, mixed>>
     */
    private function read(string $exportClass, ?array $period = null, bool $purchasePrices = false): array
    {
        $this->bound = [];
        $export = new $exportClass();
        $export->allowPurchasePrices($purchasePrices);
        \assert($export instanceof AbstractStockReportExport);
        $language = new Lang();
        $language->setLocale('fr_FR');
        (new \ReflectionProperty(AbstractExport::class, 'language'))->setValue($export, $language);
        $export->setRangeDate($period);

        return (new \ReflectionMethod($export, 'getData'))->invoke($export);
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function answerWith(array $rows): void
    {
        $statement = $this->createMock(StatementInterface::class);
        $statement->method('bindValue')->willReturnCallback(function (mixed $name, mixed $value): bool {
            $this->bound[] = [$name, $value];

            return true;
        });
        $statement->method('execute')->willReturnCallback(function (): bool {
            ++$this->executions;

            return true;
        });
        $statement->method('fetchAll')->with(\PDO::FETCH_ASSOC)->willReturn($rows);

        $connection = $this->createStub(ConnectionInterface::class);
        $connection->method('prepare')->willReturnCallback(function (string $sql) use ($statement): StatementInterface {
            $this->preparedSql = $sql;

            return $statement;
        });

        $manager = new ConnectionManagerSingle(self::DATASOURCE);
        $manager->setConnection($connection);
        Propel::getServiceContainer()->setConnectionManager($manager);
    }

    /**
     * The valuation and the dormant stock share their columns: the cost is the reference cost of the margins.
     * The valuation alone leaves the value empty when the cost is unknown.
     */
    private static function valuedCombinations(string $where, bool $sellingPriceFallback = true): string
    {
        $price = self::PRICE;
        $valuedAt = $sellingPriceFallback ? 'COALESCE(t.cost, t.selling_price)' : 't.cost';

        return 'SELECT t.reference, t.title, t.quantity, t.cost, ROUND(t.selling_price, 2) AS selling_price,
                ROUND(t.quantity * '.$valuedAt.', 2) AS value,
                ROUND(t.quantity * t.selling_price, 2) AS selling_value
            FROM (
                SELECT pse.ref AS reference, pi.title AS title, pse.quantity AS quantity,
                    '.ReferenceCostProvider::sqlExpression('pse')." AS cost,
                    $price AS selling_price
                FROM product_sale_elements pse
                JOIN product p ON p.id = pse.product_id
                LEFT JOIN product_i18n pi ON pi.id = p.id AND pi.locale = :locale
                LEFT JOIN product_price pp ON pp.product_sale_elements_id = pse.id AND pp.currency_id = 7
                WHERE $where
            ) t";
    }

    private function assertSql(string $expected, string $message = ''): void
    {
        $collapse = static fn (string $sql): string => trim((string) preg_replace('/\s+/', ' ', $sql));

        self::assertSame($collapse($expected), $collapse($this->preparedSql), $message);
    }
}
