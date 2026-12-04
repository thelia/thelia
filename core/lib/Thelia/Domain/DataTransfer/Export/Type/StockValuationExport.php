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

namespace Thelia\Domain\DataTransfer\Export\Type;

use Propel\Runtime\ActiveQuery\ModelCriteria;

/**
 * The stock in hand, a combination per row, biggest value first: the quantity, the purchase price
 * (empty when not entered), the selling price excl. tax, the value of the stock at the purchase price
 * when it is entered and at the selling price otherwise (the figure of the screen), and the value at
 * the selling price. A combination with no stock is not listed. Not a period report.
 */
class StockValuationExport extends AbstractStockReportExport
{
    public const FILE_NAME = 'stock_valuation';

    /** @var array<string, string> */
    protected array $orderAndAliases = [
        'reference' => 'Reference',
        'title' => 'Product',
        'quantity' => 'Quantity',
        'purchase_price' => 'Purchase price',
        'selling_price' => 'Selling price excl. tax',
        'value' => 'Value, purchase price else selling price',
        'selling_value' => 'Value at the selling price excl. tax',
    ];

    /**
     * @return list<array<string, string|int|float|null>>
     */
    protected function getData(): array|string|ModelCriteria
    {
        return $this->rowsOf(self::sql(), false);
    }

    private static function sql(): string
    {
        $price = self::sellingPriceSql();

        return 'SELECT pse.ref AS reference, pi.title AS title, pse.quantity AS quantity, pse.purchase_price AS purchase_price,
                ROUND('.$price.', 2) AS selling_price,
                ROUND(pse.quantity * COALESCE(pse.purchase_price, '.$price.', 0), 2) AS value,
                ROUND(pse.quantity * COALESCE('.$price.', 0), 2) AS selling_value
            FROM product_sale_elements pse
            JOIN product p ON p.id = pse.product_id
            LEFT JOIN product_i18n pi ON pi.id = p.id AND pi.locale = :locale
            LEFT JOIN product_price pp ON pp.product_sale_elements_id = pse.id AND pp.currency_id = '.self::currencyId().'
            WHERE p.virtual = 0 AND pse.quantity > 0
            ORDER BY pse.quantity * COALESCE(pse.purchase_price, '.$price.', 0) DESC, pse.ref';
    }
}
