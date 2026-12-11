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

namespace Thelia\Domain\Purchasing\Enum;

/**
 * How the sales of a product sale element are forecast.
 */
enum SalesForecastMode: string
{
    /** The average daily sales of a recent period. */
    case Simple = 'simple';

    /** The sales of the same period a year earlier, scaled by the trend since. */
    case Seasonal = 'seasonal';
}
