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

use Propel\Runtime\ActiveQuery\Criteria;
use Thelia\Model\SupplierClosureQuery;

/**
 * Dates of arrival of the goods of a supplier. The lead time counts calendar days from
 * the day after the departure and skips every day the supplier is closed: an order sent
 * on 31 July to a supplier closed from 1 to 21 August with a lead time of 10 days
 * arrives on 31 August. A lead time of zero gives back the departure day.
 *
 * Every caller (supplier orders, replenishment, orders at each sale) goes through this
 * class: nobody counts a lead time by itself. The closures are read once per call.
 */
final readonly class SupplierCalendar
{
    public function arrivalDate(int $supplierId, \DateTimeImmutable $departure, LeadTime $leadTime): \DateTimeImmutable
    {
        return $this->arrivalDates($supplierId, $departure, [$leadTime])[0];
    }

    /**
     * @template TKey of array-key
     *
     * @param array<TKey, LeadTime> $leadTimes
     *
     * @return array<TKey, \DateTimeImmutable> the arrival date of each lead time, under its key
     */
    public function arrivalDates(int $supplierId, \DateTimeImmutable $departure, array $leadTimes): array
    {
        $departureDay = self::day($departure);
        $closures = $this->closures($supplierId, $departureDay);

        $arrivals = [];

        foreach ($leadTimes as $key => $leadTime) {
            $arrivals[$key] = self::countDays($departureDay, $leadTime->days, $closures);
        }

        return $arrivals;
    }

    /**
     * The dates of arrival of goods no supplier is known for: calendar days, no closure to skip.
     *
     * @template TKey of array-key
     *
     * @param array<TKey, LeadTime> $leadTimes
     *
     * @return array<TKey, \DateTimeImmutable> the arrival date of each lead time, under its key
     */
    public function arrivalDatesWithoutSupplier(\DateTimeImmutable $departure, array $leadTimes): array
    {
        $departureDay = self::day($departure);

        return array_map(static fn (LeadTime $leadTime): \DateTimeImmutable => self::countDays($departureDay, $leadTime->days, []), $leadTimes);
    }

    /**
     * The closure in progress on the day, else the next one; overlapping closures come
     * back as one period.
     */
    public function nextClosure(int $supplierId, \DateTimeImmutable $from): ?SupplierClosurePeriod
    {
        return $this->closures($supplierId, self::day($from))[0] ?? null;
    }

    /**
     * @param list<SupplierClosurePeriod> $closures sorted, merged
     */
    private static function countDays(\DateTimeImmutable $departure, int $days, array $closures): \DateTimeImmutable
    {
        $day = $departure;
        $remaining = $days;
        $index = 0;
        $count = \count($closures);

        // No lead time: the goods come the same day, unless the supplier is closed that day; then
        // on its first day open, as a lead time of one day counted from the departure would give.
        if ($remaining <= 0) {
            foreach ($closures as $closure) {
                if ($closure->contains($day)) {
                    return $closure->endsOn->modify('+1 day');
                }
            }

            return $day;
        }

        while ($remaining > 0) {
            $day = $day->modify('+1 day');

            while ($index < $count && $closures[$index]->endsOn < $day) {
                ++$index;
            }

            if ($index < $count && $closures[$index]->contains($day)) {
                // Jump to the last day of the closure: none of its days count.
                $day = $closures[$index]->endsOn;

                continue;
            }

            --$remaining;
        }

        return $day;
    }

    /**
     * The closures of the supplier that are not over on the day, sorted and merged.
     *
     * @return list<SupplierClosurePeriod>
     */
    private function closures(int $supplierId, \DateTimeImmutable $from): array
    {
        $rows = SupplierClosureQuery::create()
            ->filterBySupplierId($supplierId)
            ->filterByEndsOn($from->format('Y-m-d'), Criteria::GREATER_EQUAL)
            ->orderByStartsOn()
            ->orderByEndsOn()
            ->find();

        $periods = [];

        foreach ($rows as $row) {
            $startsOn = self::day($row->getStartsOn());
            $endsOn = self::day($row->getEndsOn());

            if ($endsOn < $startsOn) {
                continue;
            }

            $last = array_key_last($periods);

            // A closure that overlaps the previous one, or starts the day after it ends,
            // extends it: the same days are never skipped twice.
            if (null !== $last && $startsOn <= $periods[$last]->endsOn->modify('+1 day')) {
                if ($endsOn > $periods[$last]->endsOn) {
                    $periods[$last] = new SupplierClosurePeriod($periods[$last]->startsOn, $endsOn);
                }

                continue;
            }

            $periods[] = new SupplierClosurePeriod($startsOn, $endsOn);
        }

        return $periods;
    }

    private static function day(?\DateTimeInterface $date): \DateTimeImmutable
    {
        return new \DateTimeImmutable(($date ?? new \DateTimeImmutable())->format('Y-m-d'));
    }
}
