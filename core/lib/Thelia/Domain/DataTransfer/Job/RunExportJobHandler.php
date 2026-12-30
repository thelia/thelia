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

namespace Thelia\Domain\DataTransfer\Job;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Thelia\Core\Archiver\ArchiverInterface;
use Thelia\Core\Archiver\ArchiverManager;
use Thelia\Core\Event\ExportEvent;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Core\Security\SecurityContext;
use Thelia\Core\Serializer\SerializerManager;
use Thelia\Domain\DataTransfer\Exception\JobRefusedException;
use Thelia\Domain\DataTransfer\Export\ExportStorage;
use Thelia\Domain\DataTransfer\Export\ReportingExportInterface;
use Thelia\Domain\DataTransfer\Export\ResourceRestrictedExportInterface;
use Thelia\Domain\DataTransfer\ExportHandler;
use Thelia\Domain\SaleUnit\Access\AdminSaleUnitScope;
use Thelia\Model\AdminQuery;
use Thelia\Model\Export;
use Thelia\Model\ExportJob;
use Thelia\Model\ExportJobQuery;

/**
 * Writes the file of one export job, and keeps its row telling how far it got.
 *
 * A finished export is never run again, and one being run is not run a second time
 * at once ({@see JobClaim}), so a job delivered twice writes one file. A job left
 * running by a worker that died, or one that failed and is replayed, starts over from
 * the first row. A failure is recorded on the row and the job goes
 * straight to the failure transport ({@see JobLifecycle}): running the same export again without changing
 * anything fails the same way, so it is not retried on its own.
 */
