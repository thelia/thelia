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

use Propel\Runtime\Propel;
use Thelia\Domain\Purchasing\Enum\SupplierOrderState;
use Thelia\Domain\Purchasing\Replenishment\OverstockOpenOrder;
use Thelia\Model\Map\SupplierOrderTableMap;

/**
 * The supplier orders already sent that still expect something of a product sale element, in one
 * query: the drafts are not ordered yet and are left out, as are the lines everything of which
 * was received.
 */
final readonly class OpenSupplierOrderReader
{
    /**
     * @param list<int> $ids
     *
     * @return array<int, list<OverstockOpenOrder>> by product sale element id, the oldest order first
     */
    public function forSaleElements(array $ids): array
    {
        $ids = array_values(array_unique(array_map(intval(...), $ids)));

        if ([] === $ids) {
            return [];
        }

        $stillExpected = ExpectedQuantityReader::STILL_EXPECTED_SQL;
        $connection = Propel::getServiceContainer()->getReadConnection(SupplierOrderTableMap::DATABASE_NAME);
        $statement = $connection->prepare(\sprintf(
            "SELECT `line`.`product_sale_elements_id`, `supplier_order`.`id`, `supplier_order`.`ref`, `supplier_order`.`state`,
                `supplier`.`name`, SUM({$stillExpected}), MIN(COALESCE(`line`.`confirmed_on`, `line`.`expected_on`))
            FROM `supplier_order_line` `line`
            INNER JOIN `supplier_order` ON `supplier_order`.`id` = `line`.`supplier_order_id`
            INNER JOIN `supplier` ON `supplier`.`id` = `supplier_order`.`supplier_id`
            WHERE `line`.`product_sale_elements_id` IN (%s)
                AND `supplier_order`.`state` IN ('%s', '%s')
                AND {$stillExpected} > %F
            GROUP BY `line`.`product_sale_elements_id`, `supplier_order`.`id`, `supplier_order`.`ref`, `supplier_order`.`state`, `supplier`.`name`
            ORDER BY `line`.`product_sale_elements_id`, `supplier_order`.`id`",
            implode(', ', $ids),
            SupplierOrderState::Sent->value,
            SupplierOrderState::PartiallyReceived->value,
            ExpectedQuantityReader::NOTHING,
        ));
        $statement->execute();
        $orders = [];

        /** @var array{0: int|string, 1: int|string, 2: string, 3: string, 4: string, 5: float|string, 6: string|null} $row */
        foreach ($statement->fetchAll(\PDO::FETCH_NUM) as $row) {
            $orders[(int) $row[0]][] = new OverstockOpenOrder(
                (int) $row[1],
                $row[2],
                $row[3],
                $row[4],
                (float) $row[5],
                null === $row[6] ? null : new \DateTimeImmutable($row[6]),
            );
        }

        return $orders;
    }
}
