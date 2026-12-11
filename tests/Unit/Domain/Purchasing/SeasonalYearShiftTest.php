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

namespace Thelia\Tests\Unit\Domain\Purchasing;

use PHPUnit\Framework\TestCase;
use Thelia\Domain\Purchasing\Forecast\SeasonalSalesForecast;

final class SeasonalYearShiftTest extends TestCase
{
    public function testTheYearBeforeStartsOnTheSameDayOfTheCalendarEveryDayOfSeveralYears(): void
    {
        $day = new \DateTimeImmutable('2023-01-01');
        $last = new \DateTimeImmutable('2030-12-31');

        while ($day <= $last) {
            $yearBefore = $day->modify('-'.SeasonalSalesForecast::daysInTheYearBefore($day).' days');
            $expected = '02-29' === $day->format('m-d') ? '02-28' : $day->format('m-d');

            self::assertSame($expected, $yearBefore->format('m-d'), 'The year before '.$day->format('Y-m-d').' starts on '.$yearBefore->format('Y-m-d').'.');
            self::assertSame((int) $day->format('Y') - 1, (int) $yearBefore->format('Y'));

            $day = $day->modify('+1 day');
        }
    }

    public function testTheTwentyEighthOfFebruaryAfterALeapYearLooksBackToTheTwentyEighth(): void
    {
        self::assertSame(366, SeasonalSalesForecast::daysInTheYearBefore(new \DateTimeImmutable('2025-02-28')));
        self::assertSame(366, SeasonalSalesForecast::daysInTheYearBefore(new \DateTimeImmutable('2029-02-28')));
        self::assertSame(365, SeasonalSalesForecast::daysInTheYearBefore(new \DateTimeImmutable('2025-03-01')));
    }
}
