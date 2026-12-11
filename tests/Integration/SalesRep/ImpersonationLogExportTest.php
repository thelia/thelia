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

namespace Thelia\Tests\Integration\SalesRep;

use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\DataTransfer\Export\FilterableExportInterface;
use Thelia\Domain\DataTransfer\Export\ResourceRestrictedExportInterface;
use Thelia\Domain\DataTransfer\Export\Type\ImpersonationLogExport;
use Thelia\Domain\DataTransfer\Job\ExportJobLauncher;
use Thelia\Domain\DataTransfer\Job\JobStatus;
use Thelia\Model\Admin;
use Thelia\Model\Customer;
use Thelia\Model\ExportQuery;
use Thelia\Model\ImpersonationLog;
use Thelia\Model\Lang;
use Thelia\Model\LangQuery;
use Thelia\Test\ActionIntegrationTestCase;

final class ImpersonationLogExportTest extends ActionIntegrationTestCase
{
    private Admin $rep;

    private Admin $otherRep;

    private Customer $alice;

    private Customer $bob;

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->rep = $this->factory->admin();
        $this->otherRep = $this->factory->admin();
        $this->alice = $this->factory->customer($this->factory->customerTitle(), ['firstname' => 'Alice', 'lastname' => 'Logged']);
        $this->bob = $this->factory->customer($this->factory->customerTitle(), ['firstname' => '=HYPERLINK("x")', 'lastname' => 'Bobby']);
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

    public function testTheExportIsRegisteredAndAsksForTheImpersonationLogResource(): void
    {
        $declared = (string) file_get_contents(THELIA_LIB.'Config/Resources/export.xml');

        self::assertStringContainsString('id="thelia.export.impersonation_log" class="Thelia\\Domain\\DataTransfer\\Export\\Type\\ImpersonationLogExport"', $declared);
        self::assertInstanceOf(ResourceRestrictedExportInterface::class, new ImpersonationLogExport());
        self::assertInstanceOf(FilterableExportInterface::class, new ImpersonationLogExport());
        self::assertSame(AdminResources::CUSTOMER_IMPERSONATION_LOG, (new ImpersonationLogExport())->requiredResource());
    }

    public function testARowCarriesTheLogAndTheCustomerResolvedWhenExported(): void
    {
        $log = $this->log($this->rep, $this->alice, '2026-03-10 09:00:00', 'resumed', 3);
        $log->setEndedAt(new \DateTimeImmutable('2026-03-10 09:30:00'))->setIpAddress('203.0.113.7')->save();

        $rows = $this->rowsOf([ImpersonationLogExport::FILTER_ADMIN => (string) $this->rep->getId()]);

        self::assertCount(1, $rows);
        self::assertSame('2026-03-10 09:00:00', $rows[0]['started_at']);
        self::assertSame('2026-03-10 09:30:00', $rows[0]['ended_at']);
        self::assertSame('resumed', $rows[0]['end_reason']);
        self::assertSame($this->rep->getLogin(), $rows[0]['admin_login']);
        self::assertSame((string) $this->rep->getId(), $rows[0]['admin_id']);
        self::assertSame($this->alice->getRef(), $rows[0]['customer_ref']);
        self::assertSame('Alice Logged', $rows[0]['customer_name']);
        self::assertSame((string) $this->alice->getId(), $rows[0]['customer_id']);
        self::assertSame('203.0.113.7', $rows[0]['ip_address']);
        self::assertSame('3', $rows[0]['orders_count']);
    }

    public function testACustomerNameThatLooksLikeAFormulaIsNeutralizedAndAnErasedCustomerLeavesTheNameEmpty(): void
    {
        $this->log($this->rep, $this->bob, '2026-03-10 09:00:00');
        $this->log($this->rep, $this->alice, '2026-03-11 09:00:00')->setCustomerId(2147000000)->save();

        $rows = $this->rowsOf([ImpersonationLogExport::FILTER_ADMIN => (string) $this->rep->getId()]);

        self::assertCount(2, $rows);
        self::assertStringStartsNotWith('=', $rows[0]['customer_name']);
        self::assertSame('', $rows[1]['customer_name']);
        self::assertSame('', $rows[1]['customer_ref']);
    }

