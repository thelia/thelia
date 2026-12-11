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

use Thelia\Domain\Purchasing\Enum\SalesForecastMode;
use Thelia\Domain\Purchasing\Exception\InvalidReplenishmentSettingException;
use Thelia\Model\ConfigQuery;

/**
 * The two durations of the replenishment: the past days the sales forecast averages, and the days
 * of sales an order covers once delivered, each from 1 to MAXIMUM_DAYS days. A stored value
 * outside of them, or not a whole number, reads as the default; writing one is refused. And how the
 * sales are forecast, simply or by season: any other stored value reads as simple.
 */
final readonly class ReplenishmentSettings
{
    public const string FORECAST_DAYS = 'replenishment_forecast_days';
    public const string COVERAGE_DAYS = 'replenishment_coverage_days';
    public const string FORECAST_MODE = 'sales_forecast_mode';
    public const string OVERSTOCK_COVERAGE_DAYS = 'overstock_coverage_days';

    public const int DEFAULT_FORECAST_DAYS = 90;
    public const int DEFAULT_COVERAGE_DAYS = 30;
    public const int DEFAULT_OVERSTOCK_COVERAGE_DAYS = 180;

    /** Ten years: past it, a forecast or a coverage means nothing and only slows the screen down. */
    public const int MAXIMUM_DAYS = 3650;

    public function forecastDays(): int
    {
        return self::read(self::FORECAST_DAYS, self::DEFAULT_FORECAST_DAYS);
    }

    public function coverageDays(): int
    {
        return self::read(self::COVERAGE_DAYS, self::DEFAULT_COVERAGE_DAYS);
    }

    /**
     * The days of forecast sales an item may cover before the overstock report lists it, 1 to
     * MAXIMUM_DAYS; a stored value outside of that reads as the default.
     */
    public function overstockCoverageDays(): int
    {
        return self::read(self::OVERSTOCK_COVERAGE_DAYS, self::DEFAULT_OVERSTOCK_COVERAGE_DAYS);
    }

    public function forecastMode(): SalesForecastMode
    {
        $stored = ConfigQuery::read(self::FORECAST_MODE, SalesForecastMode::Simple->value);

        return \is_string($stored) ? SalesForecastMode::tryFrom($stored) ?? SalesForecastMode::Simple : SalesForecastMode::Simple;
    }

    public function saveForecastMode(SalesForecastMode $mode): void
    {
        ConfigQuery::write(self::FORECAST_MODE, $mode->value);
    }

    /**
     * @throws InvalidReplenishmentSettingException a duration under 1 or over MAXIMUM_DAYS days; nothing is written then
     */
    public function save(int $forecastDays, int $coverageDays): void
    {
        self::assertDuration(self::FORECAST_DAYS, $forecastDays);
        self::assertDuration(self::COVERAGE_DAYS, $coverageDays);

        ConfigQuery::write(self::FORECAST_DAYS, (string) $forecastDays);
        ConfigQuery::write(self::COVERAGE_DAYS, (string) $coverageDays);
    }

    private static function read(string $name, int $default): int
    {
        $stored = ConfigQuery::read($name, (string) $default);

        if (!\is_string($stored) || !ctype_digit($stored) || (int) $stored < 1 || (int) $stored > self::MAXIMUM_DAYS) {
            return $default;
        }

        return (int) $stored;
    }

    private static function assertDuration(string $name, int $days): void
    {
        if ($days < 1 || $days > self::MAXIMUM_DAYS) {
            throw new InvalidReplenishmentSettingException(\sprintf('The setting %s takes a number of days from 1 to %d, %d given.', $name, self::MAXIMUM_DAYS, $days), $name);
        }
    }
}
