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

namespace Thelia\Domain\Purchasing\SupplierOrder;

/**
 * What the open supplier orders of a product sale element must still deliver.
 */
final readonly class ExpectedQuantity
{
    /**
     * @param float                   $total           still expected from the drafts, the sent and the partially received orders
     * @param float                   $inDraft         the part of the total that is only in drafts, not ordered yet
     * @param \DateTimeImmutable|null $nearestSentDate the nearest date a sent order that updates the restock date expects it
     */
    public function __construct(
        public float $total,
        public float $inDraft,
        public ?\DateTimeImmutable $nearestSentDate,
    ) {
    }

    /**
     * What is really ordered: the total without the drafts. The only definition of "ordered".
     */
    public function ordered(): float
    {
        return max(0.0, $this->total - $this->inDraft);
    }
}
