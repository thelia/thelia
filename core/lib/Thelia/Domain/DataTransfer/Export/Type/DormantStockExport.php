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
use Thelia\Domain\DataTransfer\Export\FilterableExportInterface;

/**
 * The combinations without a sale in the last N days, the biggest stock first: the quantity, the
 * cost (empty when unknown), the selling price excl. tax, the value at the cost when it is known and
 * at the selling price otherwise (the figure of the screen), and the value at the selling price. A
 * combination with no stock is listed too. N is the "days" filter of the screen, 180 when there is
 * none or when it is not a whole number from 1 to 3650: a job, the console or a scheduled report
 * without it get the last 180 days, whatever period they carry. It is not a period report.
 */
class DormantStockExport extends AbstractStockReportExport implements FilterableExportInterface
{
    public const FILTER_DAYS = 'days';

    public const DAYS_DEFAULT = 180;

    public const DAYS_MAX = 3650;

    public const USE_RANGE_DATE = false;

    public const FILE_NAME = 'dormant_stock';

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

    private int $days = self::DAYS_DEFAULT;

    /**
     * N as the screen and the export read it: a whole number from 1 to 3650, null otherwise.
     */
    public static function validDays(mixed $value): ?int
    {
        $days = filter_var($value, \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => self::DAYS_MAX]]);

        return false === $days ? null : $days;
    }

    /**
     * N days without a sale; a value that is not valid leaves the default 180.
     */
    public function filterWith(array $filters): void
    {
        $this->days = self::validDays($filters[self::FILTER_DAYS] ?? null) ?? self::DAYS_DEFAULT;
    }

    public function days(): int
    {
        return $this->days;
    }

    /**
     * @return list<array<string, string|int|float|null>>
     */
    protected function getData(): array|string|ModelCriteria
    {
        $now = new \DateTimeImmutable();
        $this->rangeDate = ['start' => $now->modify('-'.$this->days.' days'), 'end' => $now];

        return $this->rowsOf(
            self::valuedCombinationsSql('p.virtual = 0 AND NOT EXISTS (
                SELECT 1 FROM order_product op '.self::salesJoin().'
                WHERE op.product_sale_elements_ref = pse.ref
            )').' ORDER BY t.quantity DESC, t.reference',
            true,
        );
    }
}
