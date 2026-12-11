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

/**
 * Forecasts the sales of product sale elements. The replenishment and the overstock reports read
 * it; replace the alias of this interface to forecast another way.
 *
 * Only the sales of orders in a paid status count: cancelled, refunded and unpaid orders never do.
 */
interface SalesForecastInterface
{
    /**
     * @param array<int, int>    $horizonDaysByPseId the days ahead each product sale element is forecast for, by its id
     * @param \DateTimeImmutable $today              the day the forecast is made on
     *
     * @return array<int, SalesForecast> one per id asked, under the same key
     */
    public function forecast(array $horizonDaysByPseId, \DateTimeImmutable $today): array;
}
