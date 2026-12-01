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

namespace Thelia\Api\Bridge\Propel\Extension;

use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\ActiveQuery\ModelCriteria;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Util\PropelModelPager;

/**
 * A pager that counts a grouped collection by its primary key alone.
 *
 * Propel counts a grouped query by wrapping it whole in a subquery, so every column the
 * collection eager loads (each translation of the product, each of its categories and their
 * translations) is read for every row of the listing only to be counted: half a second for a
 * category of nine thousand products. The rows are the same with the key alone, and so is
 * their number.
 *
 * A query whose count could read more than its joins and conditions keeps Propel's count:
 * a HAVING or a DISTINCT reads the selected columns, a subquery or an explicit select() is a
 * shape of its own, and a GROUP BY on an alias needs the column it names.
 */
final class PrimaryKeyCountPager extends PropelModelPager
{
    /**
     * PropelModelPager::init(), but for the statement that counts.
     */
    public function init(?ConnectionInterface $con = null): void
    {
        $this->con = $con;
        $maxRecordLimit = $this->getMaxRecordLimit();
        $hasMaxRecordLimit = (bool) $maxRecordLimit;

        $count = self::countingQuery(clone $this->getQuery())->count($this->con);

        $this->setNbResults($hasMaxRecordLimit ? min($count, $maxRecordLimit) : $count);

        $query = $this->getQuery()
            ->offset(0)
            ->limit(-1);

        if (0 === $this->getPage() || 0 === $this->getMaxPerPage()) {
            $this->setLastPage(0);

            return;
        }

        $this->setLastPage((int) ceil($this->getNbResults() / $this->getMaxPerPage()));

        $offset = ($this->getPage() - 1) * $this->getMaxPerPage();
        $query->offset($offset);

        if (!$hasMaxRecordLimit) {
            $query->limit($this->getMaxPerPage());

            return;
        }

        $query->limit(min($this->getMaxPerPage(), $maxRecordLimit - $offset));
    }

    /**
     * The query that counts the rows of the collection: the key alone when that cannot change
     * which rows are counted.
     */
    public static function countingQuery(ModelCriteria $query): ModelCriteria
    {
        $query->offset(0)->limit(-1);

        if (!self::countsByPrimaryKey($query)) {
            return $query;
        }

        $query->clearSelectColumns();

        foreach ($query->getTableMap()->getPrimaryKeys() as $primaryKey) {
            $query->addSelectColumn($primaryKey->getFullyQualifiedName());
        }

        return $query;
    }

    private static function countsByPrimaryKey(ModelCriteria $query): bool
    {
        if ([] === $query->getGroupByColumns()
            || null !== $query->getHaving()
            || \in_array(Criteria::DISTINCT, $query->getSelectModifiers(), true)
            || $query->hasSelectQueries()
            || null !== $query->getSelect()
            || [] === $query->getTableMap()->getPrimaryKeys()
        ) {
            return false;
        }

        foreach ($query->getGroupByColumns() as $groupByColumn) {
            if (!str_contains((string) $groupByColumn, '.')) {
                return false;
            }
        }

        return true;
    }
}
