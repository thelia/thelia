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

use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Company\CompanyFacade;
use Thelia\Domain\Company\DTO\CompanyData;
use Thelia\Domain\DataTransfer\Export\FilterableExportInterface;
use Thelia\Domain\DataTransfer\Export\ResourceRestrictedExportInterface;
use Thelia\Domain\DataTransfer\Export\Type\DuePaymentsExport;
use Thelia\Domain\DataTransfer\Job\ExportJobLauncher;
use Thelia\Domain\DataTransfer\Job\JobStatus;
use Thelia\Model\ExportQuery;
use Thelia\Model\LangQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderSettlement;
use Thelia\Tests\Integration\Credit\CreditTestCase;

final class DuePaymentsExportTest extends CreditTestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        parent::tearDown();
    }

    public function testTheExportIsRegisteredAndAsksForTheCreditResource(): void
    {
        $declared = (string) file_get_contents(THELIA_LIB.'Config/Resources/export.xml');

        self::assertStringContainsString('id="thelia.export.due_payments" class="Thelia\\Domain\\DataTransfer\\Export\\Type\\DuePaymentsExport" category_id="thelia.export.orders"', $declared, 'The export is registered like the others.');
        self::assertInstanceOf(ResourceRestrictedExportInterface::class, new DuePaymentsExport());
        self::assertSame(AdminResources::CUSTOMER_CREDIT, (new DuePaymentsExport())->requiredResource());
    }

    public function testAnOrderStillDueIsOneRowWithItsExactAmounts(): void
    {
        $customer = $this->fixtures->customer($this->fixtures->customerTitle(), ['firstname' => '=HYPERLINK("x")', 'lastname' => 'Payer']);
        $order = $this->orderOf($customer, '800.12');
        $order->setDueDate(new \DateTimeImmutable('2026-03-01'))->save($this->getPropelConnection());
        (new OrderSettlement())
            ->setOrderId((int) $order->getId())->setAmount('300')->setCurrencyId((int) $order->getCurrencyId())
            ->setPaidAt(new \DateTimeImmutable('2026-06-01'))->setMethod('transfer')->setAdminId(1)->setAdminLogin('admin')
            ->save($this->getPropelConnection());
        $settled = $this->orderOf($customer, '50');
        (new OrderSettlement())
            ->setOrderId((int) $settled->getId())->setAmount('50')->setCurrencyId((int) $settled->getCurrencyId())
            ->setPaidAt(new \DateTimeImmutable('2026-06-01'))->setMethod('transfer')->setAdminId(1)->setAdminLogin('admin')
            ->save($this->getPropelConnection());

        $export = new DuePaymentsExport();
        $export->setLang(LangQuery::create()->findOneByLocale('en_US'));
        $rows = [];
        foreach ($export as $row) {
            if (($row['order_ref'] ?? null) === $order->getRef()) {
                $rows[] = $export->applyOrderAndAliases($export->beforeSerialize($row));
            }
            self::assertNotSame($settled->getRef(), $row['order_ref'] ?? null, 'A settled order is not due.');
        }

        self::assertCount(1, $rows);
        self::assertSame('2026-03-01', $rows[0]['due_date']);
        self::assertSame('800.12', $rows[0]['total']);
        self::assertSame('300.00', $rows[0]['settled']);
        self::assertSame('500.12', $rows[0]['balance']);
        self::assertSame('500.12', $rows[0]['remaining_default_currency']);
        self::assertStringStartsNotWith('=', (string) $rows[0]['customer'], 'A name that looks like a formula is neutralized.');
        self::assertGreaterThan(0, $rows[0]['days_overdue']);
    }

    /**
     * @return array{Order, Order, Order, \Thelia\Model\Customer, \Thelia\Model\Customer, \Thelia\Model\Company} an old order of the first customer, an order of the second placed for a company, a recent order of the second
     */
    private function ordersOfTwoCustomers(): array
    {
        $first = $this->fixtures->customer($this->fixtures->customerTitle());
        $second = $this->fixtures->customer($this->fixtures->customerTitle());
        $company = $this->getService(CompanyFacade::class)->create(new CompanyData(name: 'Export Trading'));

        $old = $this->orderOf($first, '100.50');
        $old->setDueDate(new \DateTimeImmutable('-100 days'))->save($this->getPropelConnection());
        $forCompany = $this->orderOf($second, '200');
        $forCompany->setDueDate(new \DateTimeImmutable('-40 days'))->setCompanyId($company->getId())->save($this->getPropelConnection());
        $recent = $this->orderOf($second, '300.25');
        $recent->setDueDate(new \DateTimeImmutable('-3 days'))->save($this->getPropelConnection());

        return [$old, $forCompany, $recent, $first, $second, $company];
    }

    /**
     * @param array<string, scalar>|null $filters
     *
     * @return array<string, array<string, string>> the lines of the file by order reference
     */
    private function runWith(?array $filters): array
    {
        $export = ExportQuery::create()->filterByHandleClass(DuePaymentsExport::class)->findOne() ?? self::fail('The due payments export is not registered.');
        $job = $this->getService(ExportJobLauncher::class)->launch($export, 'thelia.csv', language: LangQuery::create()->findOneByLocale('en_US'), filters: $filters);
        $this->files[] = (string) $job->getFilePath();
        self::assertSame(JobStatus::DONE, $job->getJobStatus(), (string) $job->getError());

        $handle = fopen((string) $job->getFilePath(), 'r');
        $headers = fgetcsv($handle, null, ',', '"', '');
        $rows = [];
        while (false !== ($row = fgetcsv($handle, null, ',', '"', ''))) {
            $line = array_combine($headers, $row);
            $rows[$line['order_ref']] = $line;
        }
        fclose($handle);

        return $rows;
    }

    public function testTheExportTakesTheFiltersOfTheScreen(): void
    {
        self::assertInstanceOf(FilterableExportInterface::class, new DuePaymentsExport());
    }

    public function testTheExportLaunchedWithTheFiltersOfTheScreenListsTheOrdersTheScreenLists(): void
    {
        [$old, $forCompany, $recent, $first, $second, $company] = $this->ordersOfTwoCustomers();
        $mine = [$old->getRef(), $forCompany->getRef(), $recent->getRef()];

        $all = $this->runWith(null);
        self::assertEqualsCanonicalizing($mine, array_values(array_intersect(array_keys($all), $mine)), 'Without a filter the export lists every order still due.');

        $byCustomer = $this->runWith([DuePaymentsExport::FILTER_CUSTOMER => $second->getId()]);
        self::assertEqualsCanonicalizing([$forCompany->getRef(), $recent->getRef()], array_keys($byCustomer), 'The customer filter.');
        self::assertSame('200.00', $byCustomer[$forCompany->getRef()]['total']);
        self::assertSame('200.00', $byCustomer[$forCompany->getRef()]['balance']);
        self::assertSame((new \DateTimeImmutable('-40 days'))->format('Y-m-d'), $byCustomer[$forCompany->getRef()]['due_date']);
        self::assertSame('300.25', $byCustomer[$recent->getRef()]['total']);

        self::assertSame([$forCompany->getRef()], array_keys($this->runWith([DuePaymentsExport::FILTER_COMPANY => $company->getId()])), 'The company filter keeps the orders placed for the company.');
        self::assertSame([$old->getRef()], array_keys($this->runWith([DuePaymentsExport::FILTER_CUSTOMER => $first->getId(), DuePaymentsExport::FILTER_BRACKET => 'over_90'])));
        self::assertSame([$forCompany->getRef()], array_keys($this->runWith([DuePaymentsExport::FILTER_CUSTOMER => $second->getId(), DuePaymentsExport::FILTER_BRACKET => '31_60'])), 'The bracket narrows the customer.');
        self::assertSame([], $this->runWith([DuePaymentsExport::FILTER_CUSTOMER => $first->getId(), DuePaymentsExport::FILTER_BRACKET => 'not_due']), 'A filter that matches nothing exports nothing, not everything.');
    }

    public function testAFilterTheExportDoesNotUnderstandIsLeftOutAsTheScreenLeavesItOut(): void
    {
        [$old, $forCompany, $recent] = $this->ordersOfTwoCustomers();

        $rows = $this->runWith([DuePaymentsExport::FILTER_BRACKET => 'whenever', DuePaymentsExport::FILTER_CUSTOMER => 'abc', 'unknown' => 'x']);

        self::assertEqualsCanonicalizing([$old->getRef(), $forCompany->getRef(), $recent->getRef()], array_values(array_intersect(array_keys($rows), [$old->getRef(), $forCompany->getRef(), $recent->getRef()])));
    }

    public function testTheFiltersAreKeptOnTheJobOnlyForAnExportThatTakesThem(): void
    {
        $due = ExportQuery::create()->filterByHandleClass(DuePaymentsExport::class)->findOne();
        $other = ExportQuery::create()->findOneByRef('thelia.export.orders');
        $launcher = $this->getService(ExportJobLauncher::class);
        $language = LangQuery::create()->findOneByLocale('en_US');

        $kept = $launcher->launch($due, 'thelia.csv', language: $language, filters: [DuePaymentsExport::FILTER_BRACKET => 'over_90']);
        $this->files[] = (string) $kept->getFilePath();
        $dropped = $launcher->launch($other, 'thelia.csv', language: $language, filters: [DuePaymentsExport::FILTER_BRACKET => 'over_90']);
        $this->files[] = (string) $dropped->getFilePath();

        self::assertSame('{"bracket":"over_90"}', $kept->getFilters());
        self::assertNull($dropped->getFilters());
    }
}
