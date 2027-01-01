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
use Propel\Runtime\Propel;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Thelia\Core\Serializer\SerializerManager;
use Thelia\Core\Serializer\SerializerNotForExportException;
use Thelia\Domain\Accounting\AccountingChart;
use Thelia\Domain\DataTransfer\Export\ExportReport;
use Thelia\Domain\DataTransfer\Export\ExportStorage;
use Thelia\Domain\DataTransfer\Export\ReportingExportInterface;
use Thelia\Domain\DataTransfer\Export\Type\SalesJournalExport;
use Thelia\Domain\DataTransfer\Export\Type\TaxSummaryExport;
use Thelia\Domain\DataTransfer\ExportHandler;
use Thelia\Domain\DataTransfer\Job\ExportJobLauncher;
use Thelia\Domain\DataTransfer\Job\JobStatus;
use Thelia\Exception\UserFacingFailure;
use Thelia\Model\ConfigQuery;
use Thelia\Model\CurrencyQuery;
use Thelia\Model\ExportJobQuery;
use Thelia\Model\ExportQuery;
use Thelia\Model\Lang;
use Thelia\Model\LangQuery;
use Thelia\Model\Map\CurrencyTableMap;
use Thelia\Model\Map\OrderProductTableMap;
use Thelia\Model\Map\OrderTableMap;
use Thelia\Model\ModuleQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderProductTax;
use Thelia\Model\OrderStatus;
use Thelia\Test\ActionIntegrationTestCase;

/**
 * The sales journal and the tax summary of a period: the invoices of the period by their
 * invoice date, booked balanced, the taxes of the summary being those of the journal.
 */
final class AccountingExportsTest extends ActionIntegrationTestCase
{
    private const FEC_FIELDS = ['JournalCode', 'JournalLib', 'EcritureNum', 'EcritureDate', 'CompteNum', 'CompteLib', 'CompAuxNum', 'CompAuxLib', 'PieceRef', 'PieceDate', 'EcritureLib', 'Debit', 'Credit', 'EcritureLet', 'DateLet', 'ValidDate', 'Montantdevise', 'Idevise'];

    protected function tearDown(): void
    {
        parent::tearDown();
        ConfigQuery::resetCache();
    }

    public function testWithoutAChartOfAccountsTheJournalRefusesAndSaysWhatIsMissing(): void
    {
        $this->chart('', '', '');

        $this->expectExceptionMessage('the customer account');

        $this->rows(new SalesJournalExport(), '2026-02');
    }

    public function testTheJournalOfAMonthBooksTheInvoicesOfThatMonthBalanced(): void
    {
        $this->chart('411000', '708500', '20:706200:445720,5.5:706055:445705');
        $february = $this->invoicedOrder('2026-02-10', [[100.0, 1, 20.0], [10.0, 3, 0.55]], postage: 12.0, postageTax: 2.0);
        $createdInJanuary = $this->invoicedOrder('2026-02-03', [[50.0, 1, 10.0]]);
        $createdInJanuary->setCreatedAt(new \DateTime('2026-01-28'))->save();
        $this->invoicedOrder('2026-03-01', [[50.0, 1, 10.0]]);

        $export = new SalesJournalExport();
        $rows = $this->mine($this->rows($export, '2026-02'), [$february, $createdInJanuary]);

        self::assertSame(self::FEC_FIELDS, array_keys($rows[0]));
        self::assertSame([(string) $createdInJanuary->getInvoiceRef(), (string) $february->getInvoiceRef()], array_values(array_unique(array_column($rows, 'PieceRef'))), 'By invoice date; the order placed in January is in the February journal.');
        self::assertSame($this->sum($rows, 'Debit'), $this->sum($rows, 'Credit'));
        $februaryRows = $this->mine($rows, [$february]);
        self::assertSame('2026-02-10', $februaryRows[0]['EcritureDate']);
        self::assertSame('411000', $februaryRows[0]['CompteNum']);
        self::assertSame((string) $february->getCustomer()->getRef(), $februaryRows[0]['CompAuxNum']);
        self::assertSame('', $februaryRows[1]['CompAuxNum'], 'The customer is named on the customer line only.');
        self::assertCount(2, array_filter($rows, static fn (array $row): bool => \in_array($row['CompteNum'], ['706200', '706055'], true) && (string) $february->getInvoiceRef() === $row['PieceRef']), 'Two rates, two product lines.');
        self::assertInstanceOf(ReportingExportInterface::class, $export);
    }

