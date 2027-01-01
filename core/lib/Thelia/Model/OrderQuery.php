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

namespace Thelia\Model;

use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\ActiveQuery\Join;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Exception\PropelException;
use Propel\Runtime\Propel;
use Thelia\Domain\Order\Statistics\SaleTotals;
use Thelia\Domain\Order\Statistics\SaleTotalsCache;
use Thelia\Model\Base\OrderQuery as BaseOrderQuery;
use Thelia\Model\Map\OrderTableMap;

/**
 * Skeleton subclass for performing query and update operations on the 'order' table.
 *
 * You should add additional methods to this class to meet the
 * application requirements.  This class will only be generated as
 * long as it does not already exist in the output directory.
 */
class OrderQuery extends BaseOrderQuery
{
    /**
     * @throws \Exception
     */
    public static function getMonthlySaleStats($month, $year, $includeShipping = true, $withTaxes = true): array
    {
        $numberOfDay = cal_days_in_month(\CAL_GREGORIAN, $month, $year);

        $stats = [];

        for ($day = 1; $day <= $numberOfDay; ++$day) {
            $dayAmount = self::getSaleStats(
                new \DateTime(\sprintf('%s-%s-%s', $year, $month, $day)),
                new \DateTime(\sprintf('%s-%s-%s', $year, $month, $day)),
                $includeShipping,
                $withTaxes,
            );
            $stats[] = [$day - 1, $dayAmount];
        }

        return $stats;
    }

    public static function getMonthlyOrdersStats($month, $year, $status = null)
    {
        $numberOfDay = cal_days_in_month(\CAL_GREGORIAN, $month, $year);

        $stats = [];

        for ($day = 1; $day <= $numberOfDay; ++$day) {
            $dayOrdersQuery = self::create()
                ->filterByInvoiceDate(\sprintf('%s-%s-%s 00:00:00', $year, $month, $day), Criteria::GREATER_EQUAL)
                ->filterByInvoiceDate(\sprintf('%s-%s-%s 23:59:59', $year, $month, $day), Criteria::LESS_EQUAL);

            if (null !== $status) {
                $dayOrdersQuery->filterByStatusId($status, Criteria::IN);
            }

            $dayOrders = $dayOrdersQuery->count();
            $stats[] = [$day - 1, $dayOrders];
        }

        return $stats;
    }

    /**
     * @throws PropelException
     */
    public static function getFirstOrdersStats($month, $year): array
    {
        $numberOfDay = cal_days_in_month(\CAL_GREGORIAN, $month, $year);

        $stats = [];

        for ($day = 1; $day <= $numberOfDay; ++$day) {
            $dayOrdersQuery = self::create()
                ->filterByCreatedAt(\sprintf('%s-%s-%s 00:00:00', $year, $month, $day), Criteria::GREATER_EQUAL)
                ->filterByCreatedAt(\sprintf('%s-%s-%s 23:59:59', $year, $month, $day), Criteria::LESS_EQUAL);

            $otherOrderJoin = new Join();
            $otherOrderJoin->addExplicitCondition(OrderTableMap::TABLE_NAME, 'CUSTOMER_ID', null, OrderTableMap::TABLE_NAME, 'CUSTOMER_ID', 'other_order');
            $otherOrderJoin->setJoinType(Criteria::LEFT_JOIN);

            $dayOrdersQuery->addJoinObject($otherOrderJoin, 'other_order_join')
                ->addJoinCondition('other_order_join', '`order`.`ID` <>  `other_order`.`ID`')
                ->addJoinCondition('other_order_join', '`order`.`CREATED_AT` >  `other_order`.`CREATED_AT`');

            $dayOrdersQuery->where('ISNULL(`other_order`.`ID`)');

            $dayOrders = $dayOrdersQuery->count();
            $stats[] = [$day - 1, $dayOrders];
        }

        return $stats;
    }

    /**
     * @throws PropelException
     */
    public static function getSaleStats(\DateTime $startDate, \DateTime $endDate, bool $includeShipping, bool $withTaxes = true): float|int
    {
        $paidStatusIds = array_map(intval(...), OrderStatusQuery::getPaidStatusIdList());

        // The months the clock has left are kept between requests, and a period is summed once a
        // request whether the postage is included or not (the dashboard asks for both).
        $totals = SaleTotalsCache::active()?->totalsBetween($startDate, $endDate, $paidStatusIds)
            ?? self::saleTotalsBetween($startDate, $endDate, $paidStatusIds);

        return $totals->turnover($includeShipping, $withTaxes);
    }

    /**
     * Sums the paid orders invoiced from the start of the first day to the end of the last one, in
     * one statement: the goods and their taxes in one pass over the order lines (the taxes of a line
     * summed by its index, so a line taxed twice is not counted twice), the discounts and the
     * postage in one pass over the orders.
     *
     * @internal read through {@see getSaleStats()}, which keeps the months that are over
     *
     * @param list<int> $paidStatusIds
     */
    public static function saleTotalsBetween(\DateTimeInterface $firstDay, \DateTimeInterface $lastDay, array $paidStatusIds): SaleTotals
    {
        return self::saleTotals($firstDay, $lastDay, $paidStatusIds, false)[''] ?? new SaleTotals();
    }

    /**
     * The same sums, month by month: one statement for every month of the span.
     *
     * @internal read through {@see getSaleStats()}, which keeps the months that are over
     *
     * @param list<int> $paidStatusIds
     *
     * @return array<string, SaleTotals> by month (Y-m), the months with a paid order only
     */
    public static function saleTotalsByMonth(\DateTimeInterface $firstDay, \DateTimeInterface $lastDay, array $paidStatusIds): array
    {
        return self::saleTotals($firstDay, $lastDay, $paidStatusIds, true);
    }

