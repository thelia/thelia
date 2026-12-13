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

namespace Thelia\Domain\Purchasing\Replenishment;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Thelia\Domain\Purchasing\Event\SupplierDeletedEvent;
use Thelia\Domain\Purchasing\Event\SupplierLinksChangedEvent;
use Thelia\Domain\Purchasing\Event\SupplierOrderCreatedEvent;
use Thelia\Domain\Purchasing\Event\SupplierOrderLinesChangedEvent;
use Thelia\Domain\Purchasing\Event\SupplierOrderReceivedEvent;
use Thelia\Domain\Purchasing\Event\SupplierOrderReceptionCancelledEvent;
use Thelia\Domain\Purchasing\Event\SupplierOrderStateChangedEvent;
use Thelia\Domain\Purchasing\Event\SupplierUpdatedEvent;

/**
 * Forgets the replenishment kept once what it is computed from changes through the purchasing
 * services: a draft created or its lines changed, an order sent or cancelled, a reception or its
 * cancellation, the suppliers of an article, a supplier changed (lead time, closures, state) or deleted.
 */
final readonly class ReplenishmentPlanCacheInvalidator implements EventSubscriberInterface
{
    public function __construct(private ReplenishmentPlanCache $cache)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            SupplierOrderCreatedEvent::class => 'forget',
            SupplierOrderStateChangedEvent::class => 'forget',
            SupplierOrderReceivedEvent::class => 'forget',
            SupplierOrderReceptionCancelledEvent::class => 'forget',
            SupplierLinksChangedEvent::class => 'forget',
            SupplierOrderLinesChangedEvent::class => 'forget',
            SupplierUpdatedEvent::class => 'forget',
            SupplierDeletedEvent::class => 'forget',
        ];
    }

    public function forget(): void
    {
        $this->cache->clear();
    }
}
