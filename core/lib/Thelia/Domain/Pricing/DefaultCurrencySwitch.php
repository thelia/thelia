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

/**
 * Prepares the prices and the rates for another default currency. A price with no amount of its own
 * in a currency is read from the default currency: the one about to take over receives every amount
 * that was converted for it, at the rate in force, before the shop starts reading from it.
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

        foreach (self::PRICES as $table => [$names, $amounts]) {
            $this->writeThePricesOf($table, $names, $amounts, (int) $currentDefault->getId(), (int) $newDefault->getId(), $factor, $connection);
        }

        // The rates are the ones of the previous default currency: a currency the rate provider does
        // not know would keep a rate that means nothing any more.
        $connection->exec(\sprintf('UPDATE `currency` SET `rate` = `rate` / %.12F', $newRate));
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
