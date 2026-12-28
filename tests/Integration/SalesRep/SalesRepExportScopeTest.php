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

use Thelia\Core\Serializer\SerializerManager;
use Thelia\Domain\Accounting\AccountingChart;
use Thelia\Domain\DataTransfer\Exception\JobRefusedException;
use Thelia\Domain\DataTransfer\Export\AbstractExport;
use Thelia\Domain\DataTransfer\Export\Type\DuePaymentsExport;
use Thelia\Domain\DataTransfer\Export\Type\MarginByCategoryExport;
use Thelia\Domain\DataTransfer\Export\Type\MarginByProductExport;
use Thelia\Domain\DataTransfer\Export\Type\MarginBySupplierExport;
use Thelia\Domain\DataTransfer\Export\Type\SalesByProductExport;
use Thelia\Domain\DataTransfer\Export\Type\SalesJournalExport;
use Thelia\Domain\DataTransfer\Export\Type\TaxSummaryExport;
use Thelia\Domain\DataTransfer\ExportHandler;
use Thelia\Domain\DataTransfer\Job\ExportJobLauncher;
use Thelia\Domain\DataTransfer\Job\JobStatus;
use Thelia\Domain\Sales\Service\SalesRepPortfolioService;
use Thelia\Model\Admin;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Customer;
use Thelia\Model\ExportQuery;
use Thelia\Model\Lang;
use Thelia\Model\LangQuery;
use Thelia\Model\Newsletter;
use Thelia\Model\Order;
use Thelia\Model\OrderProductTax;
use Thelia\Model\OrderStatus;
use Thelia\Test\ActionIntegrationTestCase;

/**
 * The exports of customers and orders, the sales journal and the due payments, run for a sales
 * representative, hold the customers of its portfolio and their orders only; run for an
 * administrator not marked, or for none (the console, a scheduled report), they hold everything.
 */
final class SalesRepExportScopeTest extends ActionIntegrationTestCase
{
    private Admin $rep;

    private Admin $plainAdmin;

    private Customer $mine;

    private Customer $theirs;

    private Order $myOrder;

    private Order $theirOrder;

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->rep = $this->factory->admin();
        $this->rep->setIsSalesRep(1)->save();
        $this->plainAdmin = $this->factory->admin();

        $this->mine = $this->factory->customer($this->factory->customerTitle());
        $this->theirs = $this->factory->customer($this->factory->customerTitle());
        $this->getService(SalesRepPortfolioService::class)->assignCustomers((int) $this->rep->getId(), [(int) $this->mine->getId()]);

        $this->myOrder = $this->invoicedOrder($this->mine, 'MINE');
        $this->theirOrder = $this->invoicedOrder($this->theirs, 'THEIRS');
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

    public function testTheCustomerExportOfARepresentativeListsItsPortfolioOnly(): void
    {
        $rows = $this->handlerRows('thelia.export.complete', (int) $this->rep->getId());

        self::assertSame([$this->mine->getRef()], $this->only($rows, 'ref', [$this->mine, $this->theirs]));
        self::assertNotContains($this->theirs->getRef(), array_column($rows, 'ref'));
    }

    public function testTheCustomerExportRunForNoRepresentativeListsEveryCustomer(): void
    {
        foreach ([null, (int) $this->plainAdmin->getId()] as $adminId) {
            self::assertEqualsCanonicalizing([$this->mine->getRef(), $this->theirs->getRef()], $this->only($this->handlerRows('thelia.export.complete', $adminId), 'ref', [$this->mine, $this->theirs]));
        }
    }

