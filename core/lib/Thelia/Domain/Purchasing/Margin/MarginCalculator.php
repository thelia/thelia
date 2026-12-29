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

namespace Thelia\Domain\Purchasing\Margin;

use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Connection\StatementInterface;
use Propel\Runtime\Propel;
use Thelia\Domain\Order\Sql\OrderAmountSql;
use Thelia\Domain\Payment\Enum\PaymentTransactionState;
use Thelia\Domain\Payment\Enum\PaymentTransactionType;
use Thelia\Domain\Purchasing\Enum\MarginGrouping;
use Thelia\Domain\Report\ReportQuery;
use Thelia\Domain\Report\Sales\SalesReportCriteria;
use Thelia\Domain\Report\Sales\StatusScope;
use Thelia\Model\Currency;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderReturn;
use Thelia\Model\OrderReturnStatus;
use Thelia\Model\OrderStatusQuery;

/**
 * The one place margins are computed: of a price, of an order, over a period.
 *
 * Everything excludes taxes and is expressed in the default currency. The cost of a line is
 * the unit cost frozen on it when the order was placed (order_product.unit_cost), never the
 * cost of today. On an order:
 * - the goods count, the postage does not; a service (a gift wrapping) has no cost and is left
 *   out like the postage;
 * - the order discount is shared over the lines in proportion to their total, untaxed at the
 *   rate of each line, as RefundAmountCalculator shares it on a refund;
 * - a refund lowers the revenue: the quantity received on a settled return, unless the customer
 *   was given an exchange, or the whole line when the order status is refunded. So does a refund
 *   recorded in the payment journal of the order (a goodwill gesture made outside the payment
 *   provider included): its amount, taxes included, is brought back to an amount excluding taxes
 *   at the rates of the lines. The journal has no link to the returns, and the refund of a return
 *   is often recorded in it: only what it gives back beyond the amounts to refund of the settled
 *   returns lowers the revenue a second time. A gesture recorded on an order whose return was
 *   refunded outside the journal is therefore covered by that return, up to its amount. The refunds that
 *   had given everything back before the order was paid again count no more. A refund of
 *   the journal does not say what it gives back: it is shared between the goods and the postage in
 *   proportion to their part of the total of the order taxes included (goods after discount,
 *   postage), only the part of the goods lowers the revenue, and what it takes off the goods never
 *   exceeds their revenue taxes included, so the revenue of the goods is never negative;
 * - a returned article received as resellable is back in stock: its cost is taken off;
 * - a line without cost is left out of the margin and counted apart, never as a cost of zero;
 * - the cost of a pack is on the pack line, its components carry none.
 * Amounts come out of SQL as DECIMAL and are added up as whole millionths, never as floats.
 */
