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

namespace Thelia\Tests\Integration\Domain\Purchasing;

use Thelia\Domain\Purchasing\Supplier\LeadTime;
use Thelia\Domain\Purchasing\Supplier\SupplierCalendar;
use Thelia\Test\IntegrationTestCase;

final class SupplierCalendarTest extends IntegrationTestCase
{
    use PurchasingFixtures;

    private SupplierCalendar $calendar;

    protected function setUp(): void
    {
        parent::setUp();
        $this->calendar = new SupplierCalendar();
    }

    public function testAnOrderSentTheDayBeforeTheHolidaysArrivesAfterThem(): void
    {
        $supplier = $this->supplier();
        $this->closure($supplier, '2026-08-01', '2026-08-21');

        $arrival = $this->calendar->arrivalDate($supplier->getId(), new \DateTimeImmutable('2026-07-31 16:45'), new LeadTime(10, true));

        self::assertSame('2026-08-31', $arrival->format('Y-m-d'));
    }

    public function testWithoutClosureTheLeadTimeIsCalendarDays(): void
    {
        $supplier = $this->supplier();

        $arrival = $this->calendar->arrivalDate($supplier->getId(), new \DateTimeImmutable('2026-07-31'), new LeadTime(10, true));

        self::assertSame('2026-08-10', $arrival->format('Y-m-d'));
    }

    public function testAnEmptyLeadTimeGivesBackTheDepartureDay(): void
    {
        $supplier = $this->supplier();
        $this->closure($supplier, '2026-08-01', '2026-08-21');

        $arrival = $this->calendar->arrivalDate($supplier->getId(), new \DateTimeImmutable('2026-07-31'), LeadTime::resolve(null, null));

        self::assertSame('2026-07-31', $arrival->format('Y-m-d'));
    }

    public function testAnEmptyLeadTimeDuringAClosureArrivesOnTheFirstDayOpen(): void
    {
        $supplier = $this->supplier();
        $this->closure($supplier, '2026-08-01', '2026-08-21');

        $zero = $this->calendar->arrivalDate($supplier->getId(), new \DateTimeImmutable('2026-08-10'), LeadTime::resolve(null, null));
        $one = $this->calendar->arrivalDate($supplier->getId(), new \DateTimeImmutable('2026-08-10'), new LeadTime(1, true));

        self::assertSame('2026-08-22', $one->format('Y-m-d'));
        self::assertSame('2026-08-22', $zero->format('Y-m-d'), 'a closed supplier delivers nothing during its closure');
    }

    public function testADepartureDuringAClosureOnlyCountsTheDaysLeftAfterIt(): void
    {
        $supplier = $this->supplier();
        $this->closure($supplier, '2026-08-01', '2026-08-21');

        $arrival = $this->calendar->arrivalDate($supplier->getId(), new \DateTimeImmutable('2026-08-10'), new LeadTime(3, true));

        self::assertSame('2026-08-24', $arrival->format('Y-m-d'));
    }

    public function testOverlappingClosuresDoNotSkipTheSameDaysTwice(): void
    {
        $supplier = $this->supplier();
        $this->closure($supplier, '2026-08-01', '2026-08-10');
        $this->closure($supplier, '2026-08-05', '2026-08-21');

        $arrival = $this->calendar->arrivalDate($supplier->getId(), new \DateTimeImmutable('2026-07-31'), new LeadTime(10, true));

        self::assertSame('2026-08-31', $arrival->format('Y-m-d'));
        $next = $this->calendar->nextClosure($supplier->getId(), new \DateTimeImmutable('2026-07-31'));
        self::assertNotNull($next);
        self::assertSame('2026-08-01', $next->startsOn->format('Y-m-d'));
        self::assertSame('2026-08-21', $next->endsOn->format('Y-m-d'));
    }

    public function testAProlongedIntervalCanMeetASecondClosure(): void
    {
        $supplier = $this->supplier();
        $this->closure($supplier, '2026-08-01', '2026-08-21');
        $this->closure($supplier, '2026-08-25', '2026-08-26');

        $arrival = $this->calendar->arrivalDate($supplier->getId(), new \DateTimeImmutable('2026-07-31'), new LeadTime(10, true));

        self::assertSame('2026-09-02', $arrival->format('Y-m-d'));
    }

    public function testAClosureOverBeforeTheDepartureChangesNothing(): void
    {
        $supplier = $this->supplier();
        $this->closure($supplier, '2026-07-01', '2026-07-20');

        $arrival = $this->calendar->arrivalDate($supplier->getId(), new \DateTimeImmutable('2026-07-31'), new LeadTime(10, true));

        self::assertSame('2026-08-10', $arrival->format('Y-m-d'));
        self::assertNull($this->calendar->nextClosure($supplier->getId(), new \DateTimeImmutable('2026-07-31')));
    }

    public function testTheClosuresOfAnotherSupplierAreIgnored(): void
    {
        $supplier = $this->supplier();
        $this->closure($this->supplier(), '2026-08-01', '2026-08-21');

        $arrival = $this->calendar->arrivalDate($supplier->getId(), new \DateTimeImmutable('2026-07-31'), new LeadTime(10, true));

        self::assertSame('2026-08-10', $arrival->format('Y-m-d'));
    }

    public function testSeveralLeadTimesKeepTheirKeys(): void
    {
        $supplier = $this->supplier();
        $this->closure($supplier, '2026-08-01', '2026-08-21');

        $arrivals = $this->calendar->arrivalDates($supplier->getId(), new \DateTimeImmutable('2026-07-31'), [
            'own' => LeadTime::resolve(1, 10),
            'supplier' => LeadTime::resolve(null, 10),
            7 => LeadTime::resolve(null, null),
        ]);

        self::assertSame(['own', 'supplier', 7], array_keys($arrivals));
        self::assertSame('2026-08-22', $arrivals['own']->format('Y-m-d'));
        self::assertSame('2026-08-31', $arrivals['supplier']->format('Y-m-d'));
        self::assertSame('2026-07-31', $arrivals[7]->format('Y-m-d'));
    }
}
