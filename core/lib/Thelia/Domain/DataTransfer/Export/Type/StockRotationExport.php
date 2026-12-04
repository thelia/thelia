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
 * The rotation of every combination over the period, the slowest first: the quantity in stock, the
 * quantity sold and the rotation, which is the quantity sold over the average stock. The average
 * stock is an estimate, the stock now plus half of what sold since: without a history of the stock
 * movements it cannot be exact. A combination without a sale turns over zero times, unless it has no
 * stock either. Without a period, from the first order until today.
 */
class StockRotationExport extends AbstractStockReportExport
{
    public const USE_RANGE_DATE = true;

    public const FILE_NAME = 'stock_rotation';

    /** @var array<string, string> */
    protected array $orderAndAliases = [
        'reference' => 'Reference',
        'title' => 'Product',
        'quantity' => 'Quantity',
        'sold' => 'Quantity sold',
        'rotation' => 'Rotation',
    ];

    /**
     * @return list<array<string, string|int|float|null>>
     */
    protected function getData(): array|string|ModelCriteria
    {
        return $this->rowsOf(
            'SELECT pse.ref AS reference, pi.title AS title, pse.quantity AS quantity, COALESCE(s.sold, 0) AS sold,
                ROUND(COALESCE(s.sold, 0) / NULLIF(pse.quantity + COALESCE(s.sold, 0) / 2, 0), 2) AS rotation
            FROM product_sale_elements pse
            JOIN product p ON p.id = pse.product_id
            LEFT JOIN product_i18n pi ON pi.id = p.id AND pi.locale = :locale
            LEFT JOIN (
                SELECT op.product_sale_elements_ref AS ref, SUM(op.quantity) AS sold
                FROM order_product op '.self::salesJoin().'
                GROUP BY op.product_sale_elements_ref
            ) s ON s.ref = pse.ref
            WHERE p.virtual = 0 AND (s.sold IS NOT NULL OR pse.quantity > 0)
            ORDER BY rotation ASC, sold DESC, pse.ref',
            true,
        );
    }
}
