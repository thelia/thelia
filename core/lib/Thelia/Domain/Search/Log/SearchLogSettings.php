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

namespace Thelia\Domain\Search\Log;

use Thelia\Model\ConfigQuery;

final readonly class SearchLogSettings
{
    public const string ENABLED = 'search_log_enabled';
    public const string SAMPLE_RATE = 'search_log_sample_rate';
    public const string RETENTION_DAYS = 'search_log_retention_days';

    public const int DEFAULT_SAMPLE_RATE = 100;
    public const int DEFAULT_RETENTION_DAYS = 90;

    public function enabled(): bool
    {
        $stored = ConfigQuery::read(self::ENABLED, '1');

        return \is_string($stored) && is_numeric($stored) && 0 !== (int) $stored;
    }

    public function sampleRate(): int
    {
        $stored = ConfigQuery::read(self::SAMPLE_RATE, (string) self::DEFAULT_SAMPLE_RATE);

        if (!\is_string($stored) || !ctype_digit($stored)) {
            return self::DEFAULT_SAMPLE_RATE;
        }

        return min(100, (int) $stored);
    }

    public function retentionDays(): int
    {
        $stored = ConfigQuery::read(self::RETENTION_DAYS, (string) self::DEFAULT_RETENTION_DAYS);

        if (!\is_string($stored) || !ctype_digit($stored) || (int) $stored < 1) {
            return self::DEFAULT_RETENTION_DAYS;
        }

        return (int) $stored;
    }
}
