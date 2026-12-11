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

use Propel\Runtime\Propel;
use Thelia\Domain\Catalog\Stock\OutOfStockPolicy;
use Thelia\Domain\Purchasing\Enum\SupplierOrderState;
use Thelia\Domain\Purchasing\SupplierOrder\ExpectedQuantityReader;
use Thelia\Model\Map\ProductSaleElementsTableMap;

/**
 * The product sale elements the overstock report looks at, in one query: those that hold a stock
 * or wait for a sent supplier order, whether their product is on line or not (a stock is tied up
 * either way), but neither bundles (their stock is the one of their components) nor virtual
 * products, nor the items ordered from the supplier at each sale (their stock below zero is
 * expected).
 *
 * The id, the product, the reference, the general stock and the decimals the stock is counted in of each: its own stocks of the sale units
 * are not part of it.
 */
final readonly class OverstockCandidateReader
{
    /**
     * @param list<int>|null $saleUnitIds only the items sold on these sale units; null: no restriction
     *
     * @return list<array{id: int, productId: int, reference: string, stock: float, decimals: int}> by id
     */
    public function candidates(?array $saleUnitIds = null): array
    {
        if ([] === $saleUnitIds) {
            return [];
        }

        $soldOnUnits = null === $saleUnitIds ? '' : \sprintf(
            ' AND EXISTS (SELECT 1 FROM `order_product` `sold` INNER JOIN `order` ON `order`.`id` = `sold`.`order_id`
                WHERE `sold`.`product_sale_elements_id` = `pse`.`id` AND `order`.`sale_unit_id` IN (%s))',
            implode(', ', array_map(intval(...), $saleUnitIds)),
        );
        $stillExpected = ExpectedQuantityReader::STILL_EXPECTED_SQL;

        $connection = Propel::getServiceContainer()->getReadConnection(ProductSaleElementsTableMap::DATABASE_NAME);
        $statement = $connection->prepare(\sprintf(
            "SELECT `pse`.`id`, `pse`.`product_id`, `pse`.`ref`, `pse`.`quantity`, `pse`.`quantity_decimals`
            FROM `product_sale_elements` `pse`
            INNER JOIN `product` ON `product`.`id` = `pse`.`product_id`
            WHERE `product`.`is_bundle` = 0 AND `product`.`virtual` = 0
                AND `pse`.`out_of_stock_policy` <> %d
                AND (`pse`.`quantity` > 0 OR EXISTS (
                    SELECT 1 FROM `supplier_order_line` `line`
                    INNER JOIN `supplier_order` ON `supplier_order`.`id` = `line`.`supplier_order_id`
                    WHERE `line`.`product_sale_elements_id` = `pse`.`id`
                        AND `supplier_order`.`state` IN ('%s', '%s') AND {$stillExpected} > %F))%s
            ORDER BY `pse`.`id`",
            OutOfStockPolicy::OrderFromSupplier->value,
            SupplierOrderState::Sent->value,
            SupplierOrderState::PartiallyReceived->value,
            ExpectedQuantityReader::NOTHING,
            $soldOnUnits,
        ));
        $statement->execute();
        $candidates = [];

        /** @var array{0: int|string, 1: int|string, 2: string, 3: float|string, 4: int|string} $row */
        foreach ($statement->fetchAll(\PDO::FETCH_NUM) as $row) {
            $candidates[] = ['id' => (int) $row[0], 'productId' => (int) $row[1], 'reference' => $row[2], 'stock' => (float) $row[3], 'decimals' => max(0, (int) $row[4])];
        }

        return $candidates;
    }
}
