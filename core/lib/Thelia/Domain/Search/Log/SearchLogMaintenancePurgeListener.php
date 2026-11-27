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

namespace Thelia\Domain\Search\Log;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Thelia\Core\Event\Maintenance\MaintenancePurgeEvent;
use Thelia\Core\Event\TheliaEvents;

final readonly class SearchLogMaintenancePurgeListener
{
    public function __construct(
        private SearchLogPurger $purger,
        private SearchLogSettings $settings,
    ) {
    }

    #[AsEventListener(event: TheliaEvents::MAINTENANCE_PURGE)]
    public function onMaintenancePurge(MaintenancePurgeEvent $event): void
    {
        $days = $this->settings->retentionDays();
        $dryRun = $event->isDryRun();
        $purged = $this->purger->purge($days, $dryRun);

        $event->addResult(\sprintf('<comment>Search log (>%d days):</comment> <info>%d %s</info>', $days, $purged, $dryRun ? 'to delete' : 'deleted'));
    }
}
