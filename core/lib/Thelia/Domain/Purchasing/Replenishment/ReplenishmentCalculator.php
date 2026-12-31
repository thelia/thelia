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

use Thelia\Domain\Purchasing\Forecast\SalesForecastInterface;
use Thelia\Domain\Purchasing\Supplier\LeadTime;
use Thelia\Domain\Purchasing\Supplier\SupplierCalendar;
use Thelia\Domain\Purchasing\Supplier\SupplierClosurePeriod;
use Thelia\Domain\Purchasing\SupplierOrder\ExpectedQuantityReader;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderService;
use Thelia\Model\Supplier;
use Thelia\Model\SupplierQuery;

/**
 * What to order again, from whom and how much, computed when asked.
 *
 * An item is to order when its stock plus what is expected is at or under its low stock
 * threshold, or does not cover the sales forecast until an order placed today arrives, with or
 * without the safety days after it. What the
 * drafts hold does not count there, as nothing is ordered yet: an item the drafts cover stays
 * listed, with a quantity of zero. The arrival counts the lead time from the day after, the
 * closures of the supplier skipped; an item with no lead time on its link nor on its supplier, or
 * with no supplier at all, counts the default lead time of the shop.
 *
 * The safety days are those of the supplier, else those of the shop. An item with some is forecast
 * twice, with them and without, a seasonal forecast depending on its horizon: they never remove an
 * item nor lower its quantity.
 *
 * The quantity covers the sales until the arrival and over the coverage days after it, safety days
 * added, less the stock and what is expected; at least what brings them back above the threshold. It is raised to
 * the minimum of the supplier, then rounded up to its pack, the need never rounded before.
 *
 * Left out: the products off line, the combinations hidden from the shop, the bundles and the virtual products, the items ordered from
 * the supplier at each sale, and the items whose suppliers are all marked not to order from again.
 * An item ordered at each sale whose last supplier was removed is listed once its stock is below
 * zero, with what brings it back to zero.
 * An item with no active supplier still ordered from, or with none at all, goes in the group
 * without a supplier.
 */
