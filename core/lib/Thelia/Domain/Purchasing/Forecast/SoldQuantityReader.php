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

namespace Thelia\Domain\Purchasing\Forecast;

use Propel\Runtime\Propel;
use Thelia\Model\Map\OrderProductTableMap;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderStatusQuery;

/**
 * The quantities of product sale elements sold over periods of days, in one query.
 *
 * A sale is a line of an order placed in the period whose status counts as paid. The lines of the
 * components of a bundle count for their own product sale element, as they took its stock; the
 * priced line of a bundle and the services do not. Nor do the sales of a sale unit that keeps a
 * stock of its own for the sale element: they took that stock, not the general one the
 * replenishment orders for.
 */
final readonly class SoldQuantityReader
{
    /** Past this many product sale elements, the sales of the periods are read for all of them. */
    private const int BATCH = 5000;

    /**
     * @param list<int>                                                          $ids
     * @param array<string, array{0: \DateTimeImmutable, 1: \DateTimeImmutable}> $periods  the periods summed, by name: from their first day included to their end excluded
     * @param array{0: \DateTimeImmutable, 1: \DateTimeImmutable}|null           $dayByDay a period also summed day by day, for the elements whose periods differ in length
     */
    public function sold(array $ids, array $periods, ?array $dayByDay = null): SoldQuantities
    {
        $paidStatuses = array_map(intval(...), OrderStatusQuery::getPaidStatusIdList());

        if ([] === $ids || ([] === $periods && null === $dayByDay) || [] === $paidStatuses) {
            return new SoldQuantities([], []);
        }

        $bounds = array_values($periods);

        if (null !== $dayByDay) {
            $bounds[] = $dayByDay;
        }

        $start = min(array_map(static fn (array $period): \DateTimeImmutable => $period[0], $bounds));
        $end = max(array_map(static fn (array $period): \DateTimeImmutable => $period[1], $bounds));

        // Past a batch of ids, one pass over the sales of the periods costs less than a long list.
        $only = \count($ids) > self::BATCH
            ? ''
            : \sprintf(' AND `line`.`product_sale_elements_id` IN (%s)', implode(', ', array_map(intval(...), $ids)));

        $columns = [];
        $parameters = [];
        $names = array_keys($periods);

        foreach ($names as $index => $name) {
            $columns[] = \sprintf(
                'SUM(CASE WHEN `order`.`created_at` >= :start_%1$d AND `order`.`created_at` < :end_%1$d THEN `line`.`quantity` ELSE 0 END)',
                $index,
            );
            $parameters[':start_'.$index] = $periods[$name][0];
            $parameters[':end_'.$index] = $periods[$name][1];
        }

        $day = 'NULL';

        if (null !== $dayByDay) {
            $day = 'CASE WHEN `order`.`created_at` >= :day_start AND `order`.`created_at` < :day_end THEN DATEDIFF(`order`.`created_at`, :day_origin) END';
            $parameters[':day_start'] = $dayByDay[0];
            $parameters[':day_end'] = $dayByDay[1];
            $parameters[':day_origin'] = $dayByDay[0];
            $columns[] = 'SUM(`line`.`quantity`)';
        }

        $connection = Propel::getServiceContainer()->getReadConnection(OrderProductTableMap::DATABASE_NAME);
        $statement = $connection->prepare(\sprintf(
            'SELECT `line`.`product_sale_elements_id`, %s AS `day`, %s
            FROM `order_product` `line`
            INNER JOIN `order` ON `order`.`id` = `line`.`order_id`
            WHERE `line`.`line_type` IN (:product, :component)%s
                AND `order`.`created_at` >= :start AND `order`.`created_at` < :end
                AND `order`.`status_id` IN (%s)
                AND NOT EXISTS (SELECT 1 FROM `sale_unit_product_sale_elements` `own`
                    WHERE `own`.`sale_unit_id` = `order`.`sale_unit_id`
                        AND `own`.`product_sale_elements_id` = `line`.`product_sale_elements_id`)
            GROUP BY `line`.`product_sale_elements_id`, `day`',
            $day,
            implode(', ', $columns),
            $only,
            implode(', ', $paidStatuses),
        ));
        $statement->bindValue(':product', OrderProduct::LINE_TYPE_PRODUCT);
        $statement->bindValue(':component', OrderProduct::LINE_TYPE_BUNDLE_COMPONENT);
        $statement->bindValue(':start', $start->format('Y-m-d H:i:s'));
        $statement->bindValue(':end', $end->format('Y-m-d H:i:s'));

        foreach ($parameters as $parameter => $date) {
            $statement->bindValue($parameter, $date->format('Y-m-d H:i:s'));
        }

        $statement->execute();
        $byPeriod = [];
        $byDay = [];

        /** @var list<int|float|string|null> $row */
        foreach ($statement->fetchAll(\PDO::FETCH_NUM) as $row) {
            $id = (int) $row[0];

            foreach ($names as $index => $name) {
                $byPeriod[$id][$name] = ($byPeriod[$id][$name] ?? 0.0) + (float) $row[2 + $index];
            }

            if (null !== $dayByDay && null !== $row[1]) {
                $byDay[$id][(int) $row[1]] = (float) $row[2 + \count($names)];
            }
        }

        return new SoldQuantities($byPeriod, $byDay);
    }
}
