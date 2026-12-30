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
use Thelia\Domain\Purchasing\Enum\SupplierOrderState;
use Thelia\Model\Map\SupplierOrderTableMap;

/**
 * The quantities the open supplier orders still expect, per product sale element, in one
 * aggregated query.
 *
 * A line still expects what was confirmed, or ordered when nothing was confirmed, less what was
 * received; never less than zero. The date comes from the confirmed date, or the expected one,
 * of the lines still expected on the sent orders that update the restock date.
 */
final readonly class ExpectedQuantityReader
{
    /** Quantities under a millionth are rounding noise of the DOUBLE columns, not a quantity. */
    public const string STILL_EXPECTED_SQL = 'GREATEST(0, COALESCE(`line`.`confirmed_quantity`, `line`.`quantity`) - `line`.`received_quantity`)';

    public const float NOTHING = 0.000001;

    /**
     * @param list<int> $ids
     *
     * @return array<int, ExpectedQuantity> by product sale element id, one per id asked
     */
    public function forSaleElements(array $ids, ?ConnectionInterface $connection = null): array
    {
        $ids = array_values(array_unique(array_map(intval(...), $ids)));

        if ([] === $ids) {
            return [];
        }

        $expected = array_fill_keys($ids, new ExpectedQuantity(0.0, 0.0, null));
        $connection ??= Propel::getServiceContainer()->getReadConnection(SupplierOrderTableMap::DATABASE_NAME);
        $stillExpected = self::STILL_EXPECTED_SQL;

        $statement = $connection->prepare(\sprintf(
            "SELECT `line`.`product_sale_elements_id`,
                SUM({$stillExpected}),
                SUM(CASE WHEN `supplier_order`.`state` = '%s' THEN {$stillExpected} ELSE 0 END),
                MIN(CASE WHEN `supplier_order`.`state` IN ('%s', '%s') AND `supplier_order`.`updates_restock_date` = 1 AND {$stillExpected} > %F
                    THEN COALESCE(`line`.`confirmed_on`, `line`.`expected_on`) END)
            FROM `supplier_order_line` `line`
            INNER JOIN `supplier_order` ON `supplier_order`.`id` = `line`.`supplier_order_id`
            WHERE `line`.`product_sale_elements_id` IN (%s)
                AND `supplier_order`.`state` IN ('%1\$s', '%2\$s', '%3\$s')
            GROUP BY `line`.`product_sale_elements_id`",
            SupplierOrderState::Draft->value,
            SupplierOrderState::Sent->value,
            SupplierOrderState::PartiallyReceived->value,
            self::NOTHING,
            implode(', ', $ids),
        ));
        $statement->execute();

        /** @var array{0: int|string, 1: int|float|string|null, 2: int|float|string|null, 3: string|null} $row */
        foreach ($statement->fetchAll(\PDO::FETCH_NUM) as $row) {
            $expected[(int) $row[0]] = new ExpectedQuantity(
                (float) $row[1],
                (float) $row[2],
                null === $row[3] ? null : new \DateTimeImmutable($row[3]),
            );
        }

        return $expected;
    }

    /**
     * What the sales asked of the drafts they opened, per product sale element: the part asked by
     * one customer order, and the part asked by all the others. A draft the merchant made by hand
     * counts for nothing here.
     *
     * @param list<int> $ids
     * @param int       $exceptSupplierOrderId a draft left out of the count; 0: none
     *
     * @return array<int, array{own: float, others: float}> by product sale element id, zeros when no sale asked for it
     */
    public function askedOfSaleDrafts(int $orderId, array $ids, ?ConnectionInterface $connection = null, int $exceptSupplierOrderId = 0): array
    {
        $ids = array_values(array_unique(array_map(intval(...), $ids)));

        if ([] === $ids) {
            return [];
        }

        $connection ??= Propel::getServiceContainer()->getReadConnection(SupplierOrderTableMap::DATABASE_NAME);
        $statement = $connection->prepare(\sprintf(
            'SELECT `line`.`product_sale_elements_id`,
                SUM(CASE WHEN `asked`.`order_id` = %1$d THEN `asked`.`quantity` ELSE 0 END),
                SUM(CASE WHEN `asked`.`order_id` <> %1$d THEN `asked`.`quantity` ELSE 0 END)
            FROM `supplier_order_line_order` `asked`
            INNER JOIN `supplier_order_line` `line` ON `line`.`id` = `asked`.`supplier_order_line_id`
            INNER JOIN `supplier_order` ON `supplier_order`.`id` = `line`.`supplier_order_id`
            WHERE `supplier_order`.`sale_triggered` = 1 AND `supplier_order`.`state` = \'%2$s\'
                AND `line`.`product_sale_elements_id` IN (%3$s) AND `supplier_order`.`id` <> %4$d
            GROUP BY `line`.`product_sale_elements_id`',
            $orderId,
            SupplierOrderState::Draft->value,
            implode(', ', $ids),
            $exceptSupplierOrderId,
        ));
        $statement->execute();

        $asked = array_fill_keys($ids, ['own' => 0.0, 'others' => 0.0]);

        foreach ($statement->fetchAll(\PDO::FETCH_NUM) as [$id, $own, $others]) {
            $asked[(int) $id] = ['own' => (float) $own, 'others' => (float) $others];
        }

        return $asked;
    }

    public function forSaleElement(int $id): ExpectedQuantity
    {
        return $this->forSaleElements([$id])[$id];
    }
}
