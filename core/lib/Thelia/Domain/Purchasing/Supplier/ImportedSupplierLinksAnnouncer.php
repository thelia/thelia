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

namespace Thelia\Domain\Purchasing\Supplier;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\ImportEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Core\Security\SecurityContext;
use Thelia\Domain\DataTransfer\Import\Type\SupplierLinksImport;
use Thelia\Domain\Purchasing\Event\SupplierLinksChangedEvent;

/**
 * The supplier links import is built without the container: this listener decides, when it
 * begins, whether its prices may be written, and tells, once it is over, the listeners of the
 * supplier links what it changed and the report that its prices were left out.
 */
final readonly class ImportedSupplierLinksAnnouncer
{
    public function __construct(
        private EventDispatcherInterface $dispatcher,
        private SecurityContext $securityContext,
    ) {
    }

    /**
     * The prices of the file are written only by an administrator who may write the purchase
     * prices, or from the console.
     */
    #[AsEventListener(event: TheliaEvents::IMPORT_BEGIN)]
    public function onImportBegin(ImportEvent $event): void
    {
        $import = $event->getImport();

        if (!$import instanceof SupplierLinksImport) {
            return;
        }

        // Read as ResourceRestrictedImportGuard does: named by the job, else signed in.
        $admin = $event->getAdmin() ?? $import->getAdmin() ?? $this->securityContext->getAdminUser();
        $import->allowPrices(null === $admin || $this->securityContext->isUserGranted(['ADMIN'], [AdminResources::PURCHASE_PRICE], [], [AccessManager::UPDATE], $admin));
    }

    #[AsEventListener(event: TheliaEvents::IMPORT_FINISHED)]
    public function onImportFinished(ImportEvent $event): void
    {
        $import = $event->getImport();

        if (!$import instanceof SupplierLinksImport) {
            return;
        }

        if ([] !== $import->changedSaleElementsIds()) {
            $this->dispatcher->dispatch(new SupplierLinksChangedEvent($import->changedSaleElementsIds()));
        }

        // Said once for the file, not once per row.
        if ($import->pricesWereIgnored()) {
            $event->addError(new TranslatableMessage('The purchase prices of the file were not imported: writing them needs the right on the purchase prices. The other columns were.'));
        }
    }
}
