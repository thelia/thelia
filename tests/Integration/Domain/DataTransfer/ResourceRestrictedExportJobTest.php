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

use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\MessageBusInterface;
use Thelia\Core\Archiver\ArchiverManager;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Core\Serializer\SerializerManager;
use Thelia\Domain\DataTransfer\ImportHandler;
use Thelia\Domain\DataTransfer\Job\ExportJobLauncher;
use Thelia\Domain\DataTransfer\Job\ImportJobLauncher;
use Thelia\Domain\DataTransfer\Job\ImportStorage;
use Thelia\Domain\DataTransfer\Job\JobClaim;
use Thelia\Domain\DataTransfer\Job\JobLifecycle;
use Thelia\Domain\DataTransfer\Job\JobStatus;
use Thelia\Domain\DataTransfer\Job\RunExportJob;
use Thelia\Domain\DataTransfer\Job\RunExportJobHandler;
use Thelia\Domain\DataTransfer\Job\RunImportJob;
use Thelia\Domain\DataTransfer\Job\RunImportJobHandler;
use Thelia\Messenger\Transport\ConfiguredQueues;
use Thelia\Messenger\Transport\ShopDatabaseConnection;
use Thelia\Model\ExportQuery;
use Thelia\Model\ImportQuery;
use Thelia\Model\Lang;
use Thelia\Model\Map\ProductSaleElementsSupplierTableMap;
use Thelia\Model\ProductSaleElementsSupplierQuery;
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

    public function testTheExportOfAnAdministratorDeletedBeforeTheWorkerRunsItIsRefused(): void
    {
        $admin = $this->factory->admin();
        $queue = $this->queue();
        $launcher = new ExportJobLauncher($this->getService(SerializerManager::class), $this->getService(ArchiverManager::class), $this->lifecycle($queue));
        $job = $launcher->launch(
            ExportQuery::create()->findOneByRef('thelia.export.supplier_links') ?? self::fail('No supplier links export.'),
            'thelia.csv',
            language: Lang::getDefaultLanguage(),
            adminId: $admin->getId(),
        );
        $admin->delete();

        // Looked at again later, then replayed from the failed jobs: the message still names the administrator.
        foreach ([$queue->sent[0], $queue->sent[0]->postponed()->forReplay()] as $message) {
            try {
                $this->getService(RunExportJobHandler::class)($message);
                self::fail('The export of a deleted administrator should be refused.');
            } catch (UnrecoverableMessageHandlingException) {
            }

            $job->reload();
            self::assertNull($job->getAdminId(), 'The row forgets the administrator.');
            self::assertSame(JobStatus::FAILED, $job->getJobStatus());
            self::assertNull($job->getFilePath());
        }
    }

    public function testTheImportOfAnAdministratorDeletedBeforeTheWorkerRunsItIsRefused(): void
    {
        $link = ProductSaleElementsSupplierQuery::create()->findOne();
        self::assertNotNull($link);
        $path = sys_get_temp_dir().'/supplier_links_'.uniqid('', false).'.csv';
        file_put_contents($path, "ref,supplier_id,supplier_ref\n".$link->getProductSaleElements()->getRef().','.$link->getSupplierId().",FROM-NOBODY\n");
        $admin = $this->factory->admin();
        $queue = $this->queue();
        $storage = $this->getService(ImportStorage::class);
        $job = (new ImportJobLauncher($this->getService(ImportHandler::class), $this->lifecycle($queue), $storage))->launch(
            ImportQuery::create()->findOneByRef('thelia.import.supplier_links') ?? self::fail('No supplier links import.'),
            new File($path),
            'supplier_links.csv',
            adminId: $admin->getId(),
        );
        $admin->delete();

        try {
            $this->getService(RunImportJobHandler::class)($queue->sent[0]);
            self::fail('The import of a deleted administrator should be refused.');
        } catch (UnrecoverableMessageHandlingException) {
        } finally {
            $storage->discardFileOf($job);
            @unlink($path);
        }

        $job->reload();
        self::assertSame(JobStatus::FAILED, $job->getJobStatus());
        ProductSaleElementsSupplierTableMap::clearInstancePool();
        self::assertNotSame('FROM-NOBODY', ProductSaleElementsSupplierQuery::create()->findPk($link->getId())?->getSupplierRef());
    }

    private function lifecycle(MessageBusInterface $bus): JobLifecycle
    {
        return new JobLifecycle(new JobClaim(), $bus, new ConfiguredQueues($this->getService(ShopDatabaseConnection::class), 'doctrine://default', 'doctrine://default?queue_name=heavy', 'doctrine://default?queue_name=failed'));
    }

    /**
     * @return MessageBusInterface&object{sent: list<RunExportJob|RunImportJob>} a queue nobody works on
     */
    private function queue(): MessageBusInterface
    {
        return new class implements MessageBusInterface {
            /** @var list<RunExportJob|RunImportJob> */
            public array $sent = [];

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $envelope = Envelope::wrap($message, $stamps);
                $this->sent[] = $envelope->getMessage();

                return $envelope;
            }
        };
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