    public function testOrdersLeftOutAreNamedInTheReport(): void
    {
        $this->chart('411000', '708500', '20:706200:445720');
        $unmapped = $this->invoicedOrder('2026-02-11', [[100.0, 1, 10.0]]);
        $withoutReference = $this->invoicedOrder('2026-02-12', [[100.0, 1, 20.0]]);
        $withoutReference->setInvoiceRef(null)->save();

        $export = new SalesJournalExport();
        $rows = $this->rows($export, '2026-02');
        $report = implode("\n", [...$export->report()->lines(), ...$export->report()->warnings()]);

        self::assertSame([], $this->mine($rows, [$unmapped]));
        self::assertStringContainsString((string) $unmapped->getRef(), $report);
        self::assertStringContainsString('10.00%', $report);
        self::assertMatchesRegularExpression('/[1-9]\d* orders? of the period ha(?:s|ve) an invoice date but no invoice reference/', $report);
        self::assertStringContainsString('credit note', $report);
    }

    public function testAnActiveCreditNoteModuleWhoseTablesCannotBeReadIsNamedInTheReport(): void
    {
        $this->chart('411000', '708500', '20:706200:445720');
        $this->activateTheCreditNoteModule();

        // In a shop that has the module, its tables are there: one is renamed meanwhile.
        $hidden = $this->hideATableOfTheCreditNoteModule();

        try {
            $export = new SalesJournalExport();
            $this->rows($export, '2026-02');
            $warnings = implode("\n", $export->report()->warnings());
        } finally {
            if (null !== $hidden) {
                $hidden->exec('RENAME TABLE `hidden_credit_note_address` TO `credit_note_address`');
            }
        }

        self::assertStringContainsString('The CreditNote module is active but its tables cannot be read', $warnings);
    }

    public function testADiscountedOrderWhoseTaxIsOffItsRatesIsNamedInTheReport(): void
    {
        $this->chart('411000', '708500', '20:706200:445720,5.5:706055:445705');
        $order = $this->invoicedOrder('2026-02-13', [[100.0, 1, 20.0], [10.0, 3, 0.55]], discount: 15.0);
        ConfigQuery::write('last_unweighted_discount_tax_order_id', (string) $order->getId());

        $export = new SalesJournalExport();
        $rows = $this->rows($export, '2026-02');

        self::assertNotSame([], $this->mine($rows, [$order]), 'The order is booked as its invoice was issued.');
        self::assertStringContainsString((string) $order->getRef().': at 20.00%', implode("\n", $export->report()->warnings()));
    }

    public function testTheTaxSummaryAddsUpTheTaxesOfTheJournal(): void
    {
        $this->chart('411000', '708500', '20:706200:445720,5.5:706055:445705');
        $this->invoicedOrder('2026-02-10', [[100.0, 1, 20.0], [10.0, 3, 0.55]], postage: 12.0, postageTax: 2.0);
        $this->invoicedOrder('2026-02-20', [[33.33, 3, 6.67]], discount: 5.0);

        $journal = $this->rows(new SalesJournalExport(), '2026-02');
        $summary = $this->rows(new TaxSummaryExport(), '2026-02');

        $taxCredits = $this->sum(array_filter($journal, static fn (array $row): bool => \in_array($row['CompteNum'], ['445720', '445705'], true)), 'Credit');
        self::assertSame($taxCredits, $this->sum($summary, 'tax_amount'));
        self::assertSame(['period', 'rate', 'taxable_amount', 'tax_amount', 'pieces'], array_keys($summary[0]));
        self::assertSame('2026-02', $summary[0]['period']);
    }

