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

/**
 * The sales expected for a product sale element, per day.
 */
final readonly class SalesForecast
{
    /**
     * @param float       $perDay         units expected to sell per day, never below zero, not rounded
     * @param string|null $fallbackReason why the forecast fell back on another method than the one asked, null when it did not
     */
    public function __construct(
        public float $perDay,
        public SalesForecastMode $method,
        public ?string $fallbackReason = null,
    ) {
    }
}
