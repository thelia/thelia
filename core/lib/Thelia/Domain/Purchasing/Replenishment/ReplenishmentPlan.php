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

use Thelia\Domain\Purchasing\Enum\SalesForecastMode;

/**
 * What to order again, grouped by the supplier to order from: the suppliers by name, then the
 * group of the items without a supplier.
 */
final readonly class ReplenishmentPlan
{
    /**
     * @param list<ReplenishmentGroup> $groups
     * @param SalesForecastMode        $forecastMode        the forecast the shop asked for; an item may fall back on the simple one, see its forecast
     * @param int                      $defaultLeadTimeDays the lead time counted for an item with none on its link nor on its supplier
     * @param int                      $safetyDays          the safety margin of the shop the plan was computed with
     */
    public function __construct(
        public \DateTimeImmutable $today,
        public int $forecastDays,
        public int $coverageDays,
        public array $groups,
        public SalesForecastMode $forecastMode = SalesForecastMode::Simple,
        public int $defaultLeadTimeDays = 0,
        public int $safetyDays = 0,
    ) {
    }

    public function itemCount(): int
    {
        return array_sum(array_map(static fn (ReplenishmentGroup $group): int => \count($group->items), $this->groups));
    }

    /** @param int|null $supplierId null: the group without a supplier */
    public function group(?int $supplierId): ?ReplenishmentGroup
    {
        foreach ($this->groups as $group) {
            if ($group->supplierId === $supplierId) {
                return $group;
            }
        }

        return null;
    }

    public function item(int $productSaleElementsId): ?ReplenishmentItem
    {
        foreach ($this->groups as $group) {
            foreach ($group->items as $item) {
                if ($item->productSaleElementsId === $productSaleElementsId) {
                    return $item;
                }
            }
        }

        return null;
    }
}