    public function testTheLastSecondOfThePeriodIsInItAndTheNextOneIsNot(): void
    {
        $this->chart('411000', '708500', '20:706200:445720');
        $last = $this->invoicedOrder('2026-02-28', [[100.0, 1, 20.0]]);
        $last->setInvoiceDate(new \DateTime('2026-02-28 23:59:59'))->save();
        $next = $this->invoicedOrder('2026-03-01', [[100.0, 1, 20.0]]);
        $next->setInvoiceDate(new \DateTime('2026-03-01 00:00:00'))->save();
        $empty = $this->invoicedOrder('2026-02-15', [[100.0, 1, 20.0]]);
        $empty->setInvoiceRef('')->save();

        $export = new SalesJournalExport();
        $rows = $this->rows($export, '2026-02');

        self::assertNotSame([], $this->mine($rows, [$last]));
        self::assertSame([], $this->mine($rows, [$next]));
        self::assertSame([], array_filter($rows, static fn (array $row): bool => '' === $row['PieceRef']));
    }

    public function testMoreThanABatchOfInvoicesIsBooked(): void
    {
        $this->chart('411000', '708500', '20:706200:445720');
        $orders = [];

        for ($i = 0; $i < 205; ++$i) {
            $orders[] = $this->invoicedOrder('2026-02-1'.($i % 9), [[10.0, 1, 2.0]]);
        }

        // The shop runs with the instance pool on, which the tests turn off.
        OrderTableMap::clearInstancePool();
        OrderProductTableMap::clearInstancePool();
        Propel::enableInstancePooling();

        try {
            $export = new SalesJournalExport();
            $export->setLang(Lang::getDefaultLanguage());
            $export->setRangeDate(['start' => new \DateTime('2026-02-01 00:00:00'), 'end' => new \DateTime('2026-02-28 23:59:59')]);
            $rows = [];
            $firstRead = null;

            foreach ($export as $row) {
                $firstRead ??= \WeakReference::create(reset(OrderTableMap::$instances));
                $rows[] = $row;
            }

            unset($export);
            gc_collect_cycles();
            $pooledLines = \count(OrderProductTableMap::$instances);
            $pooledOrders = \count(OrderTableMap::$instances);
        } finally {
            Propel::disableInstancePooling();
            OrderTableMap::clearInstancePool();
            OrderProductTableMap::clearInstancePool();
            CurrencyTableMap::clearInstancePool();
        }

        self::assertCount(205, array_unique(array_column($this->mine($rows, $orders), 'PieceRef')));
        self::assertSame(0, $pooledLines, 'The models of each batch are let go.');
        self::assertSame(0, $pooledOrders);
        self::assertNull($firstRead->get(), 'Nothing keeps an invoice once its batch is booked, not even the currency it was read with.');
    }

    public function testAnOrderCostsTheJournalOneQueryWhateverItsLinesAddressAndCustomer(): void
    {
        $this->chart('411000', '708500', '20:706200:445720,5.5:706055:445705');
        $invoice = fn (): Order => $this->invoicedOrder('2031-05-10', [[100.0, 1, 20.0], [10.0, 3, 0.55]], postage: 12.0, postageTax: 2.0);

        for ($i = 0; $i < 10; ++$i) {
            $invoice();
        }

        $tenOrders = $this->queriesOf(fn (): array => $this->rows(new SalesJournalExport(), '2031-05'));

        for ($i = 0; $i < 10; ++$i) {
            $invoice();
        }

        $twentyOrders = $this->queriesOf(fn (): array => $this->rows(new SalesJournalExport(), '2031-05'));

        // Order::getTotalAmount() reads the totals of the invoice, once per order, and keeps them.
        self::assertLessThanOrEqual(10, $twentyOrders - $tenOrders, 'Lines, taxes, postage, address and customer are read by batch.');
    }