final readonly class ReplenishmentCalculator
{
    private const int BATCH = 5000;

    public function __construct(
        private ReplenishmentCandidateReader $candidates,
        private ExpectedQuantityReader $expectedQuantities,
        private SupplierCalendar $calendar,
        private SalesForecastInterface $forecast,
        private ReplenishmentSettings $settings,
    ) {
    }

    /**
     * @param int|null $supplierId only the items to order from this supplier
     */
    public function compute(\DateTimeImmutable $today, ?int $supplierId = null): ReplenishmentPlan
    {
        $today = $today->setTime(0, 0);
        $coverageDays = $this->settings->coverageDays();

        /** @var array<int, ReplenishmentCandidate> $candidates */
        $candidates = [];

        foreach ($this->candidates->candidates() as $candidate) {
            if ($candidate->notReordered) {
                continue;
            }

            if (null !== $supplierId && $candidate->supplierId !== $supplierId) {
                continue;
            }

            $candidates[$candidate->productSaleElementsId] = $candidate;
        }

        $expected = [];

        foreach (array_chunk(array_keys($candidates), self::BATCH) as $batch) {
            $expected += $this->expectedQuantities->forSaleElements($batch);
        }

        $suppliers = $this->suppliers($candidates);
        $closures = $this->calendar->closuresOfSuppliers(array_keys($suppliers), $today);
        $defaultLeadTimeDays = $this->settings->defaultLeadTimeDays();
        [$leadTimes, $arrivals] = $this->arrivals($candidates, $suppliers, $closures, $today, $defaultLeadTimeDays);

        $shopSafetyDays = $this->settings->safetyDays();
        $safetyDays = [];
        $horizons = [];
        $safetyHorizons = [];

        foreach ($arrivals as $id => $arrival) {
            $supplier = $suppliers[$candidates[$id]->supplierId ?? 0] ?? null;
            // Ordered at each sale: only what is short is ordered again, no margin is kept.
            $safetyDays[$id] = $candidates[$id]->orderedAtEachSale ? 0 : ($supplier?->getSafetyDays() ?? $shopSafetyDays);
            $horizons[$id] = self::daysBetween($today, $arrival) + $coverageDays;

            if ($safetyDays[$id] > 0) {
                $safetyHorizons[$id] = $horizons[$id] + $safetyDays[$id];
            }
        }

        $forecasts = $this->forecast->forecast($horizons, $today);
        $safetyForecasts = [] === $safetyHorizons ? [] : $this->forecast->forecast($safetyHorizons, $today);
        $proposals = [];

        foreach ($candidates as $id => $candidate) {
            $forecast = $forecasts[$id];
            $safetyForecast = $safetyForecasts[$id] ?? $forecast;
            $daysToArrival = self::daysBetween($today, $arrivals[$id]);
            // A draft is not ordered yet: it does not stop an item from being to order, it only
            // lowers the quantity proposed, and the item stays on the screen with its draft.
            $ordered = $candidate->stock + $expected[$id]->ordered();

            if ($candidate->orderedAtEachSale) {
                if ($ordered >= -ExpectedQuantityReader::NOTHING) {
                    continue;
                }

                // Only what the sales took below zero: the floor under the threshold cancels the unit above it.
                $need = 0.0;
                $floor = -(10 ** -max(0, $candidate->quantityDecimals));
            } else {
                if ($ordered > $candidate->threshold
                    && $ordered >= $forecast->perDay * $daysToArrival
                    && $ordered >= $safetyForecast->perDay * ($daysToArrival + $safetyDays[$id])) {
                    continue;
                }

                $need = $forecast->perDay * ($daysToArrival + $coverageDays);
                $safetyNeed = $safetyForecast->perDay * ($daysToArrival + $safetyDays[$id] + $coverageDays);

                // The item carries the forecast its need comes from, the one with the safety days on a tie.
                if ($safetyNeed >= $need) {
                    [$need, $forecast] = [$safetyNeed, $safetyForecast];
                }
                $floor = $candidate->threshold;
            }

            $quantity = self::proposedQuantity($need, $candidate->stock, $expected[$id]->total, $floor, $candidate->minimumQuantity, $candidate->packQuantity, $candidate->quantityDecimals);

            if ($quantity <= ExpectedQuantityReader::NOTHING && $expected[$id]->inDraft <= ExpectedQuantityReader::NOTHING) {
                continue;
            }

            $proposals[$id] = ['forecast' => $forecast, 'need' => $need, 'quantity' => $quantity];
        }

        $linkedSuppliers = $this->candidates->linkedSuppliers(array_keys($proposals));
        $items = [];

        foreach ($proposals as $id => ['forecast' => $forecast, 'need' => $need, 'quantity' => $quantity]) {
            $candidate = $candidates[$id];
            $items[$id] = new ReplenishmentItem(
                $id,
                $candidate->productId,
                $candidate->ref,
                $candidate->stock,
                $candidate->threshold,
                $expected[$id],
                $forecast,
                $leadTimes[$id],
                $arrivals[$id],
                $need,
                $quantity,
                $candidate->minimumQuantity,
                $candidate->packQuantity,
                $candidate->supplierRef,
                $candidate->price,
                $linkedSuppliers[$id] ?? [],
                $safetyDays[$id],
            );
        }

        return new ReplenishmentPlan(
            $today,
            $this->settings->forecastDays(),
            $coverageDays,
            $this->groups($items, $candidates, $suppliers, $closures, $today),
            $this->settings->forecastMode(),
            $defaultLeadTimeDays,
            $shopSafetyDays,
        );
    }

    /**
     * What to order of an item: what covers the need beyond the stock and what is expected, at least
     * what brings them above the threshold, raised to the minimum then rounded up to the pack. The
     * need is never rounded first: a stock sold by weight keeps its decimals. The quantity is rounded
     * up to the decimals the stock is counted in, when they are given.
     *
     * @param int|null $quantityDecimals the decimals of the stock; null: no rounding to them
     *
     * @return float zero when nothing is to order
     */
    public static function proposedQuantity(float $need, float $stock, float $expected, float $threshold, ?float $minimum, ?float $pack, ?int $quantityDecimals = null): float
    {
        $available = $stock + $expected;
        // Above the threshold by the smallest quantity the stock counts: one unit for a stock sold by the piece.
        $step = null === $quantityDecimals ? 1.0 : 10 ** -max(0, $quantityDecimals);
        $quantity = max($need - $available, $threshold - $available + $step);

        if ($quantity <= ExpectedQuantityReader::NOTHING) {
            return 0.0;
        }

        $quantity = SupplierOrderService::orderedQuantity($quantity, $minimum, $pack);

        if (null === $quantityDecimals) {
            return $quantity;
        }

        $scale = 10 ** max(0, $quantityDecimals);

        // A pack of 2.5 recorded while the stock counted decimals: a few packs more make a quantity it still counts.
        for ($morePacks = 0; null !== $pack && $pack > 0 && $morePacks < 10; ++$morePacks) {
            $scaled = ($quantity + $morePacks * $pack) * $scale;

            if (abs($scaled - round($scaled)) < ExpectedQuantityReader::NOTHING) {
                return round($scaled) / $scale;
            }
        }

        return ceil(round($quantity * $scale, 6)) / $scale;
    }

    /**
     * @param array<int, ReplenishmentCandidate> $candidates
     *
     * @return array<int, Supplier> the suppliers to order from, by id
     */
    private function suppliers(array $candidates): array
    {
        $ids = array_values(array_unique(array_filter(array_map(
            static fn (ReplenishmentCandidate $candidate): ?int => $candidate->supplierId,
            $candidates,
        ))));

        $suppliers = [];

        foreach ([] === $ids ? [] : SupplierQuery::create()->findPks($ids) as $supplier) {
            $suppliers[(int) $supplier->getId()] = $supplier;
        }

        return $suppliers;
    }

    /**
     * @param array<int, ReplenishmentCandidate>      $candidates
     * @param array<int, Supplier>                    $suppliers
     * @param array<int, list<SupplierClosurePeriod>> $closures
     *
     * @return array{0: array<int, LeadTime>, 1: array<int, \DateTimeImmutable>} the lead time and the arrival of each item
     */
    private function arrivals(array $candidates, array $suppliers, array $closures, \DateTimeImmutable $today, int $defaultLeadTimeDays): array
    {
        $leadTimes = [];
        $bySupplier = [];
        $withoutSupplier = [];

        foreach ($candidates as $id => $candidate) {
            $supplier = null === $candidate->supplierId ? null : ($suppliers[$candidate->supplierId] ?? null);

            if (null === $supplier) {
                $leadTimes[$id] = LeadTime::resolve(null, null, $defaultLeadTimeDays);
                $withoutSupplier[$id] = $leadTimes[$id];

                continue;
            }

            $leadTimes[$id] = LeadTime::resolve($candidate->linkLeadTimeDays, $supplier->getLeadTimeDays(), $defaultLeadTimeDays);
            $bySupplier[(int) $supplier->getId()][$id] = $leadTimes[$id];
        }

        $arrivals = $this->calendar->arrivalDatesWithoutSupplier($today, $withoutSupplier);

        foreach ($bySupplier as $supplierId => $supplierLeadTimes) {
            foreach ($this->calendar->arrivalDates($supplierId, $today, $supplierLeadTimes, $closures[$supplierId] ?? []) as $id => $arrival) {
                $arrivals[$id] = $arrival;
            }
        }

        return [$leadTimes, $arrivals];
    }

    /**
     * @param array<int, ReplenishmentItem>           $items
     * @param array<int, ReplenishmentCandidate>      $candidates
     * @param array<int, Supplier>                    $suppliers
     * @param array<int, list<SupplierClosurePeriod>> $closures
     *
     * @return list<ReplenishmentGroup>
     */
    private function groups(array $items, array $candidates, array $suppliers, array $closures, \DateTimeImmutable $today): array
    {
        /** @var array<int, list<ReplenishmentItem>> $bySupplier */
        $bySupplier = [];
        $withoutSupplier = [];

        foreach ($items as $id => $item) {
            $supplierId = $candidates[$id]->supplierId;

            if (null === $supplierId || !isset($suppliers[$supplierId])) {
                $withoutSupplier[] = $item;

                continue;
            }

            $bySupplier[$supplierId][] = $item;
        }

        $groups = [];

        foreach ($bySupplier as $supplierId => $supplierItems) {
            $supplier = $suppliers[$supplierId];
            usort($supplierItems, static fn (ReplenishmentItem $a, ReplenishmentItem $b): int => strcmp($a->ref, $b->ref));

            $latestArrival = max(array_map(static fn (ReplenishmentItem $item): \DateTimeImmutable => $item->arrivalOn, $supplierItems));
            $closure = $closures[$supplierId][0] ?? null;

            // A closure past the latest arrival changes nothing to this order: it is not shown.
            if (null !== $closure && $closure->startsOn > $latestArrival) {
                $closure = null;
            }

            $groups[] = new ReplenishmentGroup(
                $supplierId,
                (string) $supplier->getName(),
                null !== $supplier->getCurrencyId() ? (int) $supplier->getCurrencyId() : null,
                null !== $supplier->getFreeShippingAmount() ? number_format((float) $supplier->getFreeShippingAmount(), 6, '.', '') : null,
                null !== $supplier->getMinimumOrderAmount() ? number_format((float) $supplier->getMinimumOrderAmount(), 6, '.', '') : null,
                $closure,
                null !== $closure && $closure->startsOn > $today ? $closure->startsOn->modify('-1 day') : null,
                $supplierItems,
            );
        }

        usort($groups, static fn (ReplenishmentGroup $a, ReplenishmentGroup $b): int => strcasecmp((string) $a->supplierName, (string) $b->supplierName) ?: $a->supplierId <=> $b->supplierId);

        if ([] !== $withoutSupplier) {
            usort($withoutSupplier, static fn (ReplenishmentItem $a, ReplenishmentItem $b): int => strcmp($a->ref, $b->ref));
            $groups[] = new ReplenishmentGroup(null, null, null, null, null, null, null, $withoutSupplier);
        }

        return $groups;
    }

    private static function daysBetween(\DateTimeImmutable $from, \DateTimeImmutable $to): int
    {
        return max(0, (int) $from->setTime(0, 0)->diff($to->setTime(0, 0))->days);
    }
}