    public function testTheFiltersOfTheScreenBoundTheRows(): void
    {
        $this->log($this->rep, $this->alice, '2026-03-01 10:00:00');
        $this->log($this->rep, $this->bob, '2026-03-15 10:00:00');
        $this->log($this->otherRep, $this->alice, '2026-03-20 23:59:59');

        $byAdmin = $this->rowsOf([ImpersonationLogExport::FILTER_ADMIN => (string) $this->rep->getId()]);
        self::assertSame(['2026-03-01 10:00:00', '2026-03-15 10:00:00'], array_column($byAdmin, 'started_at'));

        $byCustomer = $this->rowsOf([ImpersonationLogExport::FILTER_CUSTOMER => (string) $this->alice->getId()]);
        self::assertSame([(string) $this->rep->getId(), (string) $this->otherRep->getId()], array_column($byCustomer, 'admin_id'));

        $byPeriod = $this->rowsOf([
            ImpersonationLogExport::FILTER_ADMIN => (string) $this->rep->getId(),
            ImpersonationLogExport::FILTER_FROM => '2026-03-10',
            ImpersonationLogExport::FILTER_TO => '2026-03-15',
        ]);
        self::assertSame(['2026-03-15 10:00:00'], array_column($byPeriod, 'started_at'), 'The last day of the period is included.');

        $lastDay = $this->rowsOf([ImpersonationLogExport::FILTER_ADMIN => (string) $this->otherRep->getId(), ImpersonationLogExport::FILTER_TO => '2026-03-20']);
        self::assertCount(1, $lastDay);

        $unreadable = $this->rowsOf([ImpersonationLogExport::FILTER_ADMIN => (string) $this->rep->getId(), ImpersonationLogExport::FILTER_FROM => 'yesterday']);
        self::assertCount(2, $unreadable, 'A date that cannot be read is left out.');
    }

    public function testASalesRepExportsTheirOwnImpersonationsOnlyWhateverTheFiltersAsk(): void
    {
        $this->log($this->rep, $this->alice, '2026-03-10 09:00:00');
        $this->log($this->otherRep, $this->bob, '2026-03-11 09:00:00');
        $this->rep->setIsSalesRep(1)->save();

        $export = new ImpersonationLogExport();
        $export->setLang(Lang::getDefaultLanguage());
        $export->restrictToPortfolioOf((int) $this->rep->getId());
        $export->filterWith([ImpersonationLogExport::FILTER_ADMIN => (string) $this->otherRep->getId()]);
        self::assertSame([], $this->drain($export), 'The line of another administrator is not theirs to read.');

        $export = new ImpersonationLogExport();
        $export->setLang(Lang::getDefaultLanguage());
        $export->restrictToPortfolioOf((int) $this->rep->getId());
        $rows = $this->drain($export);
        self::assertSame([(string) $this->rep->getId()], array_values(array_unique(array_column($rows, 'admin_id'))));
    }

    public function testAnAdministratorWhoIsNotARepExportsEveryLine(): void
    {
        $this->log($this->rep, $this->alice, '2026-03-10 09:00:00');
        $this->log($this->otherRep, $this->bob, '2026-03-11 09:00:00');

        $export = new ImpersonationLogExport();
        $export->setLang(Lang::getDefaultLanguage());
        $export->restrictToPortfolioOf((int) $this->rep->getId());

        $adminIds = array_column($this->drain($export), 'admin_id');
        self::assertContains((string) $this->rep->getId(), $adminIds);
        self::assertContains((string) $this->otherRep->getId(), $adminIds);
    }

    public function testThePeriodOfTheExportFormBoundsTheStart(): void
    {
        $this->log($this->rep, $this->alice, '2026-02-28 23:59:59');
        $this->log($this->rep, $this->alice, '2026-03-31 23:59:59');
        $this->log($this->rep, $this->alice, '2026-04-01 00:00:00');

        $export = new ImpersonationLogExport();
        $export->setLang(Lang::getDefaultLanguage());
        $export->filterWith([ImpersonationLogExport::FILTER_ADMIN => (string) $this->rep->getId()]);
        $export->setRangeDate(['start' => new \DateTime('2026-03-01 00:00:00'), 'end' => new \DateTime('2026-03-31 23:59:59')]);

        self::assertSame(['2026-03-31 23:59:59'], array_column($this->drain($export), 'started_at'));
    }

