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

use Propel\Runtime\ActiveQuery\Criteria;
use Thelia\Domain\Purchasing\Forecast\SalesForecastInterface;
use Thelia\Domain\Purchasing\Supplier\LeadTime;
use Thelia\Domain\Purchasing\Supplier\OrderingSupplierResolver;
use Thelia\Domain\Purchasing\Supplier\SupplierCalendar;
use Thelia\Domain\Purchasing\SupplierOrder\ExpectedQuantity;
use Thelia\Domain\Purchasing\SupplierOrder\ExpectedQuantityReader;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderService;
use Thelia\Model\ProductSaleElementsSupplier;
use Thelia\Model\ProductSaleElementsSupplierQuery;
use Thelia\Model\Supplier;

/**
 * What to order again, from whom and how much, computed when asked.
 *
 * An item is to order when its stock plus what is expected is at or under its low stock
 * threshold, or does not cover the sales forecast until an order placed today arrives. What the
 * drafts hold does not count there, as nothing is ordered yet: an item the drafts cover stays
 * listed, with a quantity of zero. The arrival counts the lead time from the day after, the
 * closures of the supplier skipped.
 *
 * The quantity covers the sales until the arrival and over the coverage days after it, less the
 * stock and what is expected; at least what brings them back above the threshold. It is raised to
 * the minimum of the supplier, then rounded up to its pack, the need never rounded before.
 *
 * Left out: the products off line, the bundles and the virtual products, the items ordered from
 * the supplier at each sale, and the items with no supplier to order from when one of their
 * suppliers is marked not to order from again. An item whose suppliers are all inactive, or that
 * has none, goes in the group without a supplier.
 */