    /**
     * A subscriber is not tied to a customer: the representative gets the addresses of its
     * portfolio only, anyone else every subscriber, customer or not.
     */
    public function testTheMailingExportOfARepresentativeListsTheSubscribersOfItsPortfolioOnly(): void
    {
        $this->subscribe((string) $this->mine->getEmail());
        $this->subscribe((string) $this->theirs->getEmail());
        $stranger = 'not-a-customer-'.uniqid('', true).'@example.com';
        $this->subscribe($stranger);
        $subscribers = [(string) $this->mine->getEmail(), (string) $this->theirs->getEmail(), $stranger];

        self::assertSame([(string) $this->mine->getEmail()], array_values(array_intersect(array_column($this->handlerRows('thelia.export.mailing', (int) $this->rep->getId()), 'Email'), $subscribers)));

        foreach ([null, (int) $this->plainAdmin->getId()] as $adminId) {
            self::assertEqualsCanonicalizing($subscribers, array_values(array_intersect(array_column($this->handlerRows('thelia.export.mailing', $adminId), 'Email'), $subscribers)));
        }
    }

    public function testTheOrderExportsOfARepresentativeListTheOrdersOfItsPortfolioOnly(): void
    {
        $adminId = (int) $this->rep->getId();

        self::assertSame([$this->myOrder->getRef()], array_values(array_intersect(array_column($this->handlerRows('thelia.export.orders', $adminId), 'ref'), $this->orderRefs())));
        self::assertSame(['MINE'], array_values(array_intersect(array_column($this->handlerRows('thelia.export.order_lines', $adminId), 'product_ref'), ['MINE', 'THEIRS'])));
    }

    public function testTheOrderExportRunForNoRepresentativeListsEveryOrder(): void
    {
        foreach ([null, (int) $this->plainAdmin->getId()] as $adminId) {
            self::assertEqualsCanonicalizing($this->orderRefs(), array_values(array_intersect(array_column($this->handlerRows('thelia.export.orders', $adminId), 'ref'), $this->orderRefs())));
        }
    }

    public function testTheJobOfARepresentativeIsScopedByTheAdministratorTheRowNames(): void
    {
        $job = $this->getService(ExportJobLauncher::class)->launch(
            ExportQuery::create()->findOneByRef('thelia.export.orders'),
            'thelia.csv',
            language: LangQuery::create()->findOneByLocale('en_US'),
            adminId: (int) $this->rep->getId(),
        );
        $this->files[] = (string) $job->getFilePath();

        self::assertSame(JobStatus::DONE, $job->getJobStatus(), (string) $job->getError());
        self::assertSame([$this->myOrder->getRef()], array_values(array_intersect(array_column($this->csvOf((string) $job->getFilePath()), 'ref'), $this->orderRefs())));
    }

    /**
     * The funnel counts the carts of the whole shop, most of them anonymous: no portfolio narrows it.
     */
    public function testTheConversionFunnelIsRefusedToARepresentativeOnly(): void
    {
        self::assertNotEmpty($this->handlerRows('thelia.export.conversion_funnel', null), 'Run for no representative.');

        $this->expectException(JobRefusedException::class);

        $this->handlerRows('thelia.export.conversion_funnel', (int) $this->rep->getId());
    }

    /**
     * The shop declares its VAT as a whole: a representative gets no figure of it, everyone else the invoices of all.
     */
    public function testTheVatByCountryIsRefusedToARepresentativeOnly(): void
    {
        foreach ([null, (int) $this->plainAdmin->getId()] as $adminId) {
            self::assertNotEmpty($this->handlerRows('thelia.export.vat_by_country', $adminId));
        }

        $this->expectException(JobRefusedException::class);

        $this->handlerRows('thelia.export.vat_by_country', (int) $this->rep->getId());
    }

    /**
     * A back office job always names its administrator: one who is not marked keeps the funnel.
     */
    public function testTheConversionFunnelJobOfAnAdministratorNotMarkedIsRun(): void
    {
        $job = $this->getService(ExportJobLauncher::class)->launch(
            ExportQuery::create()->findOneByRef('thelia.export.conversion_funnel'),
            'thelia.csv',
            language: LangQuery::create()->findOneByLocale('en_US'),
            adminId: (int) $this->plainAdmin->getId(),
        );
        $this->files[] = (string) $job->getFilePath();

        self::assertSame(JobStatus::DONE, $job->getJobStatus(), (string) $job->getError());
        self::assertNotEmpty($this->handlerRows('thelia.export.conversion_funnel', (int) $this->plainAdmin->getId()));
    }

