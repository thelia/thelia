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

namespace Thelia\Core\Propel;

use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\ActiveQuery\ModelCriteria;
use Propel\Runtime\Map\ColumnMap;

/**
 * Settles the rows an order leaves equal by their primary key: the database returns them in any
 * order, which may change from one page to the next, so that a row is listed twice and another
 * one never.
 */
final class StableOrder
{
    public static function apply(ModelCriteria $query): void
    {
        if (null !== $query->getSelect() || $query->hasSelectQueries()) {
            return;
        }

        $primaryKeys = array_map(
            static fn (ColumnMap $column): string => $query->getAliasedColName($column->getFullyQualifiedName()),
            array_values($query->getTableMap()->getPrimaryKeys()),
        );

        // Grouped on something else, a row has no key of its own to be ranked by.
        if ([] !== $query->getGroupByColumns() && [] !== array_udiff($primaryKeys, $query->getGroupByColumns(), strcasecmp(...))) {
            return;
        }

        $orderedColumns = [];
        $direction = Criteria::ASC;

        foreach ($query->getOrderByColumns() as $order) {
            if (false !== stripos($order, 'RAND(')) {
                return;
            }

            [$clause, $orderDirection] = 1 === preg_match('/^(.*)\s+(ASC|DESC)$/is', $order, $parts) ? [$parts[1], strtoupper($parts[2])] : [$order, Criteria::ASC];
            $orderedColumns[] = $clause;
            $direction = self::isOwnColumn($query, $clause) ? $orderDirection : Criteria::ASC;
        }

        foreach (array_udiff($primaryKeys, $orderedColumns, strcasecmp(...)) as $primaryKey) {
            Criteria::DESC === $direction ? $query->addDescendingOrderByColumn($primaryKey) : $query->addAscendingOrderByColumn($primaryKey);
        }
    }

    /**
     * The key follows the direction of a column of the table itself: an index on that column
     * holds the key too, and serves both read in one direction only.
     */
    private static function isOwnColumn(ModelCriteria $query, string $clause): bool
    {
        foreach ($query->getTableMap()->getColumns() as $column) {
            if (0 === strcasecmp($clause, $query->getAliasedColName($column->getFullyQualifiedName()))) {
                return true;
            }
        }

        return false;
    }
}
