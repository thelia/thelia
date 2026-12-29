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

namespace Thelia\Domain\Pricing;

use Propel\Runtime\Connection\ConnectionInterface;
use Thelia\Model\Currency;
use Thelia\Model\Sale;

/**
 * Prepares the prices and the rates for another default currency. A price with no amount of its own
 * in a currency is read from the default currency: the one about to take over receives every amount
 * that was converted for it, at the rate in force, before the shop starts reading from it. So do the
 * discounts of the operations that followed those prices.
 */
final readonly class DefaultCurrencySwitch
{
    /**
     * The tables whose prices follow the default currency: the columns that name a price, then the
     * amounts it holds.
     */
    private const array PRICES = [
        'product_price' => [['product_sale_elements_id'], ['price', 'promo_price']],
        'sale_unit_product_price' => [['sale_unit_id', 'product_sale_elements_id'], ['price', 'promo_price']],
        'customer_group_product_price' => [['customer_group_id', 'product_sale_elements_id'], ['price', 'promo_price']],
        'subscription_plan_price' => [['subscription_plan_id'], ['price']],
    ];

    /**
     * To run in the transaction that moves the default flag, before it moves.
     *
     * A currency with no usable rate converts nothing: its prices stay as they are.
     */
    public function prepare(Currency $currentDefault, Currency $newDefault, ConnectionInterface $connection): void
    {
        $currentRate = (float) $currentDefault->getRate();
        $newRate = (float) $newDefault->getRate();

        if ($currentRate <= 0.0 || $newRate <= 0.0) {
            return;
        }

        $factor = \sprintf('%.12F', $newRate / $currentRate);

        // Before the prices: it reads which of them were typed in the currency taking over.
        $this->writeTheSaleDiscountsOf((int) $currentDefault->getId(), (int) $newDefault->getId(), $factor, $connection);

        foreach (self::PRICES as $table => [$names, $amounts]) {
            $this->writeThePricesOf($table, $names, $amounts, (int) $currentDefault->getId(), (int) $newDefault->getId(), $factor, $connection);
        }

        // The rates are the ones of the previous default currency: a currency the rate provider does
        // not know would keep a rate that means nothing any more.
        $connection->exec(\sprintf('UPDATE `currency` SET `rate` = `rate` / %.12F', $newRate));
    }

    /**
     * A public operation discounts a price converted from the default currency by that conversion, whatever
     * it says for the currency: the one taking over gets the discount of the previous default currency,
     * unless it has one of its own or a price of its own was typed among the products of the operation.
     * A reserved operation only ever applies the discount written for the currency.
     */
    private function writeTheSaleDiscountsOf(int $currentDefaultId, int $newDefaultId, string $factor, ConnectionInterface $connection): void
    {
        $connection->exec(\sprintf(
            'INSERT INTO `sale_offset_currency` (`sale_id`, `currency_id`, `price_offset_value`)
             SELECT typed.`sale_id`, %1$d, IF(sale.`price_offset_type` = %2$d, ROUND(typed.`price_offset_value` * %3$s, 2), typed.`price_offset_value`)
             FROM `sale_offset_currency` typed
             INNER JOIN `sale` ON sale.`id` = typed.`sale_id` AND sale.`audience_mode` = %4$d
             LEFT JOIN `sale_offset_currency` own ON own.`sale_id` = typed.`sale_id` AND own.`currency_id` = %1$d
             WHERE typed.`currency_id` = %5$d AND COALESCE(own.`price_offset_value`, 0) = 0
             AND NOT EXISTS (
                 SELECT 1 FROM `sale_product`
                 INNER JOIN `product_sale_elements` pse ON pse.`product_id` = sale_product.`product_id`
                 INNER JOIN `product_price` price ON price.`product_sale_elements_id` = pse.`id`
                 WHERE sale_product.`sale_id` = typed.`sale_id` AND price.`currency_id` = %1$d AND price.`from_default_currency` = 0
             )
             ON DUPLICATE KEY UPDATE `price_offset_value` = VALUES(`price_offset_value`)',
            $newDefaultId,
            Sale::OFFSET_TYPE_AMOUNT,
            $factor,
            Sale::AUDIENCE_MODE_PUBLIC,
            $currentDefaultId,
        ));
    }

    /**
     * @param list<string> $names
     * @param list<string> $amounts
     */
    private function writeThePricesOf(string $table, array $names, array $amounts, int $currentDefaultId, int $newDefaultId, string $factor, ConnectionInterface $connection): void
    {
        $sameName = implode(' AND ', array_map(static fn (string $name): string => "own.`$name` = typed.`$name`", $names));

        // An amount left empty beside a typed one followed the rate too.
        $connection->exec(\sprintf(
            'UPDATE `%1$s` own INNER JOIN `%1$s` typed ON %2$s AND typed.`currency_id` = %3$d
             SET %4$s, own.`updated_at` = NOW()
             WHERE own.`currency_id` = %5$d AND (own.`from_default_currency` = 1 OR %6$s)',
            $table,
            $sameName,
            $currentDefaultId,
            implode(', ', array_map(static fn (string $amount): string => "own.`$amount` = IF(own.`from_default_currency` = 1, typed.`$amount` * $factor, COALESCE(own.`$amount`, typed.`$amount` * $factor))", $amounts)),
            $newDefaultId,
            implode(' OR ', array_map(static fn (string $amount): string => "(own.`$amount` IS NULL AND typed.`$amount` IS NOT NULL)", $amounts)),
        ));

        $connection->exec(\sprintf(
            'INSERT INTO `%1$s` (%2$s, `currency_id`, `from_default_currency`, `created_at`, `updated_at`)
             SELECT %3$s, %4$s, %5$d, 0, NOW(), NOW()
             FROM `%1$s` typed LEFT JOIN `%1$s` own ON %6$s AND own.`currency_id` = %5$d
             WHERE typed.`currency_id` = %7$d AND own.`currency_id` IS NULL',
            $table,
            implode(', ', array_map(static fn (string $column): string => "`$column`", [...$names, ...$amounts])),
            implode(', ', array_map(static fn (string $name): string => "typed.`$name`", $names)),
            implode(', ', array_map(static fn (string $amount): string => "typed.`$amount` * $factor", $amounts)),
            $newDefaultId,
            $sameName,
            $currentDefaultId,
        ));

        // The amounts just written are the ones to read from now on, and the ones typed in the currency
        // that was the default one stay typed.
        $connection->exec(\sprintf('UPDATE `%s` SET `from_default_currency` = 0 WHERE `currency_id` IN (%d, %d) AND `from_default_currency` = 1', $table, $currentDefaultId, $newDefaultId));
    }
}