final readonly class ReplenishmentCalculator
{
    private const int BATCH = 5000;

    public function __construct(
        private ReplenishmentCandidateReader $candidates,
        private OrderingSupplierResolver $resolver,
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

        /** @var array<int, array{candidate: ReplenishmentCandidate, link: ProductSaleElementsSupplier|null, expected: ExpectedQuantity}> $rows */
        $rows = [];

        foreach (array_chunk($this->candidates->candidates(), self::BATCH) as $batch) {
            $ids = array_map(static fn (ReplenishmentCandidate $candidate): int => $candidate->productSaleElementsId, $batch);
            $links = $this->resolver->forSaleElements($ids);
            $expected = $this->expectedQuantities->forSaleElements($ids);

            foreach ($batch as $candidate) {
                $id = $candidate->productSaleElementsId;
                $link = $links[$id] ?? null;

                if (null === $link && $candidate->hasDoNotReorder) {
                    continue;
                }

                if (null !== $supplierId && $link?->getSupplierId() !== $supplierId) {
                    continue;
                }

                $rows[$id] = ['candidate' => $candidate, 'link' => $link, 'expected' => $expected[$id]];
            }
        }

        [$leadTimes, $arrivals] = $this->arrivals($rows, $today);

        $horizons = [];

        foreach ($arrivals as $id => $arrival) {
            $horizons[$id] = self::daysBetween($today, $arrival) + $coverageDays;
        }

        $forecasts = $this->forecast->forecast($horizons, $today);
        $proposals = [];

        foreach ($rows as $id => ['candidate' => $candidate, 'link' => $link, 'expected' => $expected]) {
            $forecast = $forecasts[$id];
            $daysToArrival = self::daysBetween($today, $arrivals[$id]);
            // A draft is not ordered yet: it does not stop an item from being to order, it only
            // lowers the quantity proposed, and the item stays on the screen with its draft.
            $ordered = $candidate->stock + $expected->total - $expected->inDraft;

            if ($ordered > $candidate->threshold && $ordered >= $forecast->perDay * $daysToArrival) {
                continue;
            }

            $minimum = null !== $link?->getMinimumQuantity() ? (float) $link->getMinimumQuantity() : null;
            $pack = null !== $link?->getPackQuantity() ? (float) $link->getPackQuantity() : null;
            $need = $forecast->perDay * ($daysToArrival + $coverageDays);
            $quantity = self::proposedQuantity($need, $candidate->stock, $expected->total, $candidate->threshold, $minimum, $pack, $candidate->quantityDecimals);

            if ($quantity <= ExpectedQuantityReader::NOTHING && $expected->inDraft <= ExpectedQuantityReader::NOTHING) {
                continue;
            }

            $proposals[$id] = [
                'link' => $link,
                'expected' => $expected,
                'need' => $need,
                'quantity' => $quantity,
                'minimum' => $minimum,
                'pack' => $pack,
            ];
        }

        $linkedSuppliers = $this->linkedSuppliers(array_keys($proposals));
        $items = [];

        foreach ($proposals as $id => $proposal) {
            $link = $proposal['link'];
            $candidate = $rows[$id]['candidate'];
            $items[$id] = new ReplenishmentItem(
                $id,
                $candidate->productId,
                $candidate->ref,
                $candidate->stock,
                $candidate->threshold,
                $proposal['expected'],
                $forecasts[$id],
                $leadTimes[$id],
                $arrivals[$id],
                $proposal['need'],
                $proposal['quantity'],
                $proposal['minimum'],
                $proposal['pack'],
                $link?->getSupplierRef(),
                null !== $link?->getPrice() ? number_format((float) $link->getPrice(), 6, '.', '') : null,
                $linkedSuppliers[$id] ?? [],
            );
        }

        return new ReplenishmentPlan(
            $today,
            $this->settings->forecastDays(),
            $coverageDays,
            $this->groups($items, $rows, $today),
        );
    }

    /**
     * What to order of an item: what covers the need beyond the stock and what is expected, at least
     * what brings them above the threshold, raised to the minimum then rounded up to the pack. The
     * need is never rounded first: a stock sold by weight keeps its decimals. Without a pack, the
     * quantity is rounded up to the decimals the stock is counted in, when they are given.
     *
     * @param int|null $quantityDecimals the decimals of the stock; null: no rounding without a pack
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

        if ((null === $pack || $pack <= 0) && null !== $quantityDecimals) {
            $scale = 10 ** max(0, $quantityDecimals);
            $quantity = ceil(round($quantity * $scale, 6)) / $scale;
        }

        return $quantity;
    }

    /**
     * @param array<int, array{candidate: ReplenishmentCandidate, link: ProductSaleElementsSupplier|null, expected: ExpectedQuantity}> $rows
     *
     * @return array{0: array<int, LeadTime>, 1: array<int, \DateTimeImmutable>} the lead time and the arrival of each row
     */
    private function arrivals(array $rows, \DateTimeImmutable $today): array
    {
        $leadTimes = [];
        $bySupplier = [];

        foreach ($rows as $id => ['link' => $link]) {
            $supplier = $link?->getSupplier();

            if (null === $link || null === $supplier) {
                $leadTimes[$id] = new LeadTime(0, false);

                continue;
            }

            $leadTimes[$id] = LeadTime::resolve($link->getLeadTimeDays(), $supplier->getLeadTimeDays());
            $bySupplier[(int) $supplier->getId()][$id] = $leadTimes[$id];
        }

        $arrivals = [];

        foreach ($leadTimes as $id => $leadTime) {
            $arrivals[$id] = $today;
        }

        foreach ($bySupplier as $supplierId => $supplierLeadTimes) {
            foreach ($this->calendar->arrivalDates($supplierId, $today, $supplierLeadTimes) as $id => $arrival) {
                $arrivals[$id] = $arrival;
            }
        }

        return [$leadTimes, $arrivals];
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, array<int, string>> the active suppliers still ordered from, by item then supplier id, the ordering one first
     */
    private function linkedSuppliers(array $ids): array
    {
        $linked = [];

        foreach (array_chunk($ids, self::BATCH) as $batch) {
            $links = ProductSaleElementsSupplierQuery::create()
                ->filterByProductSaleElementsId($batch, Criteria::IN)
                ->filterByDoNotReorder(0)
                ->useSupplierQuery()
                    ->filterByActive(1)
                ->endUse()
                ->joinWithSupplier()
                ->orderByProductSaleElementsId()
                ->orderByIsMain(Criteria::DESC)
                ->orderByPosition()
                ->orderById()
                ->find();

            foreach ($links as $link) {
                $linked[(int) $link->getProductSaleElementsId()][(int) $link->getSupplierId()] = (string) $link->getSupplier()?->getName();
            }
        }

        return $linked;
    }

    /**
     * @param array<int, ReplenishmentItem>                                                                                            $items
     * @param array<int, array{candidate: ReplenishmentCandidate, link: ProductSaleElementsSupplier|null, expected: ExpectedQuantity}> $rows
     *
     * @return list<ReplenishmentGroup>
     */
    private function groups(array $items, array $rows, \DateTimeImmutable $today): array
    {
        /** @var array<int, array{supplier: Supplier, items: list<ReplenishmentItem>}> $bySupplier */
        $bySupplier = [];
        $withoutSupplier = [];

        foreach ($items as $id => $item) {
            $supplier = $rows[$id]['link']?->getSupplier();

            if (null === $supplier) {
                $withoutSupplier[] = $item;

                continue;
            }

            $bySupplier[(int) $supplier->getId()]['supplier'] = $supplier;
            $bySupplier[(int) $supplier->getId()]['items'][] = $item;
        }

        $groups = [];

        foreach ($bySupplier as $supplierId => ['supplier' => $supplier, 'items' => $supplierItems]) {
            usort($supplierItems, static fn (ReplenishmentItem $a, ReplenishmentItem $b): int => strcmp($a->ref, $b->ref));

            $latestArrival = max(array_map(static fn (ReplenishmentItem $item): \DateTimeImmutable => $item->arrivalOn, $supplierItems));
            $closure = $this->calendar->nextClosure($supplierId, $today);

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
