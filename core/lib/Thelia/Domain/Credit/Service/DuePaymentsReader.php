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

namespace Thelia\Domain\Credit\Service;

use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;
use Thelia\Domain\Credit\DTO\DuePayment;
use Thelia\Domain\Credit\DTO\DuePaymentsFilter;
use Thelia\Domain\Credit\DTO\DuePaymentsPage;
use Thelia\Domain\Order\Sql\OrderAmountSql;
use Thelia\Domain\Report\ReportQuery;
use Thelia\Model\Map\OrderTableMap;
use Thelia\Model\OrderStatusQuery;

/**
 * The orders still to be settled, the oldest due date first (an order with no due date last), a page
 * at a time: what the account of a customer and the due payments screen list.
 *
 * It counts the very orders {@see OutstandingCalculator} counts (flagged `order.outstanding`, cancelled
 * and refunded left out, the unshipped ones following the same setting) and an order with nothing
 * left to settle is not listed, so the remaining amounts of a customer add up to their outstanding.
 * The selection, the count and the sum are computed by the database; nothing walks the orders.
 */
final readonly class DuePaymentsReader
{
    public const int PAGE_SIZE = 25;

    private const int EXPORT_CHUNK = 500;

    public function __construct(
        private OutstandingCalculator $calculator,
    ) {
    }

    public function page(DuePaymentsFilter $filter, int $page = 1, int $perPage = self::PAGE_SIZE, ?\DateTimeImmutable $today = null, ?ConnectionInterface $connection = null): DuePaymentsPage
    {
        $today ??= new \DateTimeImmutable();
        $connection ??= Propel::getConnection(OrderTableMap::DATABASE_NAME);
        $perPage = max(1, $perPage);

        [$count, $remainingTotal] = $this->totals($filter, $today, $connection);
        $lastPage = max(1, (int) ceil($count / $perPage));
        $page = min(max(1, $page), $lastPage);

        return new DuePaymentsPage(
            $this->rows($filter, $today, $connection, ($page - 1) * $perPage, $perPage),
            $count,
            $remainingTotal,
            $page,
            $lastPage,
        );
    }

    /**
     * Every row of the selection, read in chunks so that an export holds one chunk in memory.
     *
     * @return \Generator<int, DuePayment>
     */
    public function each(DuePaymentsFilter $filter, ?\DateTimeImmutable $today = null, ?ConnectionInterface $connection = null): \Generator
    {
        $today ??= new \DateTimeImmutable();
        $connection ??= Propel::getConnection(OrderTableMap::DATABASE_NAME);

        for ($offset = 0;; $offset += self::EXPORT_CHUNK) {
            $rows = $this->rows($filter, $today, $connection, $offset, self::EXPORT_CHUNK);
            yield from $rows;

            if (\count($rows) < self::EXPORT_CHUNK) {
                return;
            }
        }
    }

    /**
     * @return array{int, string}
     */
    private function totals(DuePaymentsFilter $filter, \DateTimeImmutable $today, ConnectionInterface $connection): array
    {
        $sql = $this->dueSql($filter, $today).'
            SELECT COUNT(*) AS due_count, CAST(COALESCE(SUM(due.remaining), 0) AS DECIMAL(16,6)) AS remaining_total FROM due';

        /** @var array{due_count: int|string, remaining_total: string|null} $row */
        $row = $this->run($sql, $filter, $connection)->fetch(\PDO::FETCH_ASSOC);

        return [(int) $row['due_count'], CreditAmount::normalize((string) ($row['remaining_total'] ?? '0'))];
    }

    /**
     * @return list<DuePayment>
     */
    private function rows(DuePaymentsFilter $filter, \DateTimeImmutable $today, ConnectionInterface $connection, int $offset, int $limit): array
    {
        $day = $this->day($today);
        $sql = $this->dueSql($filter, $today).'
            SELECT
                due.id, due.ref, due.customer_id, due.company_id, due.created_at, due.due_date,
                due.total, due.settled, due.balance, due.remaining,
                customer.firstname, customer.lastname,
                company.name AS company_name,
                currency.code AS currency_code,
                DATEDIFF('.$day.', due.due_date) AS days_overdue
            FROM due
            INNER JOIN customer ON customer.id = due.customer_id
            INNER JOIN currency ON currency.id = due.currency_id
            LEFT JOIN company ON company.id = due.company_id
            ORDER BY due.due_date IS NULL, due.due_date ASC, due.id ASC
            LIMIT '.max(1, $limit).' OFFSET '.max(0, $offset);

        $rows = [];
        foreach ($this->run($sql, $filter, $connection)->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $rows[] = new DuePayment(
                (int) $row['id'],
                (string) $row['ref'],
                (int) $row['customer_id'],
                trim($row['firstname'].' '.$row['lastname']),
                null === $row['company_id'] ? null : (int) $row['company_id'],
                null === $row['company_name'] ? null : (string) $row['company_name'],
                null === $row['created_at'] ? null : new \DateTimeImmutable((string) $row['created_at']),
                null === $row['due_date'] ? null : new \DateTimeImmutable((string) $row['due_date']),
                (string) $row['currency_code'],
                CreditAmount::normalize((string) $row['total']),
                CreditAmount::normalize((string) $row['settled']),
                CreditAmount::normalize((string) $row['balance']),
                CreditAmount::normalize((string) $row['remaining']),
                null === $row['days_overdue'] ? 0 : max(0, (int) $row['days_overdue']),
            );
        }

        return $rows;
    }

    private function run(string $sql, DuePaymentsFilter $filter, ConnectionInterface $connection): \PDOStatement|\Propel\Runtime\Connection\StatementInterface
    {
        $statement = $connection->prepare($sql);
        if (null !== $filter->customerId) {
            $statement->bindValue('customer_id', $filter->customerId, \PDO::PARAM_INT);
        }
        if (null !== $filter->companyId) {
            $statement->bindValue('company_id', $filter->companyId, \PDO::PARAM_INT);
        }
        OrderAmountSql::bindRoundingPivots($statement, $sql);
        $statement->execute();

        return $statement;
    }

    /**
     * The orders that count, each with its total, what was settled, the balance (all in the currency
     * of the order) and what it adds to the outstanding (default currency, never below zero), keeping
     * the ones with a balance left that sit in the bracket asked for.
     */
    private function dueSql(DuePaymentsFilter $filter, \DateTimeImmutable $today): string
    {
        $where = 'o.outstanding = 1'
            .' AND NOT ('.ReportQuery::inList('o.status_id', [...OrderStatusQuery::getCanceledStatusIdList(), ...OrderStatusQuery::getRefundedStatusIdList()]).')';

        if (!$this->calculator->includesUnshippedOrders()) {
            $where .= " AND ((o.invoice_ref IS NOT NULL AND o.invoice_ref <> '') OR ".ReportQuery::inList('o.status_id', OrderStatusQuery::getSentStatusIdList()).')';
        }
        if (null !== $filter->customerId) {
            $where .= ' AND o.customer_id = :customer_id';
        }
        if (null !== $filter->companyId) {
            $where .= ' AND o.company_id = :company_id';
        }
        if (null !== $filter->portfolioOfAdminId) {
            $where .= ' AND '.ReportQuery::portfolioCondition('o.customer_id', $filter->portfolioOfAdminId);
        }
        if (null !== $filter->saleUnitIds) {
            $where .= ' AND '.ReportQuery::inList('o.sale_unit_id', $filter->saleUnitIds);
        }

        $bracket = null === $filter->bracket ? '' : ' AND '.$filter->bracket->condition('priced.due_date', $this->day($today));

        return 'WITH counted AS (
                SELECT
                    o.id, o.ref, o.customer_id, o.company_id, o.currency_id, o.created_at, o.due_date,
                    o.discount, o.postage, o.currency_rate,
                    '.OrderAmountSql::itemsTaxedTotal('o').' AS items_total,
                    '.OutstandingCalculator::settledSql('o').' AS settled
                FROM `order` AS o
                WHERE '.$where.'
            ), priced AS (
                SELECT counted.*, CAST('.OrderAmountSql::orderTotal('counted', 'counted.items_total').' AS DECIMAL(16,6)) AS total
                FROM counted
            ), due AS (
                SELECT
                    priced.id, priced.ref, priced.customer_id, priced.company_id, priced.currency_id, priced.created_at, priced.due_date,
                    priced.total, priced.settled,
                    CAST(priced.total - priced.settled AS DECIMAL(16,6)) AS balance,
                    CAST(GREATEST(priced.total - priced.settled, 0) / CASE WHEN priced.currency_rate > 0 THEN '.OrderAmountSql::exchangeRate('priced.currency_rate').' ELSE 1 END AS DECIMAL(16,6)) AS remaining
                FROM priced
                WHERE priced.total - priced.settled > 0'.$bracket.'
            )';
    }

    private function day(\DateTimeImmutable $today): string
    {
        // A date written by DateTimeImmutable::format() holds nothing but digits and dashes.
        return "'".$today->format('Y-m-d')."'";
    }
}
