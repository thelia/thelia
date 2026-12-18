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

namespace Thelia\Domain\Order\Statistics;

use Symfony\Component\Clock\Clock;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Service\ResetInterface;
use Thelia\Core\Event\Order\OrderEditEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Model\Order;
use Thelia\Model\OrderQuery;

/**
 * Keeps what the paid orders of each month add up to, once the month is over, so that a period
 * of a year is read from twelve kept months instead of from every order line of the year.
 *
 * A period is cut into the months it covers whole and the clock has left, read from the cache,
 * and what remains (the current month, the days of a month it covers in part), summed in the
 * database once a request. A month is forgotten whenever an order invoiced in it is saved or
 * deleted ({@see Order::postSave()}), or its lines are edited (`ORDER_AFTER_EDIT`, which also drops
 * what the request already summed); a row written
 * straight in the database, which no model sees, is counted again when the month expires.
 *
 * {@see OrderQuery::getSaleStats()} is static and reaches the cache through {@see active()}: the
 * service of the running kernel, set when the kernel boots. Without one (no kernel booted), every
 * period is summed in the database, as before.
 */
final class SaleTotalsCache implements ResetInterface, EventSubscriberInterface
{
    /**
     * A month is read again after a day at most, whatever wrote its orders.
     */
    public const MONTH_LIFETIME = 86400;

    private static ?self $active = null;

    /**
     * The periods already summed in this request, by period, paid statuses and write generation of the orders.
     * Held by the class, not by the instance: the kernel resets the instance of its container between two
     * requests of a worker, which may not be the one {@see active()} holds.
     *
     * @var array<string, SaleTotals>
     */
    private static array $summedInThisRequest = [];

    public function __construct(
        #[Autowire(service: 'thelia.cache.sale_totals')]
        private readonly CacheInterface $months,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            TheliaEvents::BOOT => ['activate', 128],
            TheliaEvents::ORDER_AFTER_EDIT => ['forgetTheMonthOfTheEditedOrder', 0],
        ];
    }

    public static function active(): ?self
    {
        return self::$active;
    }

    public function activate(): void
    {
        self::$active = $this;
    }

    /**
     * The editor writes the lines of the order without saving the order, so the write generation that keys
     * what this request already summed does not move: the sums of the request are dropped too.
     */
    public function forgetTheMonthOfTheEditedOrder(OrderEditEvent $event): void
    {
        $this->forgetTheMonthOf($event->getOrder()->getInvoiceDate());
        $this->reset();
    }

    /**
     * Drops the month the invoice date falls in, if it is a month the clock has left: the current
     * month is never kept.
     */
    public function forgetTheMonthOf(?\DateTimeInterface $invoiceDate): void
    {
        if (null === $invoiceDate) {
            return;
        }

        $month = self::firstDayOfTheMonthOf($invoiceDate);

        if ($month->format('Y-m') < $this->currentMonth()) {
            $this->months->delete(self::keyOf($month));
        }
    }

    /**
     * @param list<int> $paidStatusIds
     */
    public function totalsBetween(\DateTimeInterface $firstDay, \DateTimeInterface $lastDay, array $paidStatusIds): SaleTotals
    {
        $cursor = \DateTimeImmutable::createFromInterface($firstDay)->setTime(0, 0);
        $end = \DateTimeImmutable::createFromInterface($lastDay)->setTime(0, 0);
        $currentMonth = $this->currentMonth();

        $totals = new SaleTotals();
        /** @var list<\DateTimeImmutable> $months */
        $months = [];
        /** @var list<array{\DateTimeImmutable, \DateTimeImmutable}> $daysLeft */
        $daysLeft = [];

        while ($cursor <= $end) {
            $month = self::firstDayOfTheMonthOf($cursor);
            $lastDayOfTheMonth = $month->modify('last day of this month');

            if ($cursor == $month && $lastDayOfTheMonth <= $end && $month->format('Y-m') < $currentMonth) {
                $months[] = $month;
                $cursor = $lastDayOfTheMonth->modify('+1 day');

                continue;
            }

            $until = min($lastDayOfTheMonth, $end);
            $previous = array_key_last($daysLeft);

            if (null !== $previous && $daysLeft[$previous][1]->modify('+1 day') == $cursor) {
                $daysLeft[$previous][1] = $until;
            } else {
                $daysLeft[] = [$cursor, $until];
            }

            $cursor = $until->modify('+1 day');
        }

        foreach ($this->months($months, $paidStatusIds) as $monthTotals) {
            $totals = $totals->plus($monthTotals);
        }

        foreach ($daysLeft as [$from, $until]) {
            $totals = $totals->plus($this->summedOnce($from, $until, $paidStatusIds));
        }

        return $totals;
    }

    public function reset(): void
    {
        self::$summedInThisRequest = [];
    }

    /**
     * The kept months, and the ones not kept yet summed in one statement grouped by month and kept.
     *
     * @param list<\DateTimeImmutable> $months
     * @param list<int>                $paidStatusIds
     *
     * @return list<SaleTotals>
     */
    private function months(array $months, array $paidStatusIds): array
    {
        $totals = [];
        $missing = [];

        foreach ($months as $month) {
            $kept = $this->months->get(self::keyOf($month), static function (ItemInterface $item, bool &$save): mixed {
                $save = false;

                return null;
            });

            // Kept while other statuses counted as paid: the month counted other orders.
            if (\is_array($kept) && ($kept['paidStatusIds'] ?? null) === $paidStatusIds) {
                $totals[] = SaleTotals::fromArray($kept['totals']);
            } else {
                $missing[] = $month;
            }
        }

        if ([] === $missing) {
            return $totals;
        }

        $summed = OrderQuery::saleTotalsByMonth($missing[0], end($missing)->modify('last day of this month'), $paidStatusIds);

        foreach ($missing as $month) {
            $monthTotals = $summed[$month->format('Y-m')] ?? new SaleTotals();
            $entry = ['paidStatusIds' => $paidStatusIds, 'totals' => $monthTotals->toArray()];

            $this->months->delete(self::keyOf($month));
            $this->months->get(self::keyOf($month), static function (ItemInterface $item) use ($entry): array {
                $item->expiresAfter(self::MONTH_LIFETIME);

                return $entry;
            });
            $totals[] = $monthTotals;
        }

        return $totals;
    }

    /**
     * @param list<int> $paidStatusIds
     */
    private function summedOnce(\DateTimeImmutable $from, \DateTimeImmutable $until, array $paidStatusIds): SaleTotals
    {
        $key = implode('|', [$from->format('Y-m-d'), $until->format('Y-m-d'), implode(',', $paidStatusIds), Order::writeGeneration()]);

        return self::$summedInThisRequest[$key] ??= OrderQuery::saleTotalsBetween($from, $until, $paidStatusIds);
    }

    /**
     * The current month of the shop (`Y-m`), on the calendar of its time zone whatever the zone of the clock:
     * months are compared as the invoice dates are stored, in local time.
     */
    private function currentMonth(): string
    {
        return Clock::get()->now()->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m');
    }

    private static function firstDayOfTheMonthOf(\DateTimeInterface $day): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($day)->modify('first day of this month')->setTime(0, 0);
    }

    private static function keyOf(\DateTimeImmutable $month): string
    {
        return 'month_'.$month->format('Y-m');
    }
}
