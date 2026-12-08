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

use Propel\Runtime\Propel;
use Thelia\Core\Translation\Translator;
use Thelia\Domain\DataTransfer\Exception\DataTransferNoDataFoundException;
use Thelia\Domain\DataTransfer\Export\ArrayAbstractExport;
use Thelia\Domain\DataTransfer\Export\SpreadsheetFormulaGuard;
use Thelia\Model\Currency;
use Thelia\Model\OrderStatus;

/**
 * What the stock exports share: the rows of the "Reports > Stock" screen of the back office, put end
 * to end. A combination is a row, a virtual product has no stock and is left out. The sales are the
 * orders the shop has been paid for (paid, processing, sent), by the reference their lines kept.
 *
 * The purchase price is the cost of a unit; it stays empty when it is not entered, which is not a
 * cost of zero. The files are for an administrator allowed to export: nothing here reaches the front.
 */
abstract class AbstractStockReportExport extends ArrayAbstractExport
{
    private const SALE_STATUS_CODES = [OrderStatus::CODE_PAID, OrderStatus::CODE_PROCESSING, OrderStatus::CODE_SENT];

    public function beforeSerialize(array $data): array
    {
        return SpreadsheetFormulaGuard::neutralizeColumns(parent::beforeSerialize($data), ['reference', 'title']);
    }

    /**
     * @return list<array<string, string|int|float|null>>
     */
    protected function rowsOf(string $sql, bool $withPeriod): array
    {
        $statement = Propel::getConnection()->prepare($sql);
        $statement->bindValue(':locale', $this->language->getLocale());

        if ($withPeriod) {
            $statement->bindValue(':from', $this->bound('start', $this->defaultStart()));
            $statement->bindValue(':to', $this->bound('end', date('Y-m-d').' 23:59:59'));

            foreach (array_values(self::SALE_STATUS_CODES) as $index => $code) {
                $statement->bindValue(':status'.$index, $code);
            }
        }

        $statement->execute();
        $rows = $statement->fetchAll(\PDO::FETCH_ASSOC);

        if ([] === $rows) {
            throw new DataTransferNoDataFoundException(Translator::getInstance()->trans('No data found for your export.'));
        }

        // An amount is written as a number, two decimals at most, and an empty one stays empty.
        return array_map(static function (array $row): array {
            foreach (['purchase_price', 'selling_price', 'value', 'selling_value', 'rotation'] as $column) {
                if (isset($row[$column])) {
                    $row[$column] = round((float) $row[$column], 2) + 0.0;
                }
            }

            return $row;
        }, $rows);
    }

    /**
     * The selling price excl. tax of a unit, the promotion when it is on, in the currency of the shop.
     */
    protected static function sellingPriceSql(): string
    {
        return 'IF(pse.promo = 1 AND pp.promo_price IS NOT NULL, pp.promo_price, pp.price)';
    }

    protected static function currencyId(): int
    {
        return (int) Currency::getDefaultCurrency()->getId();
    }

    protected static function salesJoin(): string
    {
        $placeholders = implode(', ', array_map(static fn (int $index): string => ':status'.$index, array_keys(self::SALE_STATUS_CODES)));

        return 'JOIN `order` o ON o.id = op.order_id AND o.created_at BETWEEN :from AND :to
            JOIN order_status os ON os.id = o.status_id AND os.code IN ('.$placeholders.')';
    }

    /**
     * The start of the period of a job that has none.
     */
    protected function defaultStart(): string
    {
        return '1970-01-01 00:00:00';
    }

    private function bound(string $bound, string $default): string
    {
        $date = $this->rangeDate[$bound] ?? null;

        return $date instanceof \DateTimeInterface ? $date->format('Y-m-d H:i:s') : $default;
    }
}