    public function testAnInvoiceIssuedDuringTheExportNeitherRepeatsNorPushesOutTheOthers(): void
    {
        $this->chart('411000', '708500', '20:706200:445720');
        $orders = [];

        for ($i = 0; $i < 201; ++$i) {
            $orders[] = $this->invoicedOrder('2031-06-10', [[10.0, 1, 2.0]]);
        }

        $export = new SalesJournalExport();
        $export->setLang(Lang::getDefaultLanguage());
        $export->setRangeDate(['start' => new \DateTime('2031-06-01 00:00:00'), 'end' => new \DateTime('2031-06-30 23:59:59')]);
        $rows = [];

        foreach ($export as $row) {
            if ([] === $rows) {
                $this->invoicedOrder('2031-06-01', [[10.0, 1, 2.0]]);
            }

            $rows[] = $row;
        }

        $rowsByPiece = array_count_values(array_column($this->mine($rows, $orders), 'PieceRef'));
        self::assertCount(201, $rowsByPiece);
        self::assertSame([3], array_values(array_unique($rowsByPiece)), 'Each invoice is booked once.');
    }

    public function testOrdersPlacedInThePeriodWithoutInvoiceAreCountedWithTheirReason(): void
    {
        $this->chart('411000', '708500', '20:706200:445720');
        $undated = $this->invoicedOrder('2031-07-10', [[100.0, 1, 20.0]]);
        $notInvoiced = [$this->invoicedOrder('2031-07-11', [[100.0, 1, 20.0]]), $this->invoicedOrder('2031-07-12', [[100.0, 1, 20.0]])];
        // A paid order is given its invoice date when it is saved: only an import or an older
        // version leaves an invoice reference without date.
        $connection = Propel::getConnection('TheliaMain');
        $connection->exec("UPDATE `order` SET invoice_date = NULL, created_at = '2031-07-05 10:00:00' WHERE id = ".(int) $undated->getId());
        $connection->exec("UPDATE `order` SET invoice_ref = NULL, invoice_date = NULL, created_at = '2031-07-06 10:00:00' WHERE id IN (".implode(',', array_map(static fn (Order $order): int => (int) $order->getId(), $notInvoiced)).')');

        $export = new SalesJournalExport();
        $this->rows($export, '2031-07');

        self::assertContains('1 order placed in the period has an invoice reference but no invoice date: it belongs to no period, book it by hand.', $export->report()->warnings());
        self::assertContains('2 orders placed in the period are not invoiced: they have no piece.', $export->report()->lines());
    }

    public function testTheReportSpeaksTheLanguageOfTheExport(): void
    {
        $this->chart('411000', '708500', '20:706200:445720');
        $this->invoicedOrder('2026-02-11', [[100.0, 1, 10.0]]);

        $export = new SalesJournalExport();
        $this->rows($export, '2026-02', 'fr_FR');

        self::assertStringContainsString('Commande', implode("\n", $export->report()->warnings()));
    }

    /**
     * @return iterable<string, array{string, int, string, string, string}>
     */
    public static function reportCounts(): iterable
    {
        yield 'one, English' => ['en_US', 1, '2031-08', '1 piece, debit ', '1 order placed in the period is not invoiced: it has no piece.'];
        yield 'two, English' => ['en_US', 2, '2031-09', '2 pieces, debit ', '2 orders placed in the period are not invoiced: they have no piece.'];
        yield 'one, French' => ['fr_FR', 1, '2031-10', '1 pièce, débit ', '1 commande passée dans la période n\'est pas facturée : elle n\'a pas de pièce.'];
        yield 'two, French' => ['fr_FR', 2, '2031-11', '2 pièces, débit ', '2 commandes passées dans la période ne sont pas facturées : elles n\'ont pas de pièce.'];
    }

