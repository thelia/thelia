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
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Accounting\AccountingChart;
use Thelia\Domain\DataTransfer\Job\ExportJobLauncher;
use Thelia\Domain\DataTransfer\Job\JobStatus;
use Thelia\Domain\SaleUnit\Access\AdminSaleUnitScope;
use Thelia\Model\Admin;
use Thelia\Model\CartQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\ExportJob;
use Thelia\Model\ExportQuery;
use Thelia\Model\LangQuery;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderReturn;
use Thelia\Model\OrderReturnLine;
use Thelia\Model\OrderReturnStatusQuery;
use Thelia\Model\OrderStatus;
use Thelia\Model\SaleUnit;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;

/**
 * The exports that name orders, count them or total them, run for an administrator restricted to some
 * sale units, hold the orders and the carts of those units only.
 */
final class OrderExportsSaleUnitTest extends IntegrationTestCase
{
    private FixtureFactory $factory;

    private Admin $restricted;

    private Admin $unrestricted;

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->factory = $this->createFixtureFactory();
        ConfigQuery::write(AccountingChart::CUSTOMER_ACCOUNT_KEY, '411000');
        ConfigQuery::write(AccountingChart::SHIPPING_ACCOUNT_KEY, '708500');
        ConfigQuery::write(AccountingChart::RATE_ACCOUNTS_KEY, '20:706200:445720,0:706000');

        // The funnel is measured against what the database already holds in the current period.
        Propel::getConnection()->exec('DELETE FROM cart_item');
        Propel::getConnection()->exec('DELETE FROM cart');
        OrderQuery::create()->filterByCreatedAt(['min' => new \DateTime('today')])->delete($this->getPropelConnection());

        $mine = $this->factory->saleUnit();
        $this->orderOn($mine, 'MINE');
        $this->orderOn($this->factory->saleUnit(), 'THEIRS');
        $this->orderOn(null, 'NATIONAL');

        $this->restricted = $this->admin();
        $this->factory->adminSaleUnit($this->restricted, $mine);
        $this->unrestricted = $this->admin();
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        $this->getService(AdminSaleUnitScope::class)->reset();
        ConfigQuery::resetCache();

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function exportsNamingOrders(): iterable
    {
        yield 'order returns' => ['order_returns'];
        yield 'sales journal' => ['sales_journal'];
    }

    #[DataProvider('exportsNamingOrders')]
    public function testARestrictedAdministratorExportsTheOrdersOfTheirUnitsOnly(string $export): void
    {
        self::assertSame(['MINE'], $this->ordersNamedIn($this->runFor($export, $this->restricted)));
        self::assertSame(['MINE', 'THEIRS', 'NATIONAL'], $this->ordersNamedIn($this->runFor($export, $this->unrestricted)));
    }

    public function testTheTaxSummaryOfARestrictedAdministratorCountsTheirUnitsOnly(): void
    {
        self::assertSame(1, $this->piecesOf($this->runFor('tax_summary', $this->restricted)));
        self::assertSame(3, $this->piecesOf($this->runFor('tax_summary', $this->unrestricted)));
    }

    public function testTheConversionFunnelOfARestrictedAdministratorCountsTheirUnitsOnly(): void
    {
        self::assertSame([1, 1], $this->cartsAndOrdersCountedIn($this->runFor('conversion_funnel', $this->restricted, self::currentPeriod())));
        self::assertSame([CartQuery::create()->count($this->getPropelConnection()), 3], $this->cartsAndOrdersCountedIn($this->runFor('conversion_funnel', $this->unrestricted, self::currentPeriod())));
    }

    private function admin(): Admin
    {
        return $this->factory->restrictedAdmin(array_fill_keys(
            [AdminResources::EXPORT, AdminResources::ORDER, AdminResources::ORDER_RETURN],
            [AccessManager::VIEW],
        ));
    }

    private function orderOn(?SaleUnit $saleUnit, string $ref): void
    {
        $order = $this->factory->order($this->factory->customer($this->factory->customerTitle()), ['statusCode' => OrderStatus::CODE_PAID]);
        $order
            ->setSaleUnitId($saleUnit?->getId())
            ->setRef($ref)
            ->setInvoiceRef('F-'.$ref)
            ->setInvoiceDate(new \DateTime('2001-06-15 12:00:00'))
            ->save($this->getPropelConnection());
        $line = $this->factory->orderProduct($order, ['title' => 'Article '.$ref]);
        $this->factory->cart()->setSaleUnitId($saleUnit?->getId())->save($this->getPropelConnection());

        $return = (new OrderReturn())
            ->setOrderId($order->getId())
            ->setCustomerId($order->getCustomerId())
            ->setOrderReturnStatus(OrderReturnStatusQuery::create()->findOneByCode('requested'))
            ->setExpectedResolution(OrderReturn::RESOLUTION_REFUND);
        $return->setCreatedAt(new \DateTime('2001-06-20 12:00:00'))->save($this->getPropelConnection());
        (new OrderReturnLine())
            ->setOrderReturnId($return->getId())
            ->setOrderProductId($line->getId())
            ->setQuantity(1.0)
            ->save($this->getPropelConnection());
    }

    /**
     * @return array{start: \DateTime, end: \DateTime}
     */
    private static function currentPeriod(): array
    {
        return ['start' => new \DateTime('today'), 'end' => new \DateTime('today 23:59:59')];
    }

    /**
     * @return array{int, int}
     */
    private function cartsAndOrdersCountedIn(ExportJob $job): array
    {
        self::assertSame(JobStatus::DONE, $job->getJobStatus(), (string) $job->getError());
        $lines = array_map(static fn (string $line): array => str_getcsv($line, ',', '"', ''), file((string) $job->getFilePath(), \FILE_IGNORE_NEW_LINES) ?: []);
        $row = array_combine($lines[0], $lines[1]);

        return [(int) $row['carts_created'], (int) $row['orders_created']];
    }

    /**
     * @param array{start: \DateTime, end: \DateTime}|null $period
     */
    private function runFor(string $export, Admin $admin, ?array $period = null): ExportJob
    {
        $job = $this->getService(ExportJobLauncher::class)->launch(
            ExportQuery::create()->findOneByRef('thelia.export.'.$export),
            'thelia.csv',
            language: LangQuery::create()->findOneByLocale('en_US'),
            rangeDate: $period ?? ['start' => new \DateTime('2001-06-01 00:00:00'), 'end' => new \DateTime('2001-06-30 23:59:59')],
            adminId: $admin->getId(),
        );
        $this->files[] = (string) $job->getFilePath();

        return $job;
    }

    /**
     * @return list<string>
     */
    private function ordersNamedIn(ExportJob $job): array
    {
        self::assertSame(JobStatus::DONE, $job->getJobStatus(), (string) $job->getError());
        $file = (string) file_get_contents((string) $job->getFilePath());

        return array_values(array_filter(['MINE', 'THEIRS', 'NATIONAL'], static fn (string $ref): bool => str_contains($file, $ref)));
    }

    private function piecesOf(ExportJob $job): int
    {
        self::assertSame(JobStatus::DONE, $job->getJobStatus(), (string) $job->getError());
        $lines = array_map(static fn (string $line): array => str_getcsv($line, ',', '"', ''), file((string) $job->getFilePath(), \FILE_IGNORE_NEW_LINES) ?: []);
        $pieces = array_search('pieces', $lines[0], true);

        return (int) $lines[1][$pieces];
    }
}
