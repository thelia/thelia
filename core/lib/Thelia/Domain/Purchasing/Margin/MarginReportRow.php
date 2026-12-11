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

use Thelia\Domain\Purchasing\Enum\MarginGrouping;

/**
 * One row of the margin report: a product, a category or a supplier, with what it sold over
 * the period. Amounts exclude taxes, in the default currency, decimals of scale 6. revenue and
 * cost cover the lines whose cost is known; revenueWithoutCost is what the lines without one
 * sold, left out of the margin. A null key gathers the lines with no category or no supplier.
 */
final readonly class MarginReportRow
{
    public function __construct(
        public MarginGrouping $groupedBy,
        public ?int $key,
        public ?string $reference,
        public ?string $label,
        public string $revenue,
        public string $cost,
        public ?Margin $margin,
        public string $revenueWithoutCost,
        public float $quantity,
    ) {
    }

    /**
     * The share of the revenue sold without a known cost, in percent with two decimals; null
     * when nothing was sold.
     */
    public function shareWithoutCost(): ?string
    {
        return MarginDecimal::percentOf(
            MarginDecimal::toMicro($this->revenueWithoutCost),
            MarginDecimal::toMicro($this->revenue) + MarginDecimal::toMicro($this->revenueWithoutCost),
        );
    }
}
