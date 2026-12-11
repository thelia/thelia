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

use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;
use Thelia\Domain\Catalog\Stock\OutOfStockPolicy;
use Thelia\Domain\Purchasing\Enum\SupplierOrderState;
use Thelia\Model\Map\ProductSaleElementsTableMap;

/**
 * Sets the restock date the customers see on a product sale element sold below zero: the nearest
 * date its sent supplier orders expect it, or, when none expects it any more, the date the
 * merchant entered (`entered_restock_date`), which is never written here.
 *
 * A sale element that refuses to sell at zero shows no restock date: it is left alone. One
 * statement for the whole batch.
 */
final readonly class RestockDateUpdater
{
    /**
     * @param list<int> $productSaleElementsIds
     */
    public function refresh(array $productSaleElementsIds, ?ConnectionInterface $connection = null): void
    {
        $ids = array_values(array_unique(array_filter(array_map(intval(...), $productSaleElementsIds), static fn (int $id): bool => $id > 0)));

        if ([] === $ids) {
            return;
        }

        $connection ??= Propel::getWriteConnection(ProductSaleElementsTableMap::DATABASE_NAME);
        $list = implode(', ', $ids);

        $connection->exec(\sprintf(
            "UPDATE `product_sale_elements` `pse`
            LEFT JOIN (
                SELECT `line`.`product_sale_elements_id` AS `id`, MIN(COALESCE(`line`.`confirmed_on`, `line`.`expected_on`)) AS `nearest`
                FROM `supplier_order_line` `line`
                INNER JOIN `supplier_order` ON `supplier_order`.`id` = `line`.`supplier_order_id`
                WHERE `line`.`product_sale_elements_id` IN (%s)
                    AND `supplier_order`.`state` IN ('%s', '%s')
                    AND `supplier_order`.`updates_restock_date` = 1
                    AND %s > %F
                GROUP BY `line`.`product_sale_elements_id`
            ) `expected` ON `expected`.`id` = `pse`.`id`
            SET `pse`.`restock_date` = COALESCE(`expected`.`nearest`, `pse`.`entered_restock_date`)
            WHERE `pse`.`id` IN (%1\$s) AND COALESCE(`pse`.`out_of_stock_policy`, %d) <> %6\$d",
            $list,
            SupplierOrderState::Sent->value,
            SupplierOrderState::PartiallyReceived->value,
            ExpectedQuantityReader::STILL_EXPECTED_SQL,
            ExpectedQuantityReader::NOTHING,
            OutOfStockPolicy::Refuse->value,
        ));

        // Written in SQL: a sale element the request already loaded would show its old date.
        foreach ($ids as $id) {
            ProductSaleElementsTableMap::removeInstanceFromPool($id);
        }
    }
}
