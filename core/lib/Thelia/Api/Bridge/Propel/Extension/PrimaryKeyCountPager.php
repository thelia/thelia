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
use Propel\Runtime\Collection\Collection;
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
 * The page is read the same way: the keys of the page first, ranked by the query, then the
 * rows of those keys alone with every column the collection eager loads. Sorting the whole
 * listing with all those columns before keeping a page of it costs three times as much.
 *
 * A query whose count could read more than its joins and conditions keeps Propel's count and
 * page: a HAVING or a DISTINCT reads the selected columns, a subquery or an explicit select()
 * is a shape of its own, and a GROUP BY on an alias needs the column it names.
 */
final class PrimaryKeyCountPager extends PropelModelPager
{
    /**
     * Below this many rows, sorting them with their columns costs a few milliseconds, less than
     * the second statement that reading the keys first takes (155 categories: 2 ms).
     */
    private const KEYS_FIRST_FROM_ROWS = 500;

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
     * PropelModelPager::getResults(), the keys of the page first when the query is ranked on
     * its rows: the same rows, in the same order, with the same columns.
     */
    public function getResults(): Collection
    {
        if (null !== $this->results) {
            return parent::getResults();
        }

        $query = $this->getQuery();
        $primaryKeys = $query->getTableMap()->getPrimaryKeys();

        $primaryKey = reset($primaryKeys);

        // Only a long listing has enough rows to leave out, and only an integer key alone can be
        // written in the ORDER BY that keeps the rank of the keys.
        if ($this->getNbResults() < self::KEYS_FIRST_FROM_ROWS
            || !$this->haveToPaginate()
            || !self::countsByPrimaryKey($query)
            || 1 !== \count($primaryKeys)
            || \PDO::PARAM_INT !== $primaryKey->getPdoType()
            || $query->getLimit() <= 0
        ) {
            return parent::getResults();
        }

        $pageKeys = $this->pageKeys($query, $primaryKey->getPhpName());
        $pageQuery = (clone $query)->offset(0)->limit(-1)->clearOrderByColumns();

        $this->results = [] === $pageKeys
            ? $pageQuery->where('1 <> 1')->find($this->con)
            : $pageQuery
                ->filterBy($primaryKey->getPhpName(), $pageKeys, Criteria::IN)
                ->addAscendingOrderByColumn(\sprintf('FIELD(%s, %s)', $primaryKey->getFullyQualifiedName(), implode(', ', $pageKeys)))
                ->find($this->con);

        return parent::getResults();
    }

    /**
     * The keys of the page, in the order of the query. Clearing the selected columns clears the
     * virtual ones too: those an order of the query is written on stay, the others (the columns
     * the collection eager loads) are what the keys are read without.
     *
     * @return list<int>
     */
    private function pageKeys(ModelCriteria $query, string $primaryKeyName): array
    {
        $keysQuery = (clone $query)->clearSelectColumns();
        $orders = implode(' ', $query->getOrderByColumns());

        foreach ($query->getAsColumns() as $alias => $clause) {
            if (str_contains($orders, (string) $alias)) {
                $keysQuery->addAsColumn($alias, $clause);
            }
        }

        /** @var list<int|string|array<string, int|string>> $rows a key each, or the row with its virtual columns beside it */
        $rows = $keysQuery->select($primaryKeyName)->find($this->con)->getData();

        return array_values(array_unique(array_map(
            static fn (int|string|array $row): int => (int) (\is_array($row) ? $row[$primaryKeyName] : $row),
            $rows,
        )));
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