    public function testASalesReportExportOfARepresentativeCountsItsPortfolioOnly(): void
    {
        $export = new SalesByProductExport();
        $export->setLang(LangQuery::create()->findOneByLocale('en_US'));

        $export->restrictToPortfolioOf((int) $this->rep->getId());
        self::assertSame(['MINE'], array_values(array_intersect(array_column($this->rowsOf($export), 'reference'), ['MINE', 'THEIRS'])));
    }

    public function testTheMarginExportsOfARepresentativeCountItsPortfolioOnly(): void
    {
        $revenueFor = static function (MarginByProductExport|MarginByCategoryExport|MarginBySupplierExport $export, ?int $adminId): float {
            $export->restrictToPortfolioOf($adminId);
            $rows = (new \ReflectionMethod($export, 'getData'))->invoke($export);

            return (float) end($rows)['revenue_without_cost'];
        };

        foreach ([MarginByProductExport::class, MarginByCategoryExport::class, MarginBySupplierExport::class] as $class) {
            // The same export run for one then for the other: the rows kept for the summary never serve another portfolio.
            $export = new $class();
            $export->setLang(Lang::getDefaultLanguage());
            $export->setRangeDate(['start' => new \DateTime('2026-02-01 00:00:00'), 'end' => new \DateTime('2026-02-28 23:59:59')]);

            self::assertSame(200.0, $revenueFor($export, null), $class);
            self::assertSame(100.0, $revenueFor($export, (int) $this->rep->getId()), $class);
            self::assertSame(200.0, $revenueFor($export, (int) $this->plainAdmin->getId()), $class);
        }
    }

    public function testTheSalesJournalAndTheTaxSummaryOfARepresentativeBookItsPortfolioOnly(): void
    {
        $this->chart();
        $mine = (string) $this->myOrder->getInvoiceRef();
        $theirs = (string) $this->theirOrder->getInvoiceRef();

        $journal = new SalesJournalExport();
        $journal->restrictToPortfolioOf((int) $this->rep->getId());
        self::assertSame([$mine], array_values(array_intersect(array_unique(array_column($this->rowsOf($journal), 'PieceRef')), [$mine, $theirs])));

        $summary = new TaxSummaryExport();
        $summary->restrictToPortfolioOf((int) $this->rep->getId());
        $unscoped = new TaxSummaryExport();

        self::assertSame(1, (int) $summary->summarize()[2]->value);
        self::assertSame(2, (int) $unscoped->summarize()[2]->value);
    }

    public function testTheSalesJournalRunForNoRepresentativeBooksEveryInvoice(): void
    {
        $this->chart();
        $refs = [(string) $this->myOrder->getInvoiceRef(), (string) $this->theirOrder->getInvoiceRef()];

        foreach ([null, (int) $this->plainAdmin->getId()] as $adminId) {
            $journal = new SalesJournalExport();
            $journal->restrictToPortfolioOf($adminId);

            self::assertEqualsCanonicalizing($refs, array_values(array_intersect(array_unique(array_column($this->rowsOf($journal), 'PieceRef')), $refs)));
        }
    }

