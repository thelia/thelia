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
 * The combinations without a sale in the period, the biggest stock first: the quantity, the purchase
 * price (empty when not entered), the selling price excl. tax, the value at the purchase price when it
 * is entered and at the selling price otherwise (the figure of the screen), and the value at the
 * selling price. A combination with no stock is listed too. Without a period, from the first
 * order until today.
 */
class DormantStockExport extends AbstractStockReportExport
{
    public const USE_RANGE_DATE = true;

    public const FILE_NAME = 'dormant_stock';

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
        $price = self::sellingPriceSql();

        return $this->rowsOf(
            'SELECT pse.ref AS reference, pi.title AS title, pse.quantity AS quantity, pse.purchase_price AS purchase_price,
                ROUND('.$price.', 2) AS selling_price,
                ROUND(pse.quantity * COALESCE(pse.purchase_price, '.$price.', 0), 2) AS value,
                ROUND(pse.quantity * COALESCE('.$price.', 0), 2) AS selling_value
            FROM product_sale_elements pse
            JOIN product p ON p.id = pse.product_id
            LEFT JOIN product_i18n pi ON pi.id = p.id AND pi.locale = :locale
            LEFT JOIN product_price pp ON pp.product_sale_elements_id = pse.id AND pp.currency_id = '.self::currencyId().'
            WHERE p.virtual = 0 AND NOT EXISTS (
                SELECT 1 FROM order_product op '.self::salesJoin().'
                WHERE op.product_sale_elements_ref = pse.ref
            )
            ORDER BY pse.quantity DESC, pse.ref',
            true,
        );
    }
}