    #[DataProvider('reportCounts')]
    public function testTheReportAgreesTheNounsWithTheirCount(string $locale, int $count, string $month, string $pieces, string $notInvoiced): void
    {
        $this->chart('411000', '708500', '20:706200:445720');
        $connection = Propel::getConnection('TheliaMain');
        $orderIds = [];

        for ($index = 0; $index < $count; ++$index) {
            $this->invoicedOrder($month.'-10', [[100.0, 1, 20.0]]);
            $unbilled = $this->invoicedOrder($month.'-11', [[100.0, 1, 20.0]]);
            $orderIds[] = (int) $unbilled->getId();
        }

        $connection->exec("UPDATE `order` SET invoice_ref = NULL, invoice_date = NULL, created_at = '".$month."-12 10:00:00' WHERE id IN (".implode(',', $orderIds).')');

        $export = new SalesJournalExport();
        $this->rows($export, $month, $locale);

        self::assertStringContainsString($pieces, implode("\n", $export->report()->lines()));
        self::assertContains($notInvoiced, $export->report()->lines());
    }

    public function testTheFecFormatIsNamedInTheLanguageOfTheBackOffice(): void
    {
        $fec = $this->getService(SerializerManager::class)->get('thelia.fec');
        $session = $this->getService('request_stack')->getMainRequest()->getSession();
        $previous = $session->getLang(false);

        try {
            $session->setLang(LangQuery::create()->findOneByLocale('en_US'));
            self::assertSame('FEC (tab separated accounting entries)', $fec->getName());

            $session->setLang(LangQuery::create()->findOneByLocale('fr_FR'));
            self::assertSame('FEC (écritures comptables séparées par des tabulations)', $fec->getName());
        } finally {
            $session->setLang($previous ?? Lang::getDefaultLanguage());
        }
    }

    public function testTheTaxSummaryListsTheRatesOfAMonthHighestFirst(): void
    {
        $this->chart('411000', '708500', '20:706200:445720,2.1:706021:445721');
        $this->invoicedOrder('2026-02-10', [[100.0, 1, 20.0], [10.0, 3, 0.21]]);

        $summary = array_values(array_filter($this->rows(new TaxSummaryExport(), '2026-02'), static fn (array $row): bool => '2026-02' === $row['period']));

        self::assertSame(['20.00', '2.10'], array_column($summary, 'rate'), 'By number, not by text: 2.1 sorts after 20 as text.');
    }

