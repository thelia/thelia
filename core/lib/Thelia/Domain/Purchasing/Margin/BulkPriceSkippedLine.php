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

namespace Thelia\Domain\Purchasing\Margin;

/**
 * A combination a bulk pricing leaves alone, and why: no cost is known for it, or its cost is
 * zero, which any coefficient or markup rate would turn into a price of zero.
 */
final readonly class BulkPriceSkippedLine
{
    public const string REASON_NO_COST = 'no_cost';

    public const string REASON_ZERO_COST = 'zero_cost';

    public function __construct(
        public int $productId,
        public string $productRef,
        public int $saleElementsId,
        public string $reference,
        public string $reason = self::REASON_NO_COST,
    ) {
    }
}