    public function testTheDuePaymentsExportOfARepresentativeListsTheOrdersOfItsPortfolioOnly(): void
    {
        $this->myOrder->setOutstanding(1)->save();
        $this->theirOrder->setOutstanding(1)->save();

        $scoped = new DuePaymentsExport();
        $scoped->restrictToPortfolioOf((int) $this->rep->getId());
        $all = new DuePaymentsExport();
        $plain = new DuePaymentsExport();
        $plain->restrictToPortfolioOf((int) $this->plainAdmin->getId());

        self::assertSame([$this->myOrder->getRef()], array_values(array_intersect(array_column($this->rowsOf($scoped), 'order_ref'), $this->orderRefs())));
        self::assertEqualsCanonicalizing($this->orderRefs(), array_values(array_intersect(array_column($this->rowsOf($all), 'order_ref'), $this->orderRefs())));
        self::assertEqualsCanonicalizing($this->orderRefs(), array_values(array_intersect(array_column($this->rowsOf($plain), 'order_ref'), $this->orderRefs())));
    }

    private function subscribe(string $email): void
    {
        (new Newsletter())
            ->setEmail($email)
            ->setFirstname('John')
            ->setLastname('Doe')
            ->setLocale('en_US')
            ->setUnsubscribed(false)
            ->save();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rowsOf(AbstractExport $export): array
    {
        $export->setLang(Lang::getDefaultLanguage());
        $export->setRangeDate(['start' => new \DateTime('2026-02-01 00:00:00'), 'end' => new \DateTime('2026-02-28 23:59:59')]);
        $rows = [];

        foreach ($export as $row) {
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @return list<array<string, string>>
     */
    private function handlerRows(string $ref, ?int $portfolioOfAdminId): array
    {
        $event = $this->getService(ExportHandler::class)->export(
            ExportQuery::create()->findOneByRef($ref) ?? self::fail("The export $ref is not in the catalogue."),
            $this->getService(SerializerManager::class)->get('thelia.csv'),
            null,
            LangQuery::create()->findOneByLocale('en_US'),
            portfolioOfAdminId: $portfolioOfAdminId,
        );
        $this->files[] = $event->getFilePath();

        return $this->csvOf($event->getFilePath());
    }

    /**
     * @return list<array<string, string>>
     */
    private function csvOf(string $file): array
    {
        $handle = fopen($file, 'r');
        $headers = fgetcsv($handle, null, ',', '"', '');
        $rows = [];

        while (false !== ($row = fgetcsv($handle, null, ',', '"', ''))) {
            $rows[] = array_combine($headers, $row);
        }

        fclose($handle);

        return $rows;
    }

    /**
     * The values of a column that belong to the given customers: the test database may hold other rows.
     *
     * @param list<array<string, string>> $rows
     * @param list<Customer>              $customers
     *
     * @return list<string>
     */
    private function only(array $rows, string $column, array $customers): array
    {
        $refs = array_map(static fn (Customer $customer): string => (string) $customer->getRef(), $customers);

        return array_values(array_intersect(array_column($rows, $column), $refs));
    }

    /**
     * @return list<string>
     */
    private function orderRefs(): array
    {
        return [(string) $this->myOrder->getRef(), (string) $this->theirOrder->getRef()];
    }

    private function chart(): void
    {
        ConfigQuery::write(AccountingChart::CUSTOMER_ACCOUNT_KEY, '411000');
        ConfigQuery::write(AccountingChart::SHIPPING_ACCOUNT_KEY, '708500');
        ConfigQuery::write(AccountingChart::RATE_ACCOUNTS_KEY, '20:706200:445720');
    }

    private function invoicedOrder(Customer $customer, string $productRef): Order
    {
        $order = $this->factory->order($customer, ['statusCode' => OrderStatus::CODE_PAID]);
        $order
            ->setInvoiceRef('SR-'.$order->getId())
            ->setInvoiceDate(new \DateTime('2026-02-10 10:00:00'))
            ->setCreatedAt(new \DateTime('2026-02-10 09:00:00'))
            ->save();
        $line = $this->factory->orderProduct($order, ['productRef' => $productRef, 'title' => $productRef, 'price' => '100.000000', 'promoPrice' => '100.000000']);
        (new OrderProductTax())->setOrderProductId($line->getId())->setTitle('VAT')->setAmount('20')->setPromoAmount('20')->save();

        return $order;
    }
}
