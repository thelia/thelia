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

/**
 * A product sale element the replenishment looks at, as read from the catalogue, with the link
 * to the supplier it is ordered from.
 */
final readonly class ReplenishmentCandidate
{
    /**
     * @param float       $threshold        its own low stock threshold, else the one of the shop; zero is a threshold
     * @param bool        $notReordered     it has suppliers, all marked not to be ordered from again
     * @param int         $quantityDecimals the decimals its stock is counted in: 0 for a stock sold by the piece
     * @param int|null    $supplierId       the supplier to order it from; null: none is active and still ordered from
     * @param string|null $price            the price of that supplier, in its currency
     * @param int|null    $linkLeadTimeDays the own lead time of the link to that supplier
     */
    public function __construct(
        public int $productSaleElementsId,
        public int $productId,
        public string $ref,
        public float $stock,
        public float $threshold,
        public bool $notReordered,
        public int $quantityDecimals,
        public ?int $supplierId = null,
        public ?string $supplierRef = null,
        public ?string $price = null,
        public ?float $packQuantity = null,
        public ?float $minimumQuantity = null,
        public ?int $linkLeadTimeDays = null,
        public bool $orderedAtEachSale = false,
    ) {
    }
}
