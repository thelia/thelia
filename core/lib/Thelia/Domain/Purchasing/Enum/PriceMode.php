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
 * How a selling price is derived from a cost: the price over the cost (coefficient), or the
 * share of the price that is margin (markup rate, in percent).
 */
enum PriceMode: string
{
    case Coefficient = 'coefficient';
    case MarkupRate = 'markup_rate';
}