final readonly class MarginCalculator
{
    public function __construct(private ?ConnectionInterface $connection = null)
    {
    }

    /**
     * The margin of a price against a cost, both excluding taxes; null when the cost is unknown.
     */
    public static function ofPrice(string $priceExcludingTaxes, ?string $cost): ?Margin
    {
        if (null === $cost || '' === trim($cost)) {
            return null;
        }

        return self::marginOf(MarginDecimal::toMicro($priceExcludingTaxes), MarginDecimal::toMicro($cost));
    }

    public function forOrder(int $orderId): OrderMargin
    {
        $sql = 'WITH '.$this->figureSql('o.id = :order_id').'
            SELECT margin_figure.revenue, margin_figure.cost FROM margin_figure';

        $revenue = 0;
        $cost = 0;
        $withoutCost = 0;
        $linesWithoutCost = 0;
        $linesWithCost = 0;

        foreach ($this->fetchAll($sql, ['order_id' => $orderId]) as $row) {
            if (null === $row['cost']) {
                $withoutCost += MarginDecimal::toMicro((string) $row['revenue']);
                ++$linesWithoutCost;

                continue;
            }

            $revenue += MarginDecimal::toMicro((string) $row['revenue']);
            $cost += MarginDecimal::toMicro((string) $row['cost']);
            ++$linesWithCost;
        }

        return new OrderMargin(
            MarginDecimal::fromMicro($revenue),
            MarginDecimal::fromMicro($cost),
            $linesWithCost > 0 ? self::marginOf($revenue, $cost) : null,
            MarginDecimal::fromMicro($withoutCost),
            $linesWithoutCost,
        );
    }

    /**
     * The margin of the orders created in the period, both bounds included, grouped as asked,
     * largest margin first. Only the paid orders count, as in the sales forecast: an order not
     * paid, cancelled or refunded is no revenue. The sale units narrow the orders as the sales
     * reports narrow them; null narrows nothing. The portfolio narrows them to the orders of the
     * customers of a sales representative, given by the id of their administrator; an administrator
     * who is not a sales representative narrows nothing.
     *
     * @param list<int>|null $saleUnitIds
     *
     * @return list<MarginReportRow>
     */
    public function report(\DateTimeImmutable $from, \DateTimeImmutable $to, MarginGrouping $by, ?array $saleUnitIds = null, string $locale = 'en_US', ?int $portfolioOfAdminId = null): array
    {
        $criteria = new SalesReportCriteria($from, $to, StatusScope::Paid, $saleUnitIds, $portfolioOfAdminId);
        $condition = 'o.created_at >= :from AND o.created_at <= :to'
            .ReportQuery::scopeCondition($criteria);

        $key = match ($by) {
            MarginGrouping::Product => '(SELECT MIN(product.id) FROM product WHERE product.ref = margin_figure.product_ref)',
            MarginGrouping::Category => '(SELECT MIN(product_category.category_id) FROM product_category INNER JOIN product ON product.id = product_category.product_id WHERE product.ref = margin_figure.product_ref AND product_category.default_category = 1)',
            MarginGrouping::Supplier => '(SELECT MIN(link.supplier_id) FROM product_sale_elements_supplier AS link WHERE link.product_sale_elements_id = margin_figure.product_sale_elements_id AND link.is_main = 1)',
        };

        $sql = 'WITH '.$this->figureSql($condition).',
            grouped_figure AS (
                SELECT '.$key.' AS group_key, margin_figure.*
                FROM margin_figure
            )
            SELECT
                grouped_figure.group_key,
                '.(MarginGrouping::Product === $by ? 'grouped_figure.product_ref' : 'NULL').' AS reference,
                '.(MarginGrouping::Product === $by ? 'MAX(grouped_figure.title)' : 'NULL').' AS label,
                CAST(COALESCE(SUM(CASE WHEN grouped_figure.cost IS NOT NULL THEN grouped_figure.revenue ELSE 0 END), 0) AS DECIMAL(30,6)) AS revenue,
                CAST(COALESCE(SUM(grouped_figure.cost), 0) AS DECIMAL(30,6)) AS cost,
                CAST(COALESCE(SUM(CASE WHEN grouped_figure.cost IS NULL THEN grouped_figure.revenue ELSE 0 END), 0) AS DECIMAL(30,6)) AS revenue_without_cost,
                COUNT(grouped_figure.cost) AS lines_with_cost,
                SUM(grouped_figure.quantity) AS quantity
            FROM grouped_figure
            GROUP BY grouped_figure.group_key'.(MarginGrouping::Product === $by ? ', grouped_figure.product_ref' : '');

        $rows = [];

        foreach ($this->fetchAll($sql, ['from' => ReportQuery::sqlDate($from), 'to' => ReportQuery::sqlDate($to)]) as $row) {
            $revenue = MarginDecimal::toMicro((string) $row['revenue']);
            $cost = MarginDecimal::toMicro((string) $row['cost']);
            $groupKey = null === $row['group_key'] ? null : (int) $row['group_key'];

            $rows[] = new MarginReportRow(
                $by,
                $groupKey,
                null === $row['reference'] ? null : (string) $row['reference'],
                null === $row['label'] ? null : (string) $row['label'],
                MarginDecimal::fromMicro($revenue),
                MarginDecimal::fromMicro($cost),
                (int) $row['lines_with_cost'] > 0 ? self::marginOf($revenue, $cost) : null,
                MarginDecimal::fromMicro(MarginDecimal::toMicro((string) $row['revenue_without_cost'])),
                round((float) $row['quantity'], 3) + 0.0,
            );
        }

        $rows = $this->labelled($rows, $by, $locale);

        // Largest margin first, the rows without any cost last, then by key for a stable order.
        usort($rows, static fn (MarginReportRow $first, MarginReportRow $second): int => [null === $first->margin, -MarginDecimal::toMicro($first->margin->amount ?? '0'), $first->key ?? \PHP_INT_MAX]
            <=> [null === $second->margin, -MarginDecimal::toMicro($second->margin->amount ?? '0'), $second->key ?? \PHP_INT_MAX]);

        return $rows;
    }

    /**
     * The rows of a report added up: what the whole period sold, and how much of it without cost.
     *
     * @param list<MarginReportRow> $rows
     */
    public static function totalOf(array $rows, MarginGrouping $by): MarginReportRow
    {
        $revenue = 0;
        $cost = 0;
        $withoutCost = 0;
        $quantity = 0.0;
        $withMargin = false;

        foreach ($rows as $row) {
            $revenue += MarginDecimal::toMicro($row->revenue);
            $cost += MarginDecimal::toMicro($row->cost);
            $withoutCost += MarginDecimal::toMicro($row->revenueWithoutCost);
            $quantity += $row->quantity;
            $withMargin = $withMargin || null !== $row->margin;
        }

        return new MarginReportRow(
            $by,
            null,
            null,
            null,
            MarginDecimal::fromMicro($revenue),
            MarginDecimal::fromMicro($cost),
            $withMargin ? self::marginOf($revenue, $cost) : null,
            MarginDecimal::fromMicro($withoutCost),
            round($quantity, 3) + 0.0,
        );
    }

    private static function marginOf(int $revenue, int $cost): Margin
    {
        $amount = $revenue - $cost;

        return new Margin(
            MarginDecimal::fromMicro($amount),
            MarginDecimal::percentOf($amount, $revenue),
            MarginDecimal::quotient($revenue, $cost),
        );
    }

    /**
     * One row per order line that can carry a cost (product and bundle lines), with its
     * revenue excluding taxes net of its share of the discount and of what was refunded, and
     * its cost net of what came back to the stock. `cost` is NULL when the line has none.
     * MariaDB merges a common table expression into the query that reads it, and would compute
     * the amounts of an order and of a line at each reading: DISTINCT, over rows their id makes
     * unique, keeps each a table of its own.
     *
     * @param string $orderCondition a condition on the order `o`
     */
    private function figureSql(string $orderCondition): string
    {
        $quantity = 'CAST('.OrderAmountSql::soldQuantity('op').' AS DECIMAL(20,3))';
        $refundedStatuses = ReportQuery::inList('margin_order.status_id', OrderStatusQuery::getRefundedStatusIdList());

        return 'margin_order AS (
                SELECT DISTINCT
                    o.id,
                    o.currency_id,
                    o.currency_rate,
                    o.status_id,
                    CAST('.OrderAmountSql::itemsTaxedTotal('o').' AS DECIMAL(30,6)) AS items_total,
                    CAST(COALESCE(o.discount, 0) AS DECIMAL(30,6)) AS discount,
                    CAST(COALESCE(o.postage, 0) AS DECIMAL(30,6)) AS postage,
                    CAST(CASE
                        WHEN '.ReportQuery::inList('o.status_id', OrderStatusQuery::getRefundedStatusIdList()).' THEN 0
                        ELSE GREATEST(0, COALESCE((
                            SELECT SUM(payment_refund.amount)
                            FROM order_payment_transaction AS payment_refund
                            WHERE payment_refund.order_id = o.id
                                AND payment_refund.type = \''.PaymentTransactionType::REFUND->value.'\'
                                AND payment_refund.state = \''.PaymentTransactionState::SUCCEEDED->value.'\'
                                AND payment_refund.id > '.self::lastRecaptureSql().'
                        ), 0) - '.self::settledReturnsRefundSql().')
                    END AS DECIMAL(30,6)) AS payment_refund
                FROM `order` AS o
                WHERE '.$orderCondition.'
            ),
            margin_line AS (
                SELECT DISTINCT
                    op.id AS line_id,
                    op.order_id,
                    op.product_ref,
                    op.product_sale_elements_id,
                    op.title,
                    op.unit_cost,
                    '.$quantity.' AS quantity,
                    CAST('.OrderAmountSql::lineTotal('op', 'op.order_id', false).' AS DECIMAL(30,6)) AS line_total,
                    margin_order.items_total,
                    LEAST(margin_order.discount, margin_order.items_total) AS discount,
                    LEAST(
                        margin_order.items_total - LEAST(margin_order.discount, margin_order.items_total),
                        CASE
                            WHEN margin_order.items_total - LEAST(margin_order.discount, margin_order.items_total) + margin_order.postage > 0
                                THEN margin_order.payment_refund
                                    * (margin_order.items_total - LEAST(margin_order.discount, margin_order.items_total))
                                    / (margin_order.items_total - LEAST(margin_order.discount, margin_order.items_total) + margin_order.postage)
                            ELSE 0
                        END
                    ) AS payment_refund,
                    CASE
                        WHEN '.$refundedStatuses.' THEN '.$quantity.'
                        ELSE LEAST('.$quantity.', '.self::returnedQuantitySql([OrderReturnStatus::CODE_SETTLED], 'AND COALESCE(order_return.expected_resolution, \'\') <> \''.OrderReturn::RESOLUTION_EXCHANGE.'\'').')
                    END AS refunded_quantity,
                    LEAST('.$quantity.', '.self::returnedQuantitySql([OrderReturnStatus::CODE_SETTLED], 'AND return_line.resellable = 1 AND COALESCE(order_return.expected_resolution, \'\') <> \''.OrderReturn::RESOLUTION_EXCHANGE.'\'').') AS restocked_quantity,
                    CASE
                        WHEN margin_order.currency_id = :default_currency_id OR margin_order.currency_rate <= 0 THEN 1
                        ELSE CAST(:default_currency_rate / '.OrderAmountSql::exchangeRate('margin_order.currency_rate').' AS DECIMAL(40,20))
                    END AS to_default
                FROM margin_order
                INNER JOIN order_product AS op ON op.order_id = margin_order.id
                WHERE op.line_type IN (\''.OrderProduct::LINE_TYPE_PRODUCT.'\', \''.OrderProduct::LINE_TYPE_BUNDLE.'\')
            ),
            margin_figure AS (
                SELECT
                    margin_line.line_id,
                    margin_line.order_id,
                    margin_line.product_ref,
                    margin_line.product_sale_elements_id,
                    margin_line.title,
                    margin_line.quantity - margin_line.refunded_quantity AS quantity,
                    CAST(CASE
                        WHEN margin_line.quantity > 0 THEN
                            (margin_line.line_total - CASE
                                WHEN margin_line.items_total > 0 THEN margin_line.discount * margin_line.line_total / margin_line.items_total
                                ELSE 0
                            END)
                            * (margin_line.quantity - margin_line.refunded_quantity) / margin_line.quantity
                            * margin_line.to_default
                            - CASE
                                WHEN margin_line.items_total > 0 THEN margin_line.payment_refund * margin_line.line_total / margin_line.items_total * margin_line.to_default
                                ELSE 0
                            END
                        ELSE 0
                    END AS DECIMAL(30,6)) AS revenue,
                    CASE
                        WHEN margin_line.unit_cost IS NULL THEN NULL
                        ELSE CAST(margin_line.unit_cost * (margin_line.quantity - margin_line.restocked_quantity) AS DECIMAL(30,6))
                    END AS cost
                FROM margin_line
            )';
    }

    /**
     * The quantity of the line `op` received back on its returns in the given statuses, read
     * through the equivalent code of a status the shop created.
     *
     * @param list<string> $statusCodes
     */
    private static function returnedQuantitySql(array $statusCodes, string $extraCondition): string
    {
        return '(
                        SELECT CAST(COALESCE(SUM(ROUND(return_line.quantity_received, 3)), 0) AS DECIMAL(20,3))
                        FROM order_return_line AS return_line
                        INNER JOIN order_return ON order_return.id = return_line.order_return_id
                        INNER JOIN order_return_status AS return_status ON return_status.id = order_return.status_id
                        WHERE return_line.order_product_id = op.id
                            AND '.self::returnStatusSql($statusCodes).'
                            '.$extraCondition.'
                    )';
    }

    /**
     * The amounts to refund, taxes included, of the settled returns of the order `o`, the
     * exchanges left out: what the refunds of the journal give back a second time.
     */
    private static function settledReturnsRefundSql(): string
    {
        return '(
                            SELECT COALESCE(SUM(order_return.refund_amount), 0)
                            FROM order_return
                            INNER JOIN order_return_status AS return_status ON return_status.id = order_return.status_id
                            WHERE order_return.order_id = o.id
                                AND '.self::returnStatusSql([OrderReturnStatus::CODE_SETTLED]).'
                                AND COALESCE(order_return.expected_resolution, \'\') <> \''.OrderReturn::RESOLUTION_EXCHANGE.'\'
                        )';
    }

    /**
     * The id of the last capture of the order `o` written while the journal held nothing: the
     * payment itself or, after a refund of everything, the one that collected the order again.
     * Zero without any.
     */
    private static function lastRecaptureSql(): string
    {
        $succeeded = '\''.PaymentTransactionState::SUCCEEDED->value.'\'';

        return 'COALESCE((
                                    SELECT MAX(recapture.id)
                                    FROM order_payment_transaction AS recapture
                                    WHERE recapture.order_id = o.id
                                        AND recapture.type = \''.PaymentTransactionType::CAPTURE->value.'\'
                                        AND recapture.state = '.$succeeded.'
                                        AND 0 = (
                                            SELECT COALESCE(SUM(CASE earlier.type
                                                WHEN \''.PaymentTransactionType::CAPTURE->value.'\' THEN earlier.amount
                                                WHEN \''.PaymentTransactionType::REFUND->value.'\' THEN -earlier.amount
                                                ELSE 0
                                            END), 0)
                                            FROM order_payment_transaction AS earlier
                                            WHERE earlier.order_id = o.id
                                                AND earlier.state = '.$succeeded.'
                                                AND earlier.id < recapture.id
                                        )
                                ), 0)';
    }

    /**
     * @param list<string> $statusCodes
     */
    private static function returnStatusSql(array $statusCodes): string
    {
        $codes = implode(', ', array_map(static fn (string $code): string => "'".$code."'", $statusCodes));

        return 'CASE
                                WHEN return_status.protected_status = 1 OR COALESCE(return_status.equivalent_code, \'\') = \'\' THEN return_status.code
                                ELSE return_status.equivalent_code
                            END IN ('.$codes.')';
    }

    /**
     * @param list<MarginReportRow> $rows
     *
     * @return list<MarginReportRow>
     */
    private function labelled(array $rows, MarginGrouping $by, string $locale): array
    {
        $keys = array_values(array_filter(array_map(static fn (MarginReportRow $row): ?int => $row->key, $rows), static fn (?int $key): bool => null !== $key));

        if (MarginGrouping::Product === $by || [] === $keys) {
            return $rows;
        }

        $sql = MarginGrouping::Category === $by
            ? 'SELECT category.id, COALESCE(MAX(CASE WHEN category_i18n.locale = :locale THEN category_i18n.title END), MIN(category_i18n.title)) AS label
                FROM category LEFT JOIN category_i18n ON category_i18n.id = category.id
                WHERE '.ReportQuery::inList('category.id', $keys).' GROUP BY category.id'
            : 'SELECT supplier.id, supplier.name AS label FROM supplier WHERE '.ReportQuery::inList('supplier.id', $keys);
        $parameters = MarginGrouping::Category === $by ? ['locale' => $locale] : [];
        $labels = [];

        foreach ($this->fetchAll($sql, $parameters) as $row) {
            $labels[(int) $row['id']] = null === $row['label'] ? null : (string) $row['label'];
        }

        return array_map(static fn (MarginReportRow $row): MarginReportRow => null === $row->key ? $row : new MarginReportRow(
            $row->groupedBy,
            $row->key,
            $row->reference,
            $labels[$row->key] ?? null,
            $row->revenue,
            $row->cost,
            $row->margin,
            $row->revenueWithoutCost,
            $row->quantity,
        ), $rows);
    }

    /**
     * @param array<string, scalar> $parameters
     *
     * @return list<array<string, mixed>>
     */
    private function fetchAll(string $sql, array $parameters): array
    {
        $statement = ($this->connection ?? Propel::getConnection())->prepare($sql);

        if (!$statement instanceof StatementInterface) {
            throw new \RuntimeException('The margin statement could not be prepared.');
        }

        OrderAmountSql::bindRoundingPivots($statement, $sql);

        if (str_contains($sql, ':default_currency_id')) {
            $defaultCurrency = Currency::getDefaultCurrency();
            $statement->bindValue('default_currency_id', (int) $defaultCurrency->getId(), \PDO::PARAM_INT);
            $statement->bindValue('default_currency_rate', (string) (float) $defaultCurrency->getRate());
        }

        foreach ($parameters as $name => $value) {
            $statement->bindValue($name, $value);
        }

        $statement->execute();
        $rows = [];

        while (false !== ($row = $statement->fetch(\PDO::FETCH_ASSOC))) {
            $rows[] = $row;
        }

        return $rows;
    }
}