    /**
     * @param list<int> $paidStatusIds
     *
     * @return array<string, SaleTotals> by month, or under an empty key for the whole span
     */
    private static function saleTotals(\DateTimeInterface $firstDay, \DateTimeInterface $lastDay, array $paidStatusIds, bool $byMonth): array
    {
        if ([] === $paidStatusIds) {
            return [];
        }

        // The sales are considered at invoice date, not order creation date
        $paidOrders = \sprintf(
            '`order`.`invoice_date` >= :first%%1$d AND `order`.`invoice_date` <= :last%%1$d AND `order`.`status_id` IN (%s)',
            implode(',', array_map(intval(...), $paidStatusIds)),
        );
        $month = $byMonth ? "DATE_FORMAT(`order`.`invoice_date`, '%Y-%m')" : "''";

        // Every month with a paid order has a row in `orders`; one whose orders have no line has none in `goods`.
        $statement = Propel::getServiceContainer()->getReadConnection(OrderTableMap::DATABASE_NAME)->prepare(
            'SELECT `orders`.`month` AS month, `goods`.`amount` AS goods, `goods`.`taxes` AS goods_taxes,'
            .' `orders`.`discounts` AS discounts, `orders`.`postage` AS postage, `orders`.`postage_tax` AS postage_tax'
            .' FROM ('
            .'SELECT '.$month.' AS month, SUM(`order`.`discount`) AS discounts, SUM(`order`.`postage`) AS postage, SUM(`order`.`postage_tax`) AS postage_tax'
            .' FROM `order` WHERE '.\sprintf($paidOrders, 1)
            .' GROUP BY month'
            .') AS `orders` LEFT JOIN ('
            .'SELECT '.$month.' AS month,'
            .' SUM(`order_product`.`quantity` * IF(`order_product`.`was_in_promo`, `order_product`.`promo_price`, `order_product`.`price`)) AS amount,'
            .' SUM(`order_product`.`quantity` * ('
            .'SELECT SUM(IF(`order_product`.`was_in_promo`, `order_product_tax`.`promo_amount`, `order_product_tax`.`amount`))'
            .' FROM `order_product_tax` WHERE `order_product_tax`.`order_product_id` = `order_product`.`id`'
            .')) AS taxes'
            .' FROM `order` INNER JOIN `order_product` ON `order_product`.`order_id` = `order`.`id`'
            .' WHERE '.\sprintf($paidOrders, 2)
            .' GROUP BY month'
            .') AS `goods` ON `goods`.`month` = `orders`.`month`',
        );

        foreach ([1, 2] as $pass) {
            $statement->bindValue(':first'.$pass, $firstDay->format('Y-m-d').' 00:00:00');
            $statement->bindValue(':last'.$pass, $lastDay->format('Y-m-d').' 23:59:59');
        }

        $statement->execute();

        $totals = [];
        while (false !== ($row = $statement->fetch(\PDO::FETCH_ASSOC))) {
            $totals[(string) $row['month']] = new SaleTotals(
                (float) ($row['goods'] ?? 0),
                (float) ($row['goods_taxes'] ?? 0),
                (float) ($row['discounts'] ?? 0),
                (float) ($row['postage'] ?? 0),
                (float) ($row['postage_tax'] ?? 0),
            );
        }
        $statement->closeCursor();

        return $totals;
    }

    protected static function baseSaleStats(\DateTime $startDate, \DateTime $endDate, ?string $modelAlias = null): self
    {
        // The sales are considered at invoice date, not order creation date
        return self::create($modelAlias)
            ->filterByInvoiceDate(\sprintf('%s 00:00:00', $startDate->format('Y-m-d')), Criteria::GREATER_EQUAL)
            ->filterByInvoiceDate(\sprintf('%s 23:59:59', $endDate->format('Y-m-d')), Criteria::LESS_EQUAL)
            ->filterByStatusId(OrderStatusQuery::getPaidStatusIdList(), Criteria::IN);
    }

    /**
     * @param int[] $status
     */
    public static function getOrderStats(\DateTime $startDate, \DateTime $endDate, ?array $status = null): int
    {
        if (null === $status) {
            $status = OrderStatusQuery::getPaidStatusIdList();
        }

        return self::create()
            ->filterByStatusId($status, Criteria::IN)
            ->filterByCreatedAt(\sprintf('%s 00:00:00', $startDate->format('Y-m-d')), Criteria::GREATER_EQUAL)
            ->filterByCreatedAt(\sprintf('%s 23:59:59', $endDate->format('Y-m-d')), Criteria::LESS_EQUAL)
            ->count();
    }

    /**
     * Locks the order row by its primary key until the end of the transaction, and reads its
     * status under the lock. Meant as the first statement of the transaction, before any
     * plain read, since the read view of InnoDB freezes at the first one: what is read
     * afterwards is what another request committed before this lock was granted.
     *
     * @return int|null the status stored, as read under the lock; null when the order is gone
     */
    public function lockStatusIdForUpdate(int $orderId, ConnectionInterface $connection): ?int
    {
        $statement = $connection->prepare('SELECT `status_id` FROM `order` WHERE `id` = :orderId FOR UPDATE');
        $statement->bindValue(':orderId', $orderId, \PDO::PARAM_INT);
        $statement->execute();
        $statusId = $statement->fetchColumn();
        $statement->closeCursor();

        // The statement wrapper of Propel answers an empty string for no row at all.
        return null === $statusId || false === $statusId || '' === $statusId ? null : (int) $statusId;
    }
}

// OrderQuery