    public function testALongLogIsReadByBatchesWithoutLosingOrRepeatingARow(): void
    {
        for ($i = 0; $i < 1003; ++$i) {
            $this->log($this->rep, $this->alice, (new \DateTimeImmutable('2026-01-01 00:00:00'))->modify('+'.$i.' minutes')->format('Y-m-d H:i:s'));
        }

        $export = new ImpersonationLogExport();
        $export->setLang(Lang::getDefaultLanguage());
        $export->filterWith([ImpersonationLogExport::FILTER_ADMIN => (string) $this->rep->getId()]);

        $keys = [];
        $starts = [];
        foreach ($export as $key => $row) {
            $keys[] = $key;
            $starts[] = $row['started_at'];
        }

        self::assertSame(range(0, 1002), $keys, 'The rows are numbered one after the other, as the writer expects.');
        self::assertCount(1003, array_unique($starts));
    }

    public function testTheJobRecordsWhoLaunchedTheExportAndKeepsTheFilters(): void
    {
        $this->log($this->rep, $this->alice, '2026-03-10 09:00:00');
        $this->log($this->otherRep, $this->alice, '2026-03-11 09:00:00');

        $job = $this->getService(ExportJobLauncher::class)->launch(
            ExportQuery::create()->findOneByRef('thelia.export.impersonation_log') ?? self::fail('The export is not in the catalogue.'),
            'thelia.csv',
            language: LangQuery::create()->findOneByLocale('en_US'),
            adminId: (int) $this->otherRep->getId(),
            filters: [ImpersonationLogExport::FILTER_ADMIN => (string) $this->rep->getId()],
        );
        $this->files[] = (string) $job->getFilePath();

        self::assertSame(JobStatus::DONE, $job->getJobStatus(), (string) $job->getError());
        self::assertSame((int) $this->otherRep->getId(), $job->getAdminId(), 'The job names the administrator who exported.');
        self::assertSame(['admin_id' => (string) $this->rep->getId()], json_decode((string) $job->getFilters(), true));

        $handle = fopen((string) $job->getFilePath(), 'r');
        $headers = fgetcsv($handle, null, ',', '"', '');
        $lines = [];
        while (false !== ($row = fgetcsv($handle, null, ',', '"', ''))) {
            $lines[] = array_combine($headers, $row);
        }
        fclose($handle);

        self::assertSame(['Started at', 'Ended at', 'End reason', 'Administrator login', 'Administrator id', 'Customer reference', 'Customer name', 'Customer id', 'IP address', 'Orders placed'], $headers);
        self::assertSame([$this->rep->getLogin()], array_column($lines, 'Administrator login'));
    }

    private function log(Admin $admin, Customer $customer, string $startedAt, ?string $endReason = null, int $orders = 0): ImpersonationLog
    {
        $log = (new ImpersonationLog())
            ->setAdminId($admin->getId())
            ->setAdminLogin($admin->getLogin())
            ->setCustomerId($customer->getId())
            ->setTokenFingerprint(hash('sha256', uniqid('', true)))
            ->setStartedAt(new \DateTimeImmutable($startedAt))
            ->setEndReason($endReason)
            ->setOrdersCount($orders);
        $log->save();

        return $log;
    }

    /**
     * @param array<string, scalar> $filters
     *
     * @return list<array<string, string>>
     */
    private function rowsOf(array $filters): array
    {
        $export = new ImpersonationLogExport();
        $export->setLang(Lang::getDefaultLanguage());
        $export->filterWith($filters);

        return $this->drain($export);
    }

    /**
     * @return list<array<string, string>> the rows as written: neutralized, then named
     */
    private function drain(ImpersonationLogExport $export): array
    {
        $rows = [];
        foreach ($export as $row) {
            $rows[] = array_map(static fn (mixed $value): string => (string) $value, $export->beforeSerialize($row));
        }

        return $rows;
    }
}
