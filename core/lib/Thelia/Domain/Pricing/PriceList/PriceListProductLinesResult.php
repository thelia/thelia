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

namespace Thelia\Domain\Pricing\PriceList;

/**
 * What a write of the lines of a product did: the number of lines it created.
 */
final readonly class PriceListProductLinesResult
{
    public function __construct(
        public int $created,
    ) {
    }
}
