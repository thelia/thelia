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
 * The stock in hand, a combination per row, biggest value first: the quantity, the cost (empty when
 * unknown), the selling price excl. tax, the value of the stock at the cost when it is known and at
 * the selling price otherwise (the figure of the screen), and the value at the selling price. A
 * combination with no stock is not listed. Not a period report.
 */
class StockValuationExport extends AbstractStockReportExport
{
    public const FILE_NAME = 'stock_valuation';

    /** @var array<string, string> */
    protected array $orderAndAliases = [
        'reference' => 'Reference',
        'title' => 'Product',
        'quantity' => 'Quantity',
        'cost' => 'Cost',
        'selling_price' => 'Selling price excl. tax',
        'value' => 'Value, cost else selling price',
        'selling_value' => 'Value at the selling price excl. tax',
    ];

    /**
     * @return list<array<string, string|int|float|null>>
     */
    protected function getData(): array|string|ModelCriteria
    {
        return $this->rowsOf($this->sql(), false);
    }

    private function sql(): string
    {
        // Sorted by the value at cost, the order alone would tell the costs: without the right, by the value at the selling price.
        return self::valuedCombinationsSql('p.virtual = 0 AND p.is_bundle = 0 AND pse.quantity > 0').' ORDER BY '.($this->purchasePrices ? 'value' : 'selling_value').' DESC, t.reference';
    }
}
