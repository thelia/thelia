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
use Symfony\Contracts\Service\ResetInterface;
use Thelia\Domain\Credit\DTO\OutstandingAgeing;
use Thelia\Domain\Order\Sql\OrderAmountSql;
use Thelia\Domain\Payment\Enum\OrderPaymentPartState;
use Thelia\Domain\Report\ReportQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Customer;
use Thelia\Model\Map\OrderTableMap;
use Thelia\Model\OrderStatusQuery;

/**
 * What a customer owes the shop, read from the orders and the settlements, never kept as a counter
 * that would drift at the first incident.
 *
 * The outstanding is the sum, in the default currency of the shop, of what is left to settle on the
 * orders of the customer that count in it (`order.outstanding`), cancelled and refunded orders left
 * out, custom statuses standing for them included. The total of an order is the one the invoice
 * states ({@see OrderAmountSql}), taxes and postage included; the settlements that were not
 * cancelled come off it, as does what a gift card or a credit note paid of it until it is given
 * back, and an order never takes the outstanding below zero for the others (an
 * order edited down under what was settled owes nothing, it does not lend). Both are divided by
 * the rate the order was placed at, as the spending of a company is. One statement per figure,
 * never a walk over the orders.
 *
 * The shop setting `credit_outstanding_includes_unshipped` (1 by default; '0' is a value, not an
 * absence) says whether an order still to be shipped counts: at 0 only the orders that are
 * invoiced or shipped do.
 *
 * {@see outstandingOf()} is remembered for the request and is for display; a check that decides
 * on the credit, under the lock of a customer, reads {@see outstandingWithoutMemo()}. Nothing is
 * kept beyond the request: a stale outstanding is a financial risk.
 */
final class OutstandingCalculator implements ResetInterface
{
    public const string CONFIG_INCLUDES_UNSHIPPED = 'credit_outstanding_includes_unshipped';

    /** @var array<int, string> */
    private array $memo = [];

    /**
     * @return string a DECIMAL(16,6)
     */
    public function outstandingOf(Customer|int $customer): string
    {
        $customerId = $customer instanceof Customer ? (int) $customer->getId() : $customer;

        return $this->memo[$customerId] ??= $this->outstandingWithoutMemo($customerId);
    }

    /**
     * @return string a DECIMAL(16,6)
     */
    public function outstandingWithoutMemo(int $customerId, ?ConnectionInterface $connection = null): string
    {
        $sql = $this->countedOrdersSql().', remaining AS ('.$this->remainingSql().')
            SELECT CAST(COALESCE(SUM(remaining.amount), 0) AS DECIMAL(16,6)) FROM remaining';

        return $this->readColumn($sql, $customerId, $connection);
    }

    /**
     * What is left to settle on one order, in the currency of the order: its total less what
     * {@see self::settledOnOrder()} holds. Negative when the order was edited down under what was settled.
     *
     * @return string a DECIMAL(16,6)
     */
    public function balanceOfOrder(int $orderId, ?ConnectionInterface $connection = null): string
    {
        return CreditAmount::subtract(
            $this->totalOfOrder($orderId, $connection),
            $this->settledOnOrder($orderId, $connection),
        );
    }

    /**
     * What an order being placed leaves on account: its balance, less the instant parts about to be
     * taken by the payment that follows. Only the placement counts on them: a card never taken is owed.
     *
     * @return string a DECIMAL(16,6)
     */
    public function balanceLeftOnAccount(int $orderId, ?ConnectionInterface $connection = null): string
    {
        $connection ??= Propel::getConnection(OrderTableMap::DATABASE_NAME);

        $statement = $connection->prepare('SELECT CAST('.self::instantPartsSql('o', OrderPaymentPartState::PENDING).' AS DECIMAL(16,6)) FROM `order` AS o WHERE o.id = :order_id');
        $statement->bindValue('order_id', $orderId, \PDO::PARAM_INT);
        $statement->execute();

        return CreditAmount::subtract($this->balanceOfOrder($orderId, $connection), $this->decimal($statement->fetchColumn()));
    }

