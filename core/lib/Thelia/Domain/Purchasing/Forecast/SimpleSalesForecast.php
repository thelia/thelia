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

use Thelia\Domain\Purchasing\Enum\SalesForecastMode;
use Thelia\Domain\Purchasing\Replenishment\ReplenishmentSettings;

/**
 * The average daily sales of the last `replenishment_forecast_days` days, today included, whatever
 * the horizon: what sold lately sells on.
 *
 * The sales counted are those of SoldQuantityReader: paid orders, components of bundles included,
 * sales of a sale unit with a stock of its own left out.
 */
final readonly class SimpleSalesForecast implements SalesForecastInterface
{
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

        $days = $this->settings->forecastDays();
        $sold = $this->soldQuantities->sold(array_keys($horizonDaysByPseId), ['recent' => self::lastDays($days, $today)]);
        $forecasts = [];

        foreach (array_keys($horizonDaysByPseId) as $id) {
            $forecasts[$id] = new SalesForecast(max(0.0, $sold->in($id, 'recent') / $days), SalesForecastMode::Simple);
        }

        return $forecasts;
    }

    /**
     * The last $days days, today included.
     *
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable}
     */
    public static function lastDays(int $days, \DateTimeImmutable $today): array
    {
        $end = $today->setTime(0, 0)->modify('+1 day');

        return [$end->modify(\sprintf('-%d days', $days)), $end];
    }
}
