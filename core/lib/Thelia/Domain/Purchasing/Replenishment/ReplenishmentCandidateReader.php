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
use Thelia\Domain\Catalog\Stock\LowStockThreshold;
use Thelia\Domain\Catalog\Stock\OutOfStockPolicy;
use Thelia\Domain\Catalog\Stock\StockSettings;
use Thelia\Model\Map\ProductSaleElementsTableMap;

/**
 * The product sale elements the replenishment looks at, in one query: the visible ones of the
 * products on line, neither bundles (their stock is the one of their components) nor virtual, and not ordered
 * from the supplier at each sale (their stock below zero is expected). Those of them whose stock is
 * below zero and that have no supplier left are kept: nothing can be ordered for their sales.
 *
 * Each comes with the link to the supplier it is ordered from, chosen by the rule of
 * OrderingSupplierResolver (the main supplier when active and still ordered from, else the next
 * one by position, then by id), here in SQL: hydrating a model per link would take seconds on a
 * large catalogue. A test keeps both in step.
 *
 * The stock read is the general stock of the sale element; the own stocks of the sale units and
 * their thresholds are not part of it.
 */
final readonly class ReplenishmentCandidateReader
{
    public function __construct(private StockSettings $stockSettings)
    {
    }

    /**
     * @param list<int>|null $productSaleElementsIds only these ones; null: all of them
     *
     * @return list<ReplenishmentCandidate> by id
     */
    public function candidates(?array $productSaleElementsIds = null): array
    {
        if ([] === $productSaleElementsIds) {
            return [];
        }

        $only = null === $productSaleElementsIds
            ? ''
            : \sprintf(' AND `pse`.`id` IN (%s)', implode(', ', array_map(intval(...), $productSaleElementsIds)));

        $connection = Propel::getServiceContainer()->getReadConnection(ProductSaleElementsTableMap::DATABASE_NAME);
        $statement = $connection->prepare(\sprintf(
            'SELECT `pse`.`id`, `pse`.`product_id`, `pse`.`ref`, `pse`.`quantity`, `pse`.`low_stock_threshold`, `pse`.`quantity_decimals`,
                EXISTS (SELECT 1 FROM `product_sale_elements_supplier` `link`
                    WHERE `link`.`product_sale_elements_id` = `pse`.`id` AND `link`.`do_not_reorder` = 1)
                AND NOT EXISTS (SELECT 1 FROM `product_sale_elements_supplier` `link`
                    WHERE `link`.`product_sale_elements_id` = `pse`.`id` AND `link`.`do_not_reorder` = 0),
                `ordering`.`supplier_id`, `ordering`.`supplier_ref`, `ordering`.`price`, `ordering`.`pack_quantity`,
                `ordering`.`minimum_quantity`, `ordering`.`lead_time_days`, `pse`.`out_of_stock_policy`
            FROM `product_sale_elements` `pse`
            INNER JOIN `product` ON `product`.`id` = `pse`.`product_id`
            LEFT JOIN (
                SELECT `link`.*, ROW_NUMBER() OVER (
                    PARTITION BY `link`.`product_sale_elements_id`
                    ORDER BY `link`.`is_main` DESC, `link`.`position`, `link`.`id`
                ) AS `rank`
                FROM `product_sale_elements_supplier` `link`
                INNER JOIN `supplier` ON `supplier`.`id` = `link`.`supplier_id` AND `supplier`.`active` = 1
                WHERE `link`.`do_not_reorder` = 0
            ) `ordering` ON `ordering`.`product_sale_elements_id` = `pse`.`id` AND `ordering`.`rank` = 1
            WHERE `product`.`visible` = 1 AND `pse`.`visible` = 1 AND `product`.`is_bundle` = 0 AND `product`.`virtual` = 0
                AND (`pse`.`out_of_stock_policy` <> %d OR (`pse`.`quantity` < 0
                    AND NOT EXISTS (SELECT 1 FROM `product_sale_elements_supplier` `link`
                        WHERE `link`.`product_sale_elements_id` = `pse`.`id`)))%s
            ORDER BY `pse`.`id`',
            OutOfStockPolicy::OrderFromSupplier->value,
            $only,
        ));
        $statement->execute();

        $shopThreshold = $this->stockSettings->lowStockThreshold();
        $candidates = [];

        /** @var array{0: int|string, 1: int|string, 2: string, 3: float|string, 4: float|string|null, 5: int|string|null, 6: int|string, 7: int|string|null, 8: string|null, 9: string|null, 10: float|string|null, 11: float|string|null, 12: int|string|null, 13: int|string|null} $row */
        foreach ($statement->fetchAll(\PDO::FETCH_NUM) as $row) {
            $orderedAtEachSale = OutOfStockPolicy::OrderFromSupplier->value === (int) $row[13];
            $candidates[] = new ReplenishmentCandidate(
                (int) $row[0],
                (int) $row[1],
                (string) $row[2],
                (float) $row[3],
                // Nothing is kept in stock of an article ordered at each sale.
                $orderedAtEachSale ? 0.0 : (LowStockThreshold::ownOf($row[4]) ?? $shopThreshold),
                1 === (int) $row[6],
                max(0, (int) $row[5]),
                null === $row[7] ? null : (int) $row[7],
                $row[8],
                null === $row[9] ? null : number_format((float) $row[9], 6, '.', ''),
                null === $row[10] ? null : (float) $row[10],
                null === $row[11] ? null : (float) $row[11],
                null === $row[12] ? null : (int) $row[12],
                $orderedAtEachSale,
            );
        }

        return $candidates;
    }

    /**
     * @param list<int> $productSaleElementsIds
     *
     * @return array<int, array<int, string>> the names of the active suppliers still ordered from, by product sale
     *                                        element then supplier id, the one to order from first
     */
    public function linkedSuppliers(array $productSaleElementsIds): array
    {
        if ([] === $productSaleElementsIds) {
            return [];
        }

        $connection = Propel::getServiceContainer()->getReadConnection(ProductSaleElementsTableMap::DATABASE_NAME);
        $statement = $connection->prepare(\sprintf(
            'SELECT `link`.`product_sale_elements_id`, `supplier`.`id`, `supplier`.`name`
            FROM `product_sale_elements_supplier` `link`
            INNER JOIN `supplier` ON `supplier`.`id` = `link`.`supplier_id` AND `supplier`.`active` = 1
            WHERE `link`.`do_not_reorder` = 0 AND `link`.`product_sale_elements_id` IN (%s)
            ORDER BY `link`.`product_sale_elements_id`, `link`.`is_main` DESC, `link`.`position`, `link`.`id`',
            implode(', ', array_map(intval(...), $productSaleElementsIds)),
        ));
        $statement->execute();
        $linked = [];

        /** @var array{0: int|string, 1: int|string, 2: string} $row */
        foreach ($statement->fetchAll(\PDO::FETCH_NUM) as $row) {
            $linked[(int) $row[0]][(int) $row[1]] = (string) $row[2];
        }

        return $linked;
    }
}
