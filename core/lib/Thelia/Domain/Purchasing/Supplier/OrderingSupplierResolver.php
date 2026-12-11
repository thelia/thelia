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

namespace Thelia\Domain\Purchasing\Supplier;

use Propel\Runtime\ActiveQuery\Criteria;
use Thelia\Model\Map\SupplierTableMap;
use Thelia\Model\ProductSaleElementsSupplier;
use Thelia\Model\ProductSaleElementsSupplierQuery;

/**
 * The supplier a product sale element is ordered from: its main supplier when that one
 * is active and still ordered from, else the next linked one by position, then by id.
 * A sale element with no such link has no ordering supplier.
 */
final readonly class OrderingSupplierResolver
{
    /**
     * @param list<int> $productSaleElementsIds
     *
     * @return array<int, ProductSaleElementsSupplier> by product sale element id; a missing key means no supplier
     */
    public function forSaleElements(array $productSaleElementsIds): array
    {
        $ids = array_values(array_unique(array_map(intval(...), $productSaleElementsIds)));

        if ([] === $ids) {
            return [];
        }

        $links = ProductSaleElementsSupplierQuery::create()
            ->filterByProductSaleElementsId($ids, Criteria::IN)
            ->filterByDoNotReorder(0)
            ->useSupplierQuery()
                ->filterByActive(1)
            ->endUse()
            ->with(SupplierTableMap::getTableMap()->getPhpName())
            ->orderByProductSaleElementsId()
            ->orderByIsMain(Criteria::DESC)
            ->orderByPosition()
            ->orderById()
            ->find();

        $resolved = [];

        foreach ($links as $link) {
            $resolved[$link->getProductSaleElementsId()] ??= $link;
        }

        return $resolved;
    }

    public function forSaleElement(int $id): ?ProductSaleElementsSupplier
    {
        return $this->forSaleElements([$id])[$id] ?? null;
    }
}
