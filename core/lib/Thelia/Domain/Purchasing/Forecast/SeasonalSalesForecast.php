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

namespace Thelia\Domain\Purchasing\Forecast;

use Propel\Runtime\ActiveQuery\Criteria;
use Thelia\Domain\Purchasing\Enum\SalesForecastMode;
use Thelia\Domain\Purchasing\Replenishment\ReplenishmentSettings;
use Thelia\Model\Map\ProductSaleElementsTableMap;
use Thelia\Model\ProductSaleElementsQuery;

/**
 * The sales of the same period a year earlier, scaled by how the activity moved since: for an item
 * whose sales follow the seasons, the average of the last days misses the season to come.
 *
 * The period forecast starts today and lasts the horizon of the item, a year at most; a year earlier is 365 days
 * back, or 366 when a 29th of February lies in the year: the period of last year starts on the
 * same day of the calendar and keeps its length. Its sales per day are multiplied by the trend:
 * the sales of the last TREND_DAYS days over those of the same days a year earlier, kept between
 * LOWEST_TREND and HIGHEST_TREND so that a single peak or gap does not swing the order.
 *
 * An item whose product did not exist yet when the trend period of last year started (a year and
 * TREND_DAYS days ago), or that sold nothing in one of the two periods of last year, keeps the
 * simple forecast, with the reason why: days before the product existed sold nothing, and would
 * swell the trend.
 */
final readonly class SeasonalSalesForecast implements SalesForecastInterface
{
    public const int TREND_DAYS = 90;
    public const float LOWEST_TREND = 0.5;
    public const float HIGHEST_TREND = 2.0;

    /** The product of the item was created after the trend period of last year started. */
    public const string NEW_ARTICLE = 'new_article';

    /** Nothing sold in the period forecast, a year earlier. */
    public const string NO_SALES_SAME_PERIOD_LAST_YEAR = 'no_sales_same_period_last_year';

    /** Nothing sold in the last TREND_DAYS days, a year earlier: no trend to measure. */
    public const string NO_SALES_TREND_PERIOD_LAST_YEAR = 'no_sales_trend_period_last_year';

    private const int BATCH = 5000;

    public function __construct(
        private ReplenishmentSettings $settings,
        private SoldQuantityReader $soldQuantities,
    ) {
    }

    public function forecast(array $horizonDaysByPseId, \DateTimeImmutable $today): array
    {
        if ([] === $horizonDaysByPseId) {
            return [];
        }

        $today = $today->setTime(0, 0);
        $yearDays = self::daysInTheYearBefore($today);
        $yearAgo = $today->modify(\sprintf('-%d days', $yearDays));
        // Past a year, the days of last year are days still to come, which sold nothing yet: the
        // period of last year stops at today, whatever horizon is asked.
        $horizonDaysByPseId = array_map(static fn (int $horizon): int => min(max(1, $horizon), $yearDays), $horizonDaysByPseId);
        $longest = max($horizonDaysByPseId);
        $simpleDays = $this->settings->forecastDays();
        $ids = array_keys($horizonDaysByPseId);

        $trendPeriodLastYear = SimpleSalesForecast::lastDays(self::TREND_DAYS, $yearAgo);

        // The periods of the simple forecast and of last year in the same query.
        $sold = $this->soldQuantities->sold(
            $ids,
            [
                'simple' => SimpleSalesForecast::lastDays($simpleDays, $today),
                'recent' => SimpleSalesForecast::lastDays(self::TREND_DAYS, $today),
                'recent_last_year' => $trendPeriodLastYear,
            ],
            [$yearAgo, $yearAgo->modify(\sprintf('+%d days', $longest))],
        );
        $newArticles = $this->newArticles($ids, $trendPeriodLastYear[0]);
        $forecasts = [];

        foreach ($horizonDaysByPseId as $id => $horizon) {
            $samePeriodLastYear = $sold->overFirstDays($id, $horizon);
            $trendPeriodLastYear = $sold->in($id, 'recent_last_year');

            $fallbackReason = match (true) {
                isset($newArticles[$id]) => self::NEW_ARTICLE,
                $samePeriodLastYear <= 0.0 => self::NO_SALES_SAME_PERIOD_LAST_YEAR,
                $trendPeriodLastYear <= 0.0 => self::NO_SALES_TREND_PERIOD_LAST_YEAR,
                default => null,
            };

            if (null !== $fallbackReason) {
                $forecasts[$id] = new SalesForecast(max(0.0, $sold->in($id, 'simple') / $simpleDays), SalesForecastMode::Simple, $fallbackReason);

                continue;
            }

            $trend = min(self::HIGHEST_TREND, max(self::LOWEST_TREND, $sold->in($id, 'recent') / $trendPeriodLastYear));
            $forecasts[$id] = new SalesForecast($samePeriodLastYear / $horizon * $trend, SalesForecastMode::Seasonal);
        }

        return $forecasts;
    }

    /**
     * 366 when a 29th of February lies between the day 365 days ago and today, both included,
     * 365 otherwise: the year before then starts on the same day of the calendar. A year is
     * counted in days, never by the calendar: a day back from the 29th of February does not exist.
     */
    public static function daysInTheYearBefore(\DateTimeImmutable $today): int
    {
        $today = $today->setTime(0, 0);
        $earliest = $today->modify('-365 days');

        foreach (array_unique([(int) $earliest->format('Y'), (int) $today->format('Y')]) as $year) {
            if (!checkdate(2, 29, $year)) {
                continue;
            }

            $leapDay = $today->setDate($year, 2, 29);

            if ($leapDay >= $earliest && $leapDay <= $today) {
                return 366;
            }
        }

        return 365;
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, true> the items whose product was created on the day given or after it
     */
    private function newArticles(array $ids, \DateTimeImmutable $since): array
    {
        $newArticles = [];

        foreach (array_chunk($ids, self::BATCH) as $batch) {
            /** @var list<int|string> $found */
            $found = ProductSaleElementsQuery::create()
                ->filterById($batch, Criteria::IN)
                ->useProductQuery()
                    ->filterByCreatedAt($since, Criteria::GREATER_EQUAL)
                ->endUse()
                ->select([ProductSaleElementsTableMap::COL_ID])
                ->find()
                ->getData();

            foreach ($found as $id) {
                $newArticles[(int) $id] = true;
            }
        }

        return $newArticles;
    }
}
