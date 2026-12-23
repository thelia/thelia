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
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\DataTransfer\Export\ResourceRestrictedExportInterface;
use Thelia\Domain\DataTransfer\Job\ExportJobLauncher;
use Thelia\Domain\DataTransfer\Job\JobStatus;
use Thelia\Model\ExportJob;
use Thelia\Model\ExportQuery;
use Thelia\Model\Lang;
use Thelia\Model\OrderStatus;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;

/**
 * A report drawn from orders or customers is not exported by an administrator who may not see
 * them: its export asks for the right its screen asks for, on top of the right on the exports.
 */
final class ReportExportRightTest extends IntegrationTestCase
{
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
     * @return iterable<string, array{string, string}>
     */
    public static function theReports(): iterable
    {
        foreach ([
            'orders', 'order_lines', 'conversion_funnel', 'sales_by_category', 'sales_by_category_paid', 'sales_by_product',
            'sales_by_product_paid', 'sales_journal', 'tax_summary', 'vat_by_country',
        ] as $report) {
            yield $report => ['thelia.export.'.$report, AdminResources::ORDER];
        }

        foreach ([
            'sales_by_customer', 'sales_by_customer_paid', 'customer_cohorts', 'customer_cohorts_paid',
            'customer_cohorts_quarter', 'customer_cohorts_quarter_paid', 'customer_lifetime_value',
            'customer_lifetime_value_paid', 'customer_lifetime_value_quarter',
            'customer_lifetime_value_quarter_paid', 'customer_segments', 'customer_segments_paid',
        ] as $report) {
            yield $report => ['thelia.export.'.$report, AdminResources::CUSTOMER];
        }

        yield 'customers' => ['thelia.export.complete', AdminResources::CUSTOMER];
        yield 'newsletter subscribers' => ['thelia.export.mailing', AdminResources::CUSTOMER];
        yield 'order_returns' => ['thelia.export.order_returns', AdminResources::ORDER_RETURN];
    }

    #[DataProvider('theReports')]
    public function testTheExportAsksForTheRightOfItsScreen(string $ref, string $resource): void
    {
        $handler = (ExportQuery::create()->findOneByRef($ref) ?? self::fail("The export $ref is not in the catalogue."))->getHandleClassInstance();

        self::assertInstanceOf(ResourceRestrictedExportInterface::class, $handler);
        self::assertSame($resource, $handler->requiredResource());
    }

    public function testAnAdministratorWhoMayNotSeeTheOrdersGetsNoFile(): void
    {
        $this->anOrderToday();

        $job = $this->launch((int) $this->factory->restrictedAdmin([AdminResources::EXPORT => [AccessManager::VIEW]])->getId());

        self::assertSame(JobStatus::FAILED, $job->getJobStatus());
        self::assertStringContainsString(AdminResources::ORDER, (string) $job->getError());
        self::assertNull($job->getFilePath());
    }

    public function testTheRightOnTheOrdersAndTheReportsNobodyAskedForGiveTheFile(): void
    {
        $this->anOrderToday();
        $granted = $this->factory->restrictedAdmin([AdminResources::EXPORT => [AccessManager::VIEW], AdminResources::ORDER => [AccessManager::VIEW]]);

        foreach ([(int) $granted->getId(), null] as $adminId) {
            $job = $this->launch($adminId);

            self::assertSame(JobStatus::DONE, $job->getJobStatus(), (string) $job->getError());
            self::assertFileExists((string) $job->getFilePath());
        }
    }

    private function anOrderToday(): void
    {
        $this->factory->orderProduct($this->factory->order(null, ['statusCode' => OrderStatus::CODE_PAID]), ['price' => '25.000000', 'promoPrice' => '25.000000']);
    }

    private function launch(?int $adminId): ExportJob
    {
        $job = $this->getService(ExportJobLauncher::class)->launch(
            ExportQuery::create()->findOneByRef('thelia.export.sales_by_product') ?? self::fail('No sales by product export.'),
            'thelia.csv',
            language: Lang::getDefaultLanguage(),
            adminId: $adminId,
        );

        if (null !== $job->getFilePath()) {
            $this->files[] = $job->getFilePath();
        }

        return $job;
    }
}