    /**
     * What the order costs, in its own currency.
     *
     * @return string a DECIMAL(16,6)
     */
    public function totalOfOrder(int $orderId, ?ConnectionInterface $connection = null): string
    {
        $connection ??= Propel::getConnection(OrderTableMap::DATABASE_NAME);

        $sql = 'WITH placed_order AS (
                SELECT o.id, o.discount, o.postage, '.OrderAmountSql::itemsTaxedTotal('o').' AS items_total
                FROM `order` AS o
                WHERE o.id = :order_id
            )
            SELECT CAST(COALESCE(SUM('.OrderAmountSql::orderTotal('placed_order', 'placed_order.items_total').'), 0) AS DECIMAL(16,6))
            FROM placed_order';

        $statement = $connection->prepare($sql);
        $statement->bindValue('order_id', $orderId, \PDO::PARAM_INT);
        OrderAmountSql::bindRoundingPivots($statement, $sql);
        $statement->execute();

        return $this->decimal($statement->fetchColumn());
    }

    /**
     * What was paid of the order, in its own currency: the settlements that were not cancelled, and
     * the parts an instant payment module took.
     *
     * @return string a DECIMAL(16,6)
     */
    public function settledOnOrder(int $orderId, ?ConnectionInterface $connection = null): string
    {
        $connection ??= Propel::getConnection(OrderTableMap::DATABASE_NAME);

        $statement = $connection->prepare('SELECT CAST('.self::settledSql('o').' AS DECIMAL(16,6)) FROM `order` AS o WHERE o.id = :order_id');
        $statement->bindValue('order_id', $orderId, \PDO::PARAM_INT);
        $statement->execute();

        return $this->decimal($statement->fetchColumn());
    }

    /**
     * What the customer still owes, by how long it is overdue on the given day.
     */
    public function ageingOf(int $customerId, ?\DateTimeImmutable $today = null, ?ConnectionInterface $connection = null): OutstandingAgeing
    {
        // A date written by DateTimeImmutable::format() holds nothing but digits and dashes.
        $day = "'".($today ?? new \DateTimeImmutable())->format('Y-m-d')."'";
        $bracket = static fn (string $condition): string => 'CAST(COALESCE(SUM(CASE WHEN '.$condition.' THEN remaining.amount END), 0) AS DECIMAL(16,6))';

        $sql = $this->countedOrdersSql().', remaining AS ('.$this->remainingSql().')
            SELECT
                '.$bracket('remaining.due_date IS NULL OR remaining.due_date >= '.$day).' AS not_due,
                '.$bracket('DATEDIFF('.$day.', remaining.due_date) BETWEEN 1 AND 30').' AS from_1_to_30,
                '.$bracket('DATEDIFF('.$day.', remaining.due_date) BETWEEN 31 AND 60').' AS from_31_to_60,
                '.$bracket('DATEDIFF('.$day.', remaining.due_date) BETWEEN 61 AND 90').' AS from_61_to_90,
                '.$bracket('DATEDIFF('.$day.', remaining.due_date) > 90').' AS over_90
            FROM remaining';

        $connection ??= Propel::getConnection(OrderTableMap::DATABASE_NAME);
        $statement = $connection->prepare($sql);
        $statement->bindValue('customer_id', $customerId, \PDO::PARAM_INT);
        OrderAmountSql::bindRoundingPivots($statement, $sql);
        $statement->execute();

        /** @var array<string, string|null>|false $row */
        $row = $statement->fetch(\PDO::FETCH_ASSOC);
        $row = false === $row ? [] : $row;

        return new OutstandingAgeing(
            $this->decimal($row['not_due'] ?? null),
            $this->decimal($row['from_1_to_30'] ?? null),
            $this->decimal($row['from_31_to_60'] ?? null),
            $this->decimal($row['from_61_to_90'] ?? null),
            $this->decimal($row['over_90'] ?? null),
        );
    }

    public function forget(int $customerId): void
    {
        unset($this->memo[$customerId]);
    }

    public function reset(): void
    {
        $this->memo = [];
    }

    /**
     * Whether an order still to be shipped counts in the outstanding.
     */
    public function includesUnshippedOrders(): bool
    {
        return '0' !== trim((string) ConfigQuery::read(self::CONFIG_INCLUDES_UNSHIPPED, '1'));
    }

    /**
     * What was paid of an order, as {@see self::settledOnOrder()} reads it.
     *
     * The primary part is the one left on account. The others are instant ones: owed while `pending`,
     * paid once `settled`, and owed again when `released`.
     *
     * @internal shared with {@see DuePaymentsReader}, so that both state the same figure
     */
    public static function settledSql(string $orderAlias): string
    {
        return '((SELECT COALESCE(SUM(settlement.amount), 0) FROM `order_settlement` AS settlement WHERE settlement.order_id = '.$orderAlias.'.id AND settlement.cancelled_at IS NULL)'
            .' + '.self::instantPartsSql($orderAlias, OrderPaymentPartState::SETTLED).')';
    }

    private static function instantPartsSql(string $orderAlias, OrderPaymentPartState $state): string
    {
        return '(SELECT COALESCE(SUM(part.amount), 0) FROM `order_payment_part` AS part WHERE part.order_id = '.$orderAlias.".id AND part.is_primary = 0 AND part.state = '".$state->value."')";
    }

    /**
     * The orders of the customer that count in the outstanding, with what was settled on each.
     */
    private function countedOrdersSql(): string
    {
        $where = 'o.customer_id = :customer_id AND o.outstanding = 1'
            .' AND NOT ('.ReportQuery::inList('o.status_id', [...OrderStatusQuery::getCanceledStatusIdList(), ...OrderStatusQuery::getRefundedStatusIdList()]).')';

        if (!$this->includesUnshippedOrders()) {
            $where .= " AND ((o.invoice_ref IS NOT NULL AND o.invoice_ref <> '') OR ".ReportQuery::inList('o.status_id', OrderStatusQuery::getSentStatusIdList()).')';
        }

        return 'WITH counted AS (
                SELECT
                    o.id,
                    o.due_date,
                    o.discount,
                    o.postage,
                    o.currency_rate,
                    '.OrderAmountSql::itemsTaxedTotal('o').' AS items_total,
                    '.self::settledSql('o').' AS settled
                FROM `order` AS o
                WHERE '.$where.'
            )';
    }

    /**
     * What is left of each counted order, never below zero, in the default currency.
     */
    private function remainingSql(): string
    {
        return 'SELECT
                counted.due_date,
                GREATEST(CAST('.OrderAmountSql::orderTotal('counted', 'counted.items_total').' AS DECIMAL(16,6)) - counted.settled, 0)
                    -- currency_rate is a FLOAT: read as stored, 0.85 is 0.8500000238..., which the checkout,
                    -- reading the rate as 0.85, would not judge alike.
                    / CASE WHEN counted.currency_rate > 0 THEN CAST(counted.currency_rate AS DECIMAL(16,6)) ELSE 1 END AS amount
            FROM counted';
    }

    private function readColumn(string $sql, int $customerId, ?ConnectionInterface $connection): string
    {
        $connection ??= Propel::getConnection(OrderTableMap::DATABASE_NAME);

        $statement = $connection->prepare($sql);
        $statement->bindValue('customer_id', $customerId, \PDO::PARAM_INT);
        OrderAmountSql::bindRoundingPivots($statement, $sql);
        $statement->execute();

        return $this->decimal($statement->fetchColumn());
    }

    private function decimal(mixed $value): string
    {
        return false === $value || null === $value || '' === $value ? '0.000000' : CreditAmount::normalize((string) $value);
    }
}
