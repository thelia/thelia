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
 * outside of them, or not a whole number, reads as the default; writing one is refused. The lead
 * time counted for a supplier link when neither the link nor the supplier has one, from 0 to
 * MAXIMUM_DAYS days: zero is the delivery the same day. The safety days, from 0 to MAXIMUM_DAYS
 * days, zero by default. And how the sales are forecast, simply or by season: any other stored
 * value reads as simple.
 */
final readonly class ReplenishmentSettings
{
    public const string FORECAST_DAYS = 'replenishment_forecast_days';
    public const string COVERAGE_DAYS = 'replenishment_coverage_days';
    public const string FORECAST_MODE = 'sales_forecast_mode';
    public const string OVERSTOCK_COVERAGE_DAYS = 'overstock_coverage_days';
    public const string DEFAULT_LEAD_TIME_DAYS = 'replenishment_default_lead_time_days';
    public const string SAFETY_DAYS = 'replenishment_safety_days';

    public const int DEFAULT_FORECAST_DAYS = 90;
    public const int DEFAULT_COVERAGE_DAYS = 30;
    public const int DEFAULT_OVERSTOCK_COVERAGE_DAYS = 180;
    public const int STANDARD_DEFAULT_LEAD_TIME_DAYS = 7;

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

    /**
     * The lead time counted, in days, for a supplier link when neither the link nor the supplier
     * has one; a stored value outside of 0 to MAXIMUM_DAYS reads as STANDARD_DEFAULT_LEAD_TIME_DAYS.
     */
    public function defaultLeadTimeDays(): int
    {
        return self::read(self::DEFAULT_LEAD_TIME_DAYS, self::STANDARD_DEFAULT_LEAD_TIME_DAYS, 0);
    }

    /** 0 to MAXIMUM_DAYS; a stored value outside of that reads as 0. */
    public function safetyDays(): int
    {
        return self::read(self::SAFETY_DAYS, 0, 0);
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
     * @param int|null $defaultLeadTimeDays null: left as it is
     * @param int|null $safetyDays          null: left as it is
     *
     * @throws InvalidReplenishmentSettingException a duration under 1 or over MAXIMUM_DAYS days, or a default lead time or safety days under 0 or over MAXIMUM_DAYS days; nothing is written then
     */
    public function save(int $forecastDays, int $coverageDays, ?int $defaultLeadTimeDays = null, ?int $safetyDays = null): void
    {
        self::assertDuration(self::FORECAST_DAYS, $forecastDays);
        self::assertDuration(self::COVERAGE_DAYS, $coverageDays);

        if (null !== $defaultLeadTimeDays) {
            self::assertDuration(self::DEFAULT_LEAD_TIME_DAYS, $defaultLeadTimeDays, 0);
        }

        if (null !== $safetyDays) {
            self::assertDuration(self::SAFETY_DAYS, $safetyDays, 0);
        }

        ConfigQuery::write(self::FORECAST_DAYS, (string) $forecastDays);
        ConfigQuery::write(self::COVERAGE_DAYS, (string) $coverageDays);

        if (null !== $defaultLeadTimeDays) {
            ConfigQuery::write(self::DEFAULT_LEAD_TIME_DAYS, (string) $defaultLeadTimeDays);
        }

        if (null !== $safetyDays) {
            ConfigQuery::write(self::SAFETY_DAYS, (string) $safetyDays);
        }
    }

    private static function read(string $name, int $default, int $minimum = 1): int
    {
        $stored = ConfigQuery::read($name, (string) $default);

        if (!\is_string($stored) || !ctype_digit($stored) || (int) $stored < $minimum || (int) $stored > self::MAXIMUM_DAYS) {
            return $default;
        }

        return (int) $stored;
    }

    private static function assertDuration(string $name, int $days, int $minimum = 1): void
    {
        if ($days < $minimum || $days > self::MAXIMUM_DAYS) {
            throw new InvalidReplenishmentSettingException(\sprintf('The setting %s takes a number of days from %d to %d, %d given.', $name, $minimum, self::MAXIMUM_DAYS, $days), $name);
        }
    }
}
