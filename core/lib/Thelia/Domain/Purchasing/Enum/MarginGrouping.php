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
 * What the margin report adds up its lines by.
 */
enum MarginGrouping: string
{
    case Product = 'product';

    /** The default category of the product sold. */
    case Category = 'category';

    /** The main supplier the combination sold has today. */
    case Supplier = 'supplier';
}
