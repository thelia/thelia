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

use ApiPlatform\Metadata\Operation;
use Propel\Runtime\ActiveQuery\ModelCriteria;
use Thelia\Api\Resource\SupplierOrder;
use Thelia\Domain\Purchasing\Enum\SupplierOrderState;
use Thelia\Domain\Purchasing\SupplierOrder\ExpectedQuantityReader;
use Thelia\Model\SupplierOrderQuery;

/**
 * Reads, with each supplier order of a list, its total, whether it is late and the code of its
 * currency: subqueries of the order query bring them back on the row of the order, so a list
 * costs the same number of statements whatever its length.
 */
final readonly class SupplierOrderSummaryExtension implements QueryCollectionExtensionInterface
{
    /** The total excluding taxes of the lines with a price, in millionths of the currency. */
    public const string TOTAL_IN_MILLIONTHS = 'SummaryTotalInMillionths';

    /** 1 when a line still expected is past its date, on an order that awaits goods. */
    public const string LATE = 'SummaryLate';

    public const string CURRENCY_CODE = 'SummaryCurrencyCode';

    public function applyToCollection(ModelCriteria $query, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        if (SupplierOrder::class !== $resourceClass || !$query instanceof SupplierOrderQuery) {
            return;
        }

        // An exact decimal before rounding: the same total, to the millionth, as the order read alone.
        $query->withColumn(
            '(SELECT COALESCE(SUM(ROUND(CAST(`summary_line`.`quantity` AS DECIMAL(30,10)) * `summary_line`.`unit_price` * 1000000)), 0)'
            .' FROM `supplier_order_line` `summary_line`'
            .' WHERE `summary_line`.`supplier_order_id` = `supplier_order`.`id` AND `summary_line`.`unit_price` IS NOT NULL)',
            self::TOTAL_IN_MILLIONTHS,
        );

        // Today of PHP, as for the order read alone, not of the database server.
        $query->withColumn(\sprintf(
            "(CASE WHEN `supplier_order`.`state` IN ('%s', '%s') AND EXISTS (SELECT 1 FROM `supplier_order_line` `late_line`"
            .' WHERE `late_line`.`supplier_order_id` = `supplier_order`.`id`'
            ." AND COALESCE(`late_line`.`confirmed_on`, `late_line`.`expected_on`) < '%s'"
            .' AND COALESCE(`late_line`.`confirmed_quantity`, `late_line`.`quantity`) - `late_line`.`received_quantity` > %F) THEN 1 ELSE 0 END)',
            SupplierOrderState::Sent->value,
            SupplierOrderState::PartiallyReceived->value,
            (new \DateTimeImmutable('today'))->format('Y-m-d'),
            // The quantities are doubles: 0.3 then 0.6 received leave a crumb of 0.9 that is nothing.
            ExpectedQuantityReader::NOTHING,
        ), self::LATE);

        $query->withColumn(
            '(SELECT `summary_currency`.`code` FROM `currency` `summary_currency` WHERE `summary_currency`.`id` = `supplier_order`.`currency_id`)',
            self::CURRENCY_CODE,
        );
    }
}
