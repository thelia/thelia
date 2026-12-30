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

namespace Thelia\Domain\DataTransfer\Export;

use Thelia\Domain\Pricing\CurrencyConverter;
use Thelia\Model\Currency;
use Thelia\Model\CurrencyQuery;

/**
 * The prices of a combination as the shop sells them, for an export that reads the table product_price:
 * a price that follows the default currency is stored as 0 and sold at the converted price.
 */
final readonly class ConvertedPriceSql
{
    private int $defaultCurrencyId;

    private string $rate;

    public function __construct()
    {
        $converter = new CurrencyConverter();
        $rates = '';

        foreach (CurrencyQuery::create()->find() as $currency) {
            $rates .= \sprintf(' WHEN %d THEN %s', $currency->getId(), $converter->factorAsSql($currency));
        }

        $this->defaultCurrencyId = (int) Currency::getDefaultCurrency()->getId();
        $this->rate = \sprintf(
            'IF(product_price.from_default_currency = 1 AND product_price.currency_id <> %d AND default_price.price IS NOT NULL, CASE product_price.currency_id%s END, NULL)',
            $this->defaultCurrencyId,
            $rates,
        );
    }

    /**
     * To be joined after product_price.
     */
    public function join(): string
    {
        return 'LEFT JOIN product_price AS default_price ON default_price.product_sale_elements_id = product_price.product_sale_elements_id AND default_price.currency_id = '.$this->defaultCurrencyId;
    }

    /**
     * What the price of the default currency is multiplied by, NULL for a price of its own.
     */
    public function rate(): string
    {
        return $this->rate;
    }

    /**
     * @param 'price'|'promo_price' $column
     */
    public function amount(string $column): string
    {
        return \sprintf('COALESCE(ROUND(default_price.%1$s * %2$s, 6), product_price.%1$s)', $column, $this->rate);
    }
}
