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

use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\DataTransfer\Job\ExportJobLauncher;
use Thelia\Domain\DataTransfer\Job\JobStatus;
use Thelia\Model\ExportQuery;
use Thelia\Model\Lang;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;
use Thelia\Tests\Integration\Domain\Purchasing\PurchasingFixtures;

/**
 * An export restricted to a resource is checked when the job runs, not only when it is launched
 * from the back office: the right may be withdrawn in between, and a module may launch the job.
 */
final class ResourceRestrictedExportJobTest extends IntegrationTestCase
{
    use PurchasingFixtures;

    private FixtureFactory $factory;

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->factory = $this->createFixtureFactory();
        $this->link($this->supplier(), $this->saleElements($this->factory)[0], ['isMain' => 1, 'price' => '2.500000']);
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

    public function testAnAdministratorWithoutTheRightOnTheResourceGetsARefusedJobAndNoFile(): void
    {
        $withoutRight = $this->factory->restrictedAdmin([AdminResources::EXPORT => [AccessManager::VIEW]]);

        $job = $this->launch($withoutRight->getId());

        self::assertSame(JobStatus::FAILED, $job->getJobStatus());
        self::assertStringContainsString(AdminResources::PURCHASE_PRICE, (string) $job->getError());
        self::assertNull($job->getFilePath());
    }

    public function testTheAdministratorsWhoHoldTheRightAndTheConsoleGetTheirFile(): void
    {
        $withRight = $this->factory->restrictedAdmin([AdminResources::EXPORT => [AccessManager::VIEW], AdminResources::PURCHASE_PRICE => [AccessManager::VIEW]]);

        foreach ([$withRight->getId(), $this->factory->admin()->getId(), null] as $adminId) {
            $job = $this->launch($adminId);

            self::assertSame(JobStatus::DONE, $job->getJobStatus(), (string) $job->getError());
            self::assertFileExists((string) $job->getFilePath());
        }
    }

    private function launch(?int $adminId): \Thelia\Model\ExportJob
    {
        $job = $this->getService(ExportJobLauncher::class)->launch(
            ExportQuery::create()->findOneByRef('thelia.export.supplier_links') ?? self::fail('No supplier links export.'),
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
