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
 * The forecast the shop chose in its setting `sales_forecast_mode`, read once per forecast.
 */
final readonly class ConfiguredSalesForecast implements SalesForecastInterface
{
    public function __construct(
        private ReplenishmentSettings $settings,
        private SimpleSalesForecast $simple,
        private SeasonalSalesForecast $seasonal,
    ) {
    }

    public function forecast(array $horizonDaysByPseId, \DateTimeImmutable $today): array
    {
        return match ($this->settings->forecastMode()) {
            SalesForecastMode::Seasonal => $this->seasonal->forecast($horizonDaysByPseId, $today),
            SalesForecastMode::Simple => $this->simple->forecast($horizonDaysByPseId, $today),
        };
    }
}