    public function testAnEmptyPeriodStillGivesTheFieldNames(): void
    {
        $this->chart('411000', '708500', '20:706200:445720');

        $tester = new CommandTester((new Application(self::$kernel))->find('export'));
        $tester->execute(['ref' => 'thelia.export.sales_journal', 'serializer' => 'thelia.fec', '--start' => '1990-01-01', '--end' => '1990-01-31']);

        self::assertSame(1, preg_match('/(\S+\.txt)/', $tester->getDisplay(), $file));
        self::assertSame(implode("\t", self::FEC_FIELDS)."\r\n", (string) file_get_contents($file[1]));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function accountingExports(): iterable
    {
        yield 'sales journal' => ['thelia.export.sales_journal'];
        yield 'tax summary' => ['thelia.export.tax_summary'];
        yield 'VAT by country' => ['thelia.export.vat_by_country'];
    }

    #[DataProvider('accountingExports')]
    public function testAnEmptyPeriodWrittenAsCsvGivesAnEmptyFile(string $exportRef): void
    {
        $this->chart('411000', '708500', '20:706200:445720');

        $tester = new CommandTester((new Application(self::$kernel))->find('export'));
        $tester->execute(['ref' => $exportRef, 'serializer' => 'thelia.csv', '--start' => '1990-01-01', '--end' => '1990-01-31']);

        $tester->assertCommandIsSuccessful();
        self::assertSame(1, preg_match('/(\S+\.csv)/', $tester->getDisplay(), $file));
        self::assertSame('', (string) file_get_contents($file[1]));
    }

    public function testTheFecFormatIsOfferedToTheAccountingExportsOnly(): void
    {
        $serializers = $this->getService(SerializerManager::class);
        $orders = (ExportQuery::create()->findOneByRef('thelia.export.orders') ?? self::fail('The order export is not in the catalogue.'))->getHandleClassInstance();

        self::assertArrayNotHasKey('thelia.fec', $serializers->getExportSerializers($orders));
        self::assertArrayHasKey('thelia.csv', $serializers->getExportSerializers($orders));
        self::assertArrayHasKey('thelia.fec', $serializers->getExportSerializers(new SalesJournalExport()));
        self::assertArrayNotHasKey('thelia.fec', $serializers->getExportSerializers(new TaxSummaryExport()));
        self::assertArrayNotHasKey('thelia.fec', $serializers->getImportSerializers());
        self::assertArrayHasKey('thelia.csv', $serializers->getImportSerializers());
    }

    public function testAnOtherExportAskedInTheFecFormatIsRefusedBeforeAnyJobIsRecorded(): void
    {
        $export = ExportQuery::create()->findOneByRef('thelia.export.orders') ?? self::fail('The order export is not in the catalogue.');
        $jobs = ExportJobQuery::create()->count();

        try {
            $this->getService(ExportJobLauncher::class)->launch($export, 'thelia.fec', language: Lang::getDefaultLanguage());
            self::fail('The FEC format is not made for the order export.');
        } catch (SerializerNotForExportException $refusal) {
            self::assertInstanceOf(UserFacingFailure::class, $refusal);
            self::assertStringContainsString('FEC', $refusal->getMessage());
        }

        self::assertSame($jobs, ExportJobQuery::create()->count());
    }

    public function testTheExportHandlerRefusesAFormatNotMadeForTheExport(): void
    {
        $export = ExportQuery::create()->findOneByRef('thelia.export.orders') ?? self::fail('The order export is not in the catalogue.');

        $this->expectException(SerializerNotForExportException::class);

        $this->getService(ExportHandler::class)->export($export, $this->getService(SerializerManager::class)->get('thelia.fec'), null, Lang::getDefaultLanguage());
    }

    public function testBothExportsAreInTheCatalogue(): void
    {
        self::assertSame(SalesJournalExport::class, ExportQuery::create()->findOneByRef('thelia.export.sales_journal')?->getHandleClass());
        self::assertSame(TaxSummaryExport::class, ExportQuery::create()->findOneByRef('thelia.export.tax_summary')?->getHandleClass());
    }

    public function testTheCommandWritesTheFecFileAndPrintsTheReport(): void
    {
        $this->chart('411000', '708500', '20:706200:445720');
        $this->invoicedOrder('2026-02-10', [[100.0, 1, 20.0]]);

        $tester = new CommandTester((new Application(self::$kernel))->find('export'));
        $tester->execute(['ref' => 'thelia.export.sales_journal', 'serializer' => 'thelia.fec', '--start' => '2026-02-01', '--end' => '2026-02-28']);

        $tester->assertCommandIsSuccessful();
        self::assertMatchesRegularExpression('/[1-9]\d* pieces?/', $tester->getDisplay());
        self::assertSame(1, preg_match('/(\S+\.txt)/', $tester->getDisplay(), $file));
        self::assertStringStartsWith(implode("\t", self::FEC_FIELDS)."\r\n", (string) file_get_contents($file[1]));
    }

    public function testTheJobOfTheJournalKeepsItsReportForTheScreenOfTheJob(): void
    {
        $this->chart('411000', '708500', '20:706200:445720');
        $this->invoicedOrder('2026-02-10', [[100.0, 1, 20.0]]);
        $export = ExportQuery::create()->findOneByRef('thelia.export.sales_journal') ?? self::fail('The sales journal is not in the catalogue.');

        $job = $this->getService(ExportJobLauncher::class)->launch(
            $export,
            'thelia.fec',
            language: Lang::getDefaultLanguage(),
            rangeDate: ['start' => new \DateTime('2026-02-01 00:00:00'), 'end' => new \DateTime('2026-02-28 23:59:59')],
        );
        $job->reload();
        ExportStorage::discard((string) $job->getFilePath());

        self::assertSame(JobStatus::DONE, $job->getJobStatus(), (string) $job->getError());
        $report = $job->getExportReport() ?? self::fail('The job kept no report.');
        self::assertMatchesRegularExpression('/[1-9]\d* pieces?, debit /', implode("\n", $report->lines()));
        // The warning of a shop without credit note module, or the count of a shop that has it.
        self::assertStringContainsString('credit note', implode("\n", [...$report->lines(), ...$report->warnings()]));
    }

    public function testAJournalWithMoreWarningsThanTheReportKeepsEndsDoneAndSaysHowManyAreLeftOut(): void
    {
        $this->chart('411000', '708500', '20:706200:445720,5.5:706055:445705');
        $orders = [];

        for ($i = 0; $i < ExportReport::MAX_WARNINGS + 30; ++$i) {
            $orders[] = $this->invoicedOrder('2026-02-13', [[100.0, 1, 20.0], [10.0, 3, 0.55]], discount: 15.0);
        }

        ConfigQuery::write('last_unweighted_discount_tax_order_id', (string) end($orders)->getId());
        $export = ExportQuery::create()->findOneByRef('thelia.export.sales_journal') ?? self::fail('The sales journal is not in the catalogue.');
        $job = $this->getService(ExportJobLauncher::class)->launch(
            $export,
            'thelia.fec',
            language: LangQuery::create()->findOneByLocale('en_US'),
            rangeDate: ['start' => new \DateTime('2026-02-01 00:00:00'), 'end' => new \DateTime('2026-02-28 23:59:59')],
        );
        $job->reload();
        $file = (string) $job->getFilePath();
        $kept = is_file($file);
        ExportStorage::discard($file);

        self::assertSame(JobStatus::DONE, $job->getJobStatus(), (string) $job->getError());
        self::assertTrue($kept, 'The file of the journal is kept.');
        $warnings = ($job->getExportReport() ?? self::fail('The job kept no report.'))->warnings();
        self::assertLessThanOrEqual(ExportReport::MAX_WARNINGS + 1, \count($warnings));
        self::assertStringContainsString('more warnings are not listed.', implode("\n", $warnings));
        self::assertMatchesRegularExpression('/^\d+ more warnings are not listed\.$/', end($warnings));
    }

    public function testTheJobOfAnExportThatReportsNothingKeepsNoReport(): void
    {
        $this->invoicedOrder('2026-02-10', [[100.0, 1, 20.0]]);
        $export = ExportQuery::create()->findOneByRef('thelia.export.orders') ?? self::fail('The order export is not in the catalogue.');

        $job = $this->getService(ExportJobLauncher::class)->launch($export, 'thelia.csv', language: Lang::getDefaultLanguage());
        $job->reload();
        ExportStorage::discard((string) $job->getFilePath());

        self::assertSame(JobStatus::DONE, $job->getJobStatus(), (string) $job->getError());
        self::assertNull($job->getReport());
        self::assertNull($job->getExportReport());
    }

    /**
     * The module row of the shop when the module is installed, otherwise a row for the test.
     */
    private function activateTheCreditNoteModule(): void
    {
        $connection = Propel::getConnection('TheliaMain');

        if (null !== ModuleQuery::create()->findOneByCode('CreditNote')) {
            $connection->exec("UPDATE `module` SET `activate` = 1 WHERE `code` = 'CreditNote'");

            return;
        }

        $connection->exec("INSERT INTO `module` (`code`, `version`, `type`, `activate`, `position`, `full_namespace`, `created_at`, `updated_at`) VALUES ('CreditNote', '5.1.0', 1, 1, 999, 'CreditNote\\\\CreditNote', NOW(), NOW())");
    }

    /**
     * Renamed on its own connection: a DDL statement would end the transaction of the test.
     * Null when the module is not installed, its tables are not there.
     */
    private function hideATableOfTheCreditNoteModule(): ?\PDO
    {
        $main = Propel::getConnection('TheliaMain');

        if (0 === (int) $main->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'credit_note_address'")->fetchColumn()) {
            return null;
        }

        $configuration = Propel::getServiceContainer()->getConnectionManager('TheliaMain')->getConfiguration();
        $other = new \PDO($configuration['dsn'], $configuration['user'] ?? null, $configuration['password'] ?? null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $other->exec('RENAME TABLE `credit_note_address` TO `hidden_credit_note_address`');

        return $other;
    }

    private function chart(string $customerAccount, string $shippingAccount, string $rateAccounts): void
    {
        ConfigQuery::write(AccountingChart::CUSTOMER_ACCOUNT_KEY, $customerAccount);
        ConfigQuery::write(AccountingChart::SHIPPING_ACCOUNT_KEY, $shippingAccount);
        ConfigQuery::write(AccountingChart::RATE_ACCOUNTS_KEY, $rateAccounts);
    }

    /**
     * @param list<array{float, int, float}> $lines unit price, quantity, unit tax
     */
    private function invoicedOrder(string $invoiceDate, array $lines, float $postage = 0.0, float $postageTax = 0.0, float $discount = 0.0): Order
    {
        $order = $this->factory->order(null, ['postage' => $postage, 'postageTax' => $postageTax, 'statusCode' => OrderStatus::CODE_PAID]);
        $order
            ->setCurrencyId((int) CurrencyQuery::create()->findOneByByDefault(1)->getId())
            ->setInvoiceRef('T172-'.$order->getId())
            ->setInvoiceDate(new \DateTime($invoiceDate.' 10:00:00'))
            ->setDiscount((string) $discount)
            ->save();

        foreach ($lines as [$unitPrice, $quantity, $unitTax]) {
            $line = (new OrderProduct())
                ->setOrderId($order->getId())
                ->setProductRef('REF-'.uniqid())
                ->setProductSaleElementsRef('PSE-'.uniqid())
                ->setProductSaleElementsId(0)
                ->setTitle('Line')
                ->setQuantity($quantity)
                ->setPrice((string) $unitPrice)
                ->setPromoPrice((string) $unitPrice)
                ->setWasNew(0)
                ->setWasInPromo(0);
            $line->save();
            (new OrderProductTax())->setOrderProductId($line->getId())->setTitle('VAT')->setAmount((string) $unitTax)->setPromoAmount((string) $unitTax)->save();
        }

        return $order;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(SalesJournalExport|TaxSummaryExport $export, string $month, ?string $locale = null): array
    {
        $export->setLang(null !== $locale ? LangQuery::create()->findOneByLocale($locale) : Lang::getDefaultLanguage());
        $start = new \DateTime($month.'-01 00:00:00');
        $export->setRangeDate(['start' => $start, 'end' => (clone $start)->modify('last day of this month 23:59:59')]);

        $rows = [];

        foreach ($export as $row) {
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * The statements the database received while the callable ran.
     */
    private function queriesOf(callable $run): int
    {
        $questions = static fn (): int => (int) Propel::getConnection('TheliaMain')->query("SHOW SESSION STATUS LIKE 'Questions'")->fetchColumn(1);
        $before = $questions();
        $run();

        return $questions() - $before;
    }

    /**
     * The rows of these orders: the test database may hold other invoices of the period.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<Order>                $orders
     *
     * @return list<array<string, mixed>>
     */
    private function mine(array $rows, array $orders): array
    {
        $refs = array_map(static fn (Order $order): string => (string) $order->getInvoiceRef(), $orders);

        return array_values(array_filter($rows, static fn (array $row): bool => \in_array($row['PieceRef'], $refs, true)));
    }

    /**
     * @param iterable<array<string, mixed>> $rows
     */
    private function sum(iterable $rows, string $column): int
    {
        $cents = 0;

        foreach ($rows as $row) {
            $cents += (int) round((float) $row[$column] * 100);
        }

        return $cents;
    }
}
