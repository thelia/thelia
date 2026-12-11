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
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\ImportEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\DataTransfer\Import\Type\SupplierLinksImport;
use Thelia\Domain\Purchasing\Event\SupplierLinksChangedEvent;

/**
 * Tells the listeners of the supplier links what an import of them changed, once, at the
 * end of the import: the import type is built without the container and cannot tell them
 * itself.
 */
final readonly class ImportedSupplierLinksAnnouncer
{
    public function __construct(private EventDispatcherInterface $dispatcher)
    {
    }

    #[AsEventListener(event: TheliaEvents::IMPORT_FINISHED)]
    public function onImportFinished(ImportEvent $event): void
    {
        $import = $event->getImport();

        if ($import instanceof SupplierLinksImport && [] !== $import->changedSaleElementsIds()) {
            $this->dispatcher->dispatch(new SupplierLinksChangedEvent($import->changedSaleElementsIds()));
        }
    }
}
