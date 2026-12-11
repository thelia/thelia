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

use Thelia\Domain\Purchasing\Exception\InvalidReplenishmentSettingException;
use Thelia\Model\ConfigQuery;

/**
 * The two durations of the replenishment: the past days the sales forecast averages, and the days
 * of sales an order covers once delivered. A stored value that is not a whole number of days above
 * zero reads as the default; writing one is refused.
 */
final readonly class ReplenishmentSettings
{
    public const string FORECAST_DAYS = 'replenishment_forecast_days';
    public const string COVERAGE_DAYS = 'replenishment_coverage_days';

    public const int DEFAULT_FORECAST_DAYS = 90;
    public const int DEFAULT_COVERAGE_DAYS = 30;

    public function forecastDays(): int
    {
        return self::read(self::FORECAST_DAYS, self::DEFAULT_FORECAST_DAYS);
    }

    public function coverageDays(): int
    {
        return self::read(self::COVERAGE_DAYS, self::DEFAULT_COVERAGE_DAYS);
    }

    /**
     * @throws InvalidReplenishmentSettingException a duration of zero days or less; nothing is written then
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

        if (!\is_string($stored) || !ctype_digit($stored) || (int) $stored < 1) {
            return $default;
        }

        return (int) $stored;
    }

    private static function assertDuration(string $name, int $days): void
    {
        if ($days < 1) {
            throw new InvalidReplenishmentSettingException(\sprintf('The setting %s takes a number of days above zero, %d given.', $name, $days), $name);
        }
    }
}
