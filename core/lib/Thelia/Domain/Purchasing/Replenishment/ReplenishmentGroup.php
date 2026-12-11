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

namespace Thelia\Domain\Purchasing\Replenishment;

use Thelia\Domain\Purchasing\Supplier\SupplierClosurePeriod;

/**
 * The items to order from one supplier, or the items no supplier can be ordered from.
 */
final readonly class ReplenishmentGroup
{
    /**
     * @param int|null                   $supplierId  null: the group of the items without a supplier to order from
     * @param SupplierClosurePeriod|null $closure     the next closure of the supplier, when it delays the arrival of an item
     * @param \DateTimeImmutable|null    $orderBefore the eve of that closure, when it has not begun yet
     * @param list<ReplenishmentItem>    $items
     */
    public function __construct(
        public ?int $supplierId,
        public ?string $supplierName,
        public ?int $currencyId,
        public ?string $freeShippingAmount,
        public ?string $minimumOrderAmount,
        public ?SupplierClosurePeriod $closure,
        public ?\DateTimeImmutable $orderBefore,
        public array $items,
    ) {
    }

    /** The amount of the items whose price is known, in the currency of the supplier. */
    public function total(): string
    {
        $total = 0.0;

        foreach ($this->items as $item) {
            $total += (float) ($item->amount() ?? 0);
        }

        return number_format($total, 6, '.', '');
    }

    /** What is left to order to ship free of charge; null without a free shipping amount, zero once reached. */
    public function remainingForFreeShipping(): ?string
    {
        if (null === $this->freeShippingAmount) {
            return null;
        }

        return number_format(max(0.0, (float) $this->freeShippingAmount - (float) $this->total()), 6, '.', '');
    }
}