#[AsMessageHandler]
final readonly class RunExportJobHandler
{
    public function __construct(
        private ExportHandler $exportHandler,
        private SerializerManager $serializerManager,
        private ArchiverManager $archiverManager,
        private JobLifecycle $lifecycle,
        private AdminSaleUnitScope $saleUnitScope,
        private ?SecurityContext $securityContext = null,
    ) {
    }

    public function __invoke(RunExportJob $message): void
    {
        $job = $this->lifecycle->take($message, static fn (int $id): ?ExportJob => ExportJobQuery::create()->findPk($id));

        if (!$job instanceof ExportJob) {
            return;
        }

        try {
            // A replayed job starts over: the report of the run before it is not this one's.
            $job->setProcessedRows(0)->setReport(null)->save();
            self::refuseWithoutItsAdministrator($message);
            $this->run($job);
        } catch (\Throwable $exception) {
            $this->lifecycle->fail($message, $job, $exception);
        }
    }

    /**
     * The row of an administrator deleted since names nobody, as one of the console does: its export
     * would be checked against no right and bounded by no portfolio.
     */
    private static function refuseWithoutItsAdministrator(RunExportJob $message): void
    {
        $adminId = $message->launchedByAdminId();

        if (null !== $adminId && !AdminQuery::create()->filterById($adminId)->exists()) {
            throw new JobRefusedException('The administrator who asked for this export no longer exists.');
        }
    }

    private function run(ExportJob $job): void
    {
        // The row goes with its export (ON DELETE CASCADE): a job always has one.
        $export = $job->getExport();
        $this->refuseWithoutTheRightOnTheResource($job, $export);
        // The format may have gone with its module since the export was asked for.
        if (!$this->serializerManager->has($job->getSerializer())) {
            throw new JobRefusedException(\sprintf('The format "%s" is no longer available on this server.', $job->getSerializer()));
        }

        $serializer = $this->serializerManager->get($job->getSerializer());
        $archiver = null;

        if (null !== $job->getArchiver()) {
            $archiver = $this->archiverManager->get($job->getArchiver(), true)
                ?? throw new JobRefusedException(\sprintf('The archiver "%s" is not available on this server.', $job->getArchiver()));
        }

        $rangeDate = null;
        if (null !== $job->getRangeStart() || null !== $job->getRangeEnd()) {
            $rangeDate = ['start' => $job->getRangeStart(), 'end' => $job->getRangeEnd()];
        }

        $event = $this->exportHandler->export(
            $export,
            $serializer,
            $archiver,
            $job->getLang(),
            1 === $job->getIncludeImages(),
            1 === $job->getIncludeDocuments(),
            $rangeDate,
            // Told again with the same count while the images and documents are added:
            // the row is written all the same, as a sign of life.
            static function (int $rows) use ($job): void {
                $job->setProcessedRows($rows)->setUpdatedAt(new \DateTime())->save();
            },
            $this->saleUnitsOf($job),
            $this->filtersOf($job),
            $this->mayReadPurchasePrices($job),
            // The portfolio is the one of the administrator the row names: none for the console or a scheduled report.
            $job->getAdminId(),
        );

        $this->record($job, $event, $archiver instanceof ArchiverInterface ? $archiver->getExtension() : $serializer->getExtension());
    }

    /**
     * An export restricted to a resource is run only for an administrator who may still see that resource:
     * the right may have been withdrawn since the job was launched, and the launch may not have come from
     * the back office. The console, where no administrator asked, may, as for the imports.
     */
    private function refuseWithoutTheRightOnTheResource(ExportJob $job, Export $export): void
    {
        $adminId = $job->getAdminId();

        if (null === $adminId || !$export->isHandlerAvailable()) {
            return;
        }

        $handler = $export->getHandleClassInstance();

        if (!$handler instanceof ResourceRestrictedExportInterface) {
            return;
        }

        $admin = AdminQuery::create()->findPk($adminId);

        if (null === $admin || null === $this->securityContext || !$this->securityContext->isUserGranted(['ADMIN'], [$handler->requiredResource()], [], [AccessManager::VIEW], $admin)) {
            throw new JobRefusedException(\sprintf('This export needs the right to view "%s".', $handler->requiredResource()));
        }
    }

    /**
     * The filters the export was launched with, null when it had none. A value that is not
     * a plain one is left out: the row is read by a worker, nothing in it is trusted.
     *
     * @return array<string, scalar>|null
     */
    private function filtersOf(ExportJob $job): ?array
    {
        if (null === $job->getFilters()) {
            return null;
        }

        try {
            $stored = json_decode($job->getFilters(), true, 2, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return \is_array($stored) ? array_filter($stored, static fn (mixed $value, mixed $name): bool => \is_string($name) && \is_scalar($value), \ARRAY_FILTER_USE_BOTH) : null;
    }

    /**
     * The sale units the administrator who asked for the export is restricted to, null when it
     * is not (or when no administrator asked: the console, a scheduled report). The job is run
     * by a worker, outside any request: the administrator is the one the row names.
     *
     * @return list<int>|null
     */
    private function saleUnitsOf(ExportJob $job): ?array
    {
        $adminId = $job->getAdminId();
        $admin = null === $adminId ? null : AdminQuery::create()->findPk($adminId);

        return null === $admin ? null : $this->saleUnitScope->allowedSaleUnitIds($admin);
    }

    /**
     * Whether the administrator who asked for the export may read the purchase prices: the
     * file of a job no administrator asked for (the console) is not narrowed, and one whose
     * administrator is gone gets no price, nor does one run by a handler built without a security context.
     */
    private function mayReadPurchasePrices(ExportJob $job): bool
    {
        $adminId = $job->getAdminId();

        if (null === $adminId) {
            return true;
        }

        $admin = AdminQuery::create()->findPk($adminId);

        return null !== $admin && null !== $this->securityContext && $this->securityContext->isUserGranted(['ADMIN'], [AdminResources::PURCHASE_PRICE], [], [AccessManager::VIEW], $admin);
    }

    /**
     * A file its row cannot record holds customer data nobody will download: it goes,
     * when it is a file of the export folder. A listener may have pointed the export at
     * something that is not the export's to delete.
     */
    private function record(ExportJob $job, ExportEvent $event, string $extension): void
    {
        try {
            $export = $event->getExport();

            if ($export instanceof ReportingExportInterface) {
                $job->recordReport($export->report());
            }

            $job->setStatus(JobStatus::DONE->value)
                ->setFilePath($event->getFilePath())
                ->setFileName($event->getExport()->getFileName().'.'.$extension)
                ->setFinishedAt(new \DateTime())
                ->save();
        } catch (\Throwable $notRecorded) {
            // The reason the row was not recorded is what the job failed on.
            ExportStorage::discard($event->getFilePath());

            throw $notRecorded;
        }
    }
}
