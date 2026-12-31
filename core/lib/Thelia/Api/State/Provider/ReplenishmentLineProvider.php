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

namespace Thelia\Api\State\Provider;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\ArrayPaginator;
use ApiPlatform\State\Pagination\Pagination;
use ApiPlatform\State\ProviderInterface;
use Thelia\Api\Resource\ReplenishmentLine;
use Thelia\Domain\Purchasing\Replenishment\ReplenishmentCalculator;
use Thelia\Domain\Purchasing\Replenishment\ReplenishmentGroup;
use Thelia\Domain\Purchasing\Replenishment\ReplenishmentItem;
use Thelia\Domain\Purchasing\Replenishment\ReplenishmentPlan;
use Thelia\Domain\Purchasing\Replenishment\ReplenishmentPlanCache;

/**
 * Serves the replenishment computed now, line by line, in the order of the screen. One line is
 * read from the plan kept a few minutes (ReplenishmentPlanCache), computed again when it is not
 * there.
 *
 * @implements ProviderInterface<ReplenishmentLine>
 */
final readonly class ReplenishmentLineProvider implements ProviderInterface
{
    public function __construct(
        private ReplenishmentCalculator $calculator,
        private ReplenishmentPlanCache $cache,
        private Pagination $pagination,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ArrayPaginator|array|ReplenishmentLine|null
    {
        $today = new \DateTimeImmutable('today');

        if (!$operation instanceof CollectionOperationInterface) {
            $id = (int) ($uriVariables['id'] ?? 0);

            return self::lineOf($this->cache->plan($today), $id) ?? self::lineOf($this->cache->refresh($today), $id);
        }

        $supplierId = filter_var($context['filters']['supplierId'] ?? null, \FILTER_VALIDATE_INT);
        $lines = [];

        foreach ($this->calculator->compute($today, false === $supplierId ? null : $supplierId)->groups as $group) {
            foreach ($group->items as $item) {
                $lines[] = self::line($group, $item);
            }
        }

        if (!$this->pagination->isEnabled($operation, $context)) {
            return $lines;
        }

        [, $offset, $itemsPerPage] = $this->pagination->getPagination($operation, $context);

        return new ArrayPaginator($lines, $offset, $itemsPerPage);
    }

    private static function lineOf(ReplenishmentPlan $plan, int $id): ?ReplenishmentLine
    {
        foreach ($plan->groups as $group) {
            foreach ($group->items as $item) {
                if ($item->productSaleElementsId === $id) {
                    return self::line($group, $item);
                }
            }
        }

        return null;
    }

    private static function line(ReplenishmentGroup $group, ReplenishmentItem $item): ReplenishmentLine
    {
        $line = new ReplenishmentLine();
        $line->id = $item->productSaleElementsId;
        $line->productId = $item->productId;
        $line->ref = $item->ref;
        $line->supplierId = $group->supplierId;
        $line->supplierName = $group->supplierName;
        $line->linkedSupplierIds = array_keys($item->linkedSuppliers);
        $line->stock = $item->stock;
        $line->lowStockThreshold = $item->threshold;
        $line->expectedQuantity = $item->expected->ordered();
        $line->expectedInDraft = $item->expected->inDraft;
        $line->salesPerDay = $item->forecast->perDay;
        $line->leadTimeDays = $item->leadTime->known || $item->leadTime->isEstimated() ? $item->leadTime->days : null;
        $line->leadTimeEstimated = $item->leadTime->isEstimated();
        $line->safetyDays = $item->safetyDays;
        $line->arrivalOn = $item->arrivalOn->format('Y-m-d');
        $line->orderBefore = $group->orderBefore?->format('Y-m-d');
        $line->neededQuantity = $item->need;
        $line->proposedQuantity = $item->proposedQuantity;
        $line->minimumQuantity = $item->minimumQuantity;
        $line->packQuantity = $item->packQuantity;
        $line->supplierRef = $item->supplierRef;
        $line->unitPrice = $item->unitPrice;

        return $line;
    }
}
