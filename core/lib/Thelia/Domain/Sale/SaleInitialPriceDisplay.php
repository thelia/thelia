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

namespace Thelia\Domain\Sale;

use Thelia\Model\SaleQuery;

/**
 * The "Display initial product prices" option of the running operation that covers a product.
 *
 * A public operation prices its products through their own promo price, so the price the
 * visitor pays says nothing of that option: it is read off the operation, the way the product
 * loop reads it (the running operations the visitor is part of).
 */
final readonly class SaleInitialPriceDisplay
{
    public function __construct(private ReservedSaleVisibility $reservedSaleVisibility)
    {
    }

    /**
     * @return bool|null null when no running operation the visitor is part of covers the product
     */
    public function forProduct(int $productId): ?bool
    {
        $query = SaleQuery::create()->filterByActive(true);
        $this->reservedSaleVisibility->applyToSales($query);

        $sale = $query
            ->useSaleProductQuery()
                ->filterByProductId($productId)
            ->endUse()
            ->orderById()
            ->findOne();

        return null === $sale ? null : (bool) $sale->getDisplayInitialPrice();
    }
}
