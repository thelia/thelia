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

namespace Thelia\Domain\DataTransfer\Import;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Thelia\Core\Event\ImportEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\SecurityContext;
use Thelia\Domain\DataTransfer\Exception\JobRefusedException;

/**
 * Refuses, before its first row, an import restricted to a resource when the administrator who
 * launched it may not update that resource. The console, where nobody is signed in, may.
 */
final readonly class ResourceRestrictedImportGuard
{
    public function __construct(private SecurityContext $securityContext)
    {
    }

    #[AsEventListener(event: TheliaEvents::IMPORT_BEGIN, priority: 64)]
    public function onImportBegin(ImportEvent $event): void
    {
        $import = $event->getImport();

        if (!$import instanceof ResourceRestrictedImportInterface) {
            return;
        }

        // The administrator the job names, or the one signed in when the caller names nobody.
        $admin = $event->getAdmin()
            ?? ($import instanceof AdminScopedImportInterface ? $import->getAdmin() : null)
            ?? $this->securityContext->getAdminUser();

        if (null !== $admin && !$this->securityContext->isUserGranted(['ADMIN'], [$import->requiredResource()], [], [AccessManager::UPDATE], $admin)) {
            throw new JobRefusedException(\sprintf('This import needs the right to update "%s".', $import->requiredResource()));
        }
    }
}
