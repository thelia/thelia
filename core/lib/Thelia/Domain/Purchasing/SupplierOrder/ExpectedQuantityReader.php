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
use Thelia\Domain\Purchasing\Enum\SupplierSendingMode;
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
     * What the drafts of one customer order still expect, per product sale element.
     *
     * @param list<int> $ids
     *
     * @return array<int, float> by product sale element id, zero when the order has no draft line for it
     */
    public function draftsOfOrder(int $orderId, array $ids, ?ConnectionInterface $connection = null): array
    {
        $ids = array_values(array_unique(array_map(intval(...), $ids)));

        if ([] === $ids) {
            return [];
        }

        $connection ??= Propel::getServiceContainer()->getReadConnection(SupplierOrderTableMap::DATABASE_NAME);
        $statement = $connection->prepare(\sprintf(
            'SELECT `line`.`product_sale_elements_id`, SUM(%s)
            FROM `supplier_order_line` `line`
            INNER JOIN `supplier_order` ON `supplier_order`.`id` = `line`.`supplier_order_id`
            WHERE `supplier_order`.`order_id` = %d AND `supplier_order`.`state` = \'%s\'
                AND `line`.`product_sale_elements_id` IN (%s)
            GROUP BY `line`.`product_sale_elements_id`',
            self::STILL_EXPECTED_SQL,
            $orderId,
            SupplierOrderState::Draft->value,
            implode(', ', $ids),
        ));
        $statement->execute();

        $drafts = array_fill_keys($ids, 0.0);

        foreach ($statement->fetchAll(\PDO::FETCH_NUM) as [$id, $quantity]) {
            $drafts[(int) $id] = (float) $quantity;
        }

        return $drafts;
    }

    /**
     * What the drafts of the other customer orders about to leave still expect, per product sale element:
     * those of an active supplier in the automatic mode, with no alert, created since the given time. They
     * leave right after their creation, and stay drafts as long as their e-mail takes.
     *
     * @param list<int> $ids
     *
     * @return array<int, float> by product sale element id, zero when none is leaving with it
     */
    public function draftsAboutToLeave(int $exceptOrderId, array $ids, \DateTimeInterface $createdSince, ?ConnectionInterface $connection = null): array
    {
        $ids = array_values(array_unique(array_map(intval(...), $ids)));

        if ([] === $ids) {
            return [];
        }

        $connection ??= Propel::getServiceContainer()->getReadConnection(SupplierOrderTableMap::DATABASE_NAME);
        $statement = $connection->prepare(\sprintf(
            'SELECT `line`.`product_sale_elements_id`, SUM(%s)
            FROM `supplier_order_line` `line`
            INNER JOIN `supplier_order` ON `supplier_order`.`id` = `line`.`supplier_order_id`
            INNER JOIN `supplier` ON `supplier`.`id` = `supplier_order`.`supplier_id`
            WHERE `supplier_order`.`order_id` <> %d AND `supplier_order`.`state` = \'%s\'
                AND `supplier_order`.`alert` IS NULL AND `supplier_order`.`created_at` >= :since
                AND `supplier`.`active` = 1 AND `supplier`.`sending_mode` = \'%s\'
                AND `line`.`product_sale_elements_id` IN (%s)
            GROUP BY `line`.`product_sale_elements_id`',
            self::STILL_EXPECTED_SQL,
            $exceptOrderId,
            SupplierOrderState::Draft->value,
            SupplierSendingMode::Automatic->value,
            implode(', ', $ids),
        ));
        $statement->bindValue(':since', $createdSince->format('Y-m-d H:i:s'));
        $statement->execute();

        $leaving = array_fill_keys($ids, 0.0);

        foreach ($statement->fetchAll(\PDO::FETCH_NUM) as [$id, $quantity]) {
            $leaving[(int) $id] = (float) $quantity;
        }

        return $leaving;
    }

    public function forSaleElement(int $id): ExpectedQuantity
    {
        return $this->forSaleElements([$id])[$id];
    }
}
