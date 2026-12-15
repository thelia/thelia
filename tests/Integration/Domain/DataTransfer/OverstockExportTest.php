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

use Thelia\Core\Archiver\ArchiverManager;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Core\Serializer\SerializerManager;
use Thelia\Domain\Catalog\Stock\OutOfStockPolicy;
use Thelia\Domain\DataTransfer\Export\MailableReportInterface;
use Thelia\Domain\DataTransfer\Export\PurchasePriceScopedExportInterface;
use Thelia\Domain\DataTransfer\Export\ResourceRestrictedExportInterface;
use Thelia\Domain\DataTransfer\Export\SaleUnitScopedExportInterface;
use Thelia\Domain\DataTransfer\ExportHandler;
use Thelia\Domain\DataTransfer\Job\ExportJobLauncher;
use Thelia\Domain\DataTransfer\Job\JobLifecycle;
use Thelia\Domain\DataTransfer\Job\JobStatus;
use Thelia\Domain\DataTransfer\Job\RunExportJobHandler;
use Thelia\Domain\Purchasing\Replenishment\OverstockCalculator;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderService;
use Thelia\Domain\SaleUnit\Access\AdminSaleUnitScope;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Export;
use Thelia\Model\ExportJob;
use Thelia\Model\ExportQuery;
use Thelia\Model\LangQuery;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderStatus;
use Thelia\Model\ProductSaleElements;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;
use Thelia\Tests\Integration\Domain\Purchasing\PurchasingFixtures;
use Thelia\Tests\Support\DataTransfer\CalculatorProbeExport;

/**
 * The overstock report is a report like the sales ones, exported, mailed and scheduled, open to
 * every administrator who runs the exports; only its cost columns follow the right on the
 * purchase prices.
 */
final class OverstockExportTest extends IntegrationTestCase
{
    use PurchasingFixtures;

    private const REF = 'thelia.export.overstock';

    private FixtureFactory $factory;

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->factory = $this->createFixtureFactory();
        ConfigQuery::write('replenishment_forecast_days', '90');
        ConfigQuery::write('sales_forecast_mode', 'simple');
        ConfigQuery::write('overstock_coverage_days', '180');
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        ConfigQuery::resetCache();

