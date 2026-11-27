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

namespace Thelia\Tests\Unit\Domain\Search\Log;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Thelia\Domain\Search\Log\Statistics\SearchLogFilter;

final class SearchLogFilterTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function periods(): iterable
    {
        yield 'a week' => ['2026-11-13 12:00:00', '2026-11-20 12:00:00', '2026-11-06 12:00:00'];
        yield 'March, 31 days, after a February of 28' => ['2026-03-01 00:00:00', '2026-04-01 00:00:00', '2026-01-29 00:00:00'];
        yield 'February, 28 days, after a January of 31' => ['2026-02-01 00:00:00', '2026-03-01 00:00:00', '2026-01-04 00:00:00'];
        yield 'a year over a leap day' => ['2028-01-01 00:00:00', '2029-01-01 00:00:00', '2026-12-31 00:00:00'];
    }

    #[DataProvider('periods')]
    public function testThePreviousPeriodLastsAsLongAsThePeriod(string $from, string $to, string $previousFrom): void
    {
        $utc = new \DateTimeZone('UTC');
        $filter = new SearchLogFilter(new \DateTimeImmutable($from, $utc), new \DateTimeImmutable($to, $utc));

        self::assertSame($previousFrom, $filter->previousPeriodStart()->format('Y-m-d H:i:s'));
        self::assertSame(
            $filter->to->getTimestamp() - $filter->from->getTimestamp(),
            $filter->from->getTimestamp() - $filter->previousPeriodStart()->getTimestamp(),
        );
    }
}
