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
 * A combination a bulk pricing leaves alone, and why: no cost is known for it, its cost is
 * zero, which any coefficient or markup rate would turn into a price of zero, or it belongs to a
 * bundle whose price is computed from its components, so a price written on it sells nothing.
 */
final readonly class BulkPriceSkippedLine
{
    public const string REASON_NO_COST = 'no_cost';

    public const string REASON_ZERO_COST = 'zero_cost';

    public const string REASON_COMPUTED_PRICE = 'computed_price';

    public function __construct(
        public int $productId,
        public string $productRef,
        public int $saleElementsId,
        public string $reference,
        public string $reason = self::REASON_NO_COST,
    ) {
    }
}