        parent::tearDown();
    }

    public function testTheOverstockIsAReportOfTheStockReportsOpenToEveryoneWhoExports(): void
    {
        $export = ExportQuery::create()->findOneByRef(self::REF) ?? self::fail('The overstock export is not in the catalogue.');
        $handler = $export->getHandleClassInstance();

        self::assertSame('thelia.export.reports', $export->getExportCategory()?->getRef());
        self::assertInstanceOf(MailableReportInterface::class, $handler);
        self::assertInstanceOf(SaleUnitScopedExportInterface::class, $handler);
        self::assertInstanceOf(PurchasePriceScopedExportInterface::class, $handler);
        self::assertNotInstanceOf(ResourceRestrictedExportInterface::class, $handler, 'the report is open to all, only its cost columns are not');
        self::assertFalse($handler->useRangeDate());
    }

    public function testTheFileHoldsTheCoverageTheSurplusTheValueAndTheOpenOrders(): void
    {
        $item = $this->selling(400.0);
        $this->link($this->supplier(), $item, ['isMain' => 1, 'price' => '2.500000']);
        $unknown = $this->selling(1000.0);

        $rows = $this->rowsOf($this->export(true));
        $mine = $this->rowFor($rows, $item);

        self::assertSame('400', $mine['Days of coverage']);
        self::assertSame('220', $mine['Surplus quantity']);
        self::assertSame('2.5', $mine['Unit cost']);
        self::assertSame('550', $mine['Value of the surplus']);
        self::assertSame('', $this->rowFor($rows, $unknown)['Value of the surplus'], 'an unknown value is empty, not zero');
        self::assertSame('', $this->rowFor($rows, $unknown)['Unit cost']);
    }

    public function testWithoutTheRightOnThePurchasePricesTheCostColumnsAreNotInTheFile(): void
    {
        $item = $this->selling(400.0);
        $this->link($this->supplier(), $item, ['isMain' => 1, 'price' => '2.500000']);

        $file = $this->export(false);
        $rows = $this->rowsOf($file);

        self::assertArrayNotHasKey('Unit cost', $rows[0]);
        self::assertArrayNotHasKey('Value of the surplus', $rows[0]);
        self::assertSame('220', $this->rowFor($rows, $item)['Surplus quantity'], 'the quantities stay');
        self::assertStringNotContainsString('550', (string) file_get_contents($file));
        self::assertStringNotContainsString('2.5', (string) file_get_contents($file));
    }

    public function testAnExportNobodyToldIsWrittenWithoutTheCostColumns(): void
    {
        $handler = ExportQuery::create()->findOneByRef(self::REF)?->getHandleClassInstance() ?? self::fail('No overstock export.');
        $handler->setLang(LangQuery::create()->findOneByLocale('en_US'));

        $line = $handler->applyOrderAndAliases(['reference' => 'X', 'unit_cost' => 1.0, 'surplus_value' => 2.0, 'surplus' => 3.0]);

        self::assertArrayNotHasKey('Unit cost', $line);
        self::assertArrayNotHasKey('Value of the surplus', $line);
        self::assertSame(3.0, $line['Surplus quantity']);
    }

    public function testTheDurationOfTheScreenTravelsAsAFilter(): void
    {
        $item = $this->selling(400.0);

        self::assertNull($this->rowFor($this->rowsOf($this->export(true, ['coverage_days' => '500'], true)), $item), 'under the 500 days allowed');
        self::assertSame('300', $this->rowFor($this->rowsOf($this->export(true, ['coverage_days' => '100'])), $item)['Surplus quantity']);
        self::assertSame('220', $this->rowFor($this->rowsOf($this->export(true, ['coverage_days' => 'abc'])), $item)['Surplus quantity'], 'a value that is not a duration reads as the setting of the shop');
    }

    public function testTheOpenOrdersAreListedWithTheirSupplier(): void
    {
        $item = $this->selling(150.0);
        $supplier = $this->supplier(['name' => 'Textiles Martin']);
        $service = $this->getService(SupplierOrderService::class);
        $order = $service->createDraft($supplier->getId());
        $service->addLine($order->getId(), $item->getId(), 100.0, 'en_US');
        $service->markSent($order->getId(), new \DateTimeImmutable('today'));

        $row = $this->rowFor($this->rowsOf($this->export(false)), $item);

        self::assertSame(\sprintf('%s (Textiles Martin, 100)', $order->getRef()), $row['Supplier orders in progress']);
        self::assertSame('70', $row['Surplus quantity']);
    }

    public function testTheDraftsAreInTheirOwnColumnNextToTheOnOrderOne(): void
    {
        $item = $this->selling(150.0);
        $supplier = $this->supplier();
        $service = $this->getService(SupplierOrderService::class);
        $sent = $service->createDraft($supplier->getId());
        $service->addLine($sent->getId(), $item->getId(), 100.0, 'en_US');
        $service->markSent($sent->getId(), new \DateTimeImmutable('today'));
        $draft = $service->createDraft($supplier->getId());
        $service->addLine($draft->getId(), $item->getId(), 30.0, 'en_US');

        $row = $this->rowFor($this->rowsOf($this->export(false)), $item);

        self::assertSame('100', $row['On order']);
        self::assertSame('30', $row['In draft']);
    }

    public function testAnAdministratorRunsTheExportWithTheCostColumnsOnlyWithTheRightOnThePurchasePrices(): void
    {
        $item = $this->selling(400.0);
        $this->link($this->supplier(), $item, ['isMain' => 1, 'price' => '2.500000']);
        $withRight = $this->factory->restrictedAdmin([AdminResources::EXPORT => [AccessManager::VIEW], AdminResources::PURCHASE_PRICE => [AccessManager::VIEW]]);
        $withoutRight = $this->factory->restrictedAdmin([AdminResources::EXPORT => [AccessManager::VIEW]]);
        $superadministrator = $this->factory->admin();

        $asked = $this->rowFor($this->rowsOf($this->jobFile($withRight->getId())), $item);
        $refused = $this->rowFor($this->rowsOf($this->jobFile($withoutRight->getId())), $item);
        $all = $this->rowFor($this->rowsOf($this->jobFile($superadministrator->getId())), $item);
        $console = $this->rowFor($this->rowsOf($this->jobFile(null)), $item);

        self::assertSame('550', $asked['Value of the surplus']);
        self::assertSame('2.5', $asked['Unit cost']);
        self::assertArrayNotHasKey('Value of the surplus', $refused);
        self::assertArrayNotHasKey('Unit cost', $refused);
        self::assertSame('220', $refused['Surplus quantity']);
        self::assertSame('550', $all['Value of the surplus'], 'a superadministrator holds every right');
        self::assertSame('550', $console['Value of the surplus'], 'no administrator behind a job run from the console');
    }

    public function testWithoutTheRightTheFileIsNotOrderedByTheValueOfTheSurplus(): void
    {
        $longer = $this->selling(1000.0);
        $dearer = $this->selling(400.0);
        $this->link($this->supplier(), $longer, ['isMain' => 1, 'price' => '1.000000']);
        $this->link($this->supplier(), $dearer, ['isMain' => 1, 'price' => '9.000000']);

        $position = static function (array $rows, ProductSaleElements $item): int {
            foreach ($rows as $index => $row) {
                if ($row['Reference'] === $item->getRef()) {
                    return $index;
                }
            }

            return -1;
        };
        $with = $this->rowsOf($this->export(true));
        $without = $this->rowsOf($this->export(false));

        self::assertLessThan($position($with, $longer), $position($with, $dearer), 'with the right: the larger value of surplus first');
        self::assertLessThan($position($without, $dearer), $position($without, $longer), 'without it: the longer coverage first');
    }

    public function testTheHandlerHandsTheContainerCalculatorToAnExportThatAsksForIt(): void
    {
        CalculatorProbeExport::$received = null;
        $export = (new Export())
            ->setRef('test.calculator_probe')
            ->setHandleClass(CalculatorProbeExport::class)
            ->setExportCategoryId(ExportQuery::create()->findOneByRef(self::REF)?->getExportCategoryId());
        $export->save($this->getPropelConnection());

        $event = $this->getService(ExportHandler::class)->export($export, $this->getService(SerializerManager::class)->get('thelia.csv'), null, LangQuery::create()->findOneByLocale('en_US'));
        $this->files[] = $event->getFilePath();

        self::assertSame($this->getService(OverstockCalculator::class), CalculatorProbeExport::$received);
    }

    public function testAHandlerBuiltWithoutASecurityContextGivesAnAdministratorNoCost(): void
    {
        $admin = $this->factory->admin();
        $withoutContext = new RunExportJobHandler(
            $this->getService(ExportHandler::class),
            $this->getService(SerializerManager::class),
            $this->getService(ArchiverManager::class),
            $this->getService(JobLifecycle::class),
            $this->getService(AdminSaleUnitScope::class),
        );
        $mayRead = new \ReflectionMethod($withoutContext, 'mayReadPurchasePrices');

        self::assertFalse($mayRead->invoke($withoutContext, (new ExportJob())->setAdminId($admin->getId())), 'a superadministrator, but nobody to ask the right to');
        self::assertTrue($mayRead->invoke($withoutContext, new ExportJob()), 'no administrator behind the job: the console');
    }

    private function jobFile(?int $adminId): string
    {
        $job = $this->getService(ExportJobLauncher::class)->launch(
            ExportQuery::create()->findOneByRef(self::REF) ?? self::fail('No overstock export.'),
            'thelia.csv',
            language: LangQuery::create()->findOneByLocale('en_US'),
            adminId: $adminId,
        );
        $this->files[] = (string) $job->getFilePath();
        self::assertSame(JobStatus::DONE, $job->getJobStatus(), (string) $job->getError());

        return (string) $job->getFilePath();
    }

    /**
     * @param array<string, string> $filters
     */
    private function export(bool $purchasePrices, array $filters = [], bool $mayBeEmpty = false): string
    {
        try {
            $event = $this->getService(ExportHandler::class)->export(
                ExportQuery::create()->findOneByRef(self::REF) ?? self::fail('No overstock export.'),
                $this->getService(SerializerManager::class)->get('thelia.csv'),
                null,
                LangQuery::create()->findOneByLocale('en_US'),
                false,
                false,
                null,
                null,
                null,
                [] === $filters ? null : $filters,
                $purchasePrices,
            );
        } catch (\Thelia\Domain\DataTransfer\Exception\DataTransferNoDataFoundException $none) {
            if (!$mayBeEmpty) {
                throw $none;
            }

            $path = tempnam(sys_get_temp_dir(), 'overstock');
            file_put_contents($path, "\"Reference\"\n");
            $this->files[] = $path;

            return $path;
        }

        $this->files[] = $event->getFilePath();

        return $event->getFilePath();
    }

    /**
     * @param list<array<string, string>> $rows
     *
     * @return array<string, string>|null
     */
    private function rowFor(array $rows, ProductSaleElements $item): ?array
    {
        foreach ($rows as $row) {
            if ($item->getRef() === $row['Reference']) {
                return $row;
            }
        }

        return null;
    }

    private function selling(float $stock): ProductSaleElements
    {
        [$item] = $this->saleElements($this->factory);
        $item->setQuantity($stock)->setOutOfStockPolicy(OutOfStockPolicy::Refuse->value)->save($this->getPropelConnection());
        $order = $this->factory->order(null, ['statusCode' => OrderStatus::CODE_PAID]);
        $order->setCreatedAt(new \DateTimeImmutable('-10 days'))->save($this->getPropelConnection());
        $this->factory->orderProduct($order, ['productSaleElementsId' => $item->getId(), 'quantity' => 90.0, 'lineType' => OrderProduct::LINE_TYPE_PRODUCT]);

        return $item;
    }

    /**
     * @return list<array<string, string>>
     */
    private function rowsOf(string $file): array
    {
        $handle = fopen($file, 'r');
        $headers = fgetcsv($handle, null, ',', '"', '');
        $rows = [];

        while (false !== ($row = fgetcsv($handle, null, ',', '"', ''))) {
            if (\count($row) === \count($headers)) {
                $rows[] = array_combine($headers, $row);
            }
        }

        fclose($handle);

        return $rows;
    }
}
