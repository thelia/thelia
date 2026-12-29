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
use Thelia\Domain\DataTransfer\Export\PurchasePriceScopedExportInterface;
use Thelia\Domain\DataTransfer\Export\SpreadsheetFormulaGuard;
use Thelia\Domain\Purchasing\Cost\ReferenceCostProvider;
use Thelia\Model\Currency;
use Thelia\Model\OrderStatus;

/**
 * What the stock exports share: the rows of the "Reports > Stock" screen of the back office, put end
 * to end. A combination is a row, a virtual product has no stock and is left out, and so is a bundle,
 * whose stock is the one of its components. The sales are the orders the shop has been paid for, a status equivalent to paid counting as paid, as in the margins
 * and the forecast; a line is the sale of the combination it kept the id of, and of the one holding its
 * reference when it kept no id (a wrapping, an order of the oldest versions) or the id of a combination
 * that is gone.
 *
 * The cost of a unit is its reference cost, the one of the margins: the purchase price of the
 * combination, else the price of its main supplier. It stays empty when unknown, which is not a cost
 * of zero. A value is the quantity times the cost, or times the selling price where the export falls
 * back on it for want of a cost; it stays empty when the amounts it may use are unknown. The files are
 * for an administrator allowed to export: nothing here reaches the front, and the cost and the value at
 * cost are left out for whoever may not see the purchase prices.
 */
abstract class AbstractStockReportExport extends ArrayAbstractExport implements PurchasePriceScopedExportInterface
{
    private const array PURCHASE_PRICE_COLUMNS = ['cost', 'value'];

    private const array SALE_STATUS_CODES = [OrderStatus::CODE_PAID, OrderStatus::CODE_PROCESSING, OrderStatus::CODE_SENT];

    protected bool $purchasePrices = false;

    public function allowPurchasePrices(bool $allowed): void
    {
        $this->purchasePrices = $allowed;
    }

    /**
     * The cost and the value at cost are not in the file of an administrator without the right on the purchase prices.
     */
    public function applyOrderAndAliases(array $data): array
    {
        $line = parent::applyOrderAndAliases($data);

        if (!$this->purchasePrices) {
            foreach (self::PURCHASE_PRICE_COLUMNS as $column) {
                if (isset($this->orderAndAliases[$column])) {
                    unset($line[$this->orderAndAliases[$column]]);
                }
            }
        }

        return $line;
    }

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

        // An amount is written as a number, two decimals at most, and an empty one stays empty. The cost of
        // a unit keeps four, as in the overstock: a cost of 0.0042 is not a cost of zero, and the cost times the
        // quantity gives the value of the same file.
        return array_map(static function (array $row): array {
            foreach (['cost' => 4, 'selling_price' => 2, 'value' => 2, 'selling_value' => 2, 'rotation' => 2] as $column => $decimals) {
                if (isset($row[$column])) {
                    $row[$column] = round((float) $row[$column], $decimals) + 0.0;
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

    /**
     * The combinations of the WHERE given, each with its stock, its cost, its selling price and
     * the two values; the alias of product_sale_elements is pse, of the product p. Without the selling
     * price fallback, the value of a unit of unknown cost is unknown.
     */
    protected static function valuedCombinationsSql(string $where, bool $sellingPriceFallback = true): string
    {
        $unitValue = $sellingPriceFallback ? 'COALESCE(t.cost, t.selling_price)' : 't.cost';

        return 'SELECT t.reference, t.title, t.quantity, t.cost, ROUND(t.selling_price, 2) AS selling_price,
                ROUND(t.quantity * '.$unitValue.', 2) AS value,
                ROUND(t.quantity * t.selling_price, 2) AS selling_value
            FROM (
                SELECT pse.ref AS reference, pi.title AS title, pse.quantity AS quantity,
                    '.ReferenceCostProvider::sqlExpression('pse').' AS cost,
                    '.self::sellingPriceSql().' AS selling_price
                FROM product_sale_elements pse
                JOIN product p ON p.id = pse.product_id
                LEFT JOIN product_i18n pi ON pi.id = p.id AND pi.locale = :locale
                LEFT JOIN product_price pp ON pp.product_sale_elements_id = pse.id AND pp.currency_id = '.self::currencyId().'
                WHERE '.$where.'
            ) t';
    }

    protected static function currencyId(): int
    {
        return (int) Currency::getDefaultCurrency()->getId();
    }

    /**
     * The orders of the period whose status stands for paid, processing or sent, for an order line named op.
     * A custom status stands for the code it declares as its equivalent (a native one for its own), as
     * OrderStatus::getEffectiveCode() reads it: so the sales are those of the margins and of the forecast.
     */
    protected static function salesJoin(): string
    {
        $placeholders = implode(', ', array_map(static fn (int $index): string => ':status'.$index, array_keys(self::SALE_STATUS_CODES)));

        return 'JOIN `order` o ON o.id = op.order_id AND o.created_at BETWEEN :from AND :to
            JOIN order_status os ON os.id = o.status_id
                AND IF(os.protected_status = 1, os.code, COALESCE(NULLIF(os.equivalent_code, \'\'), os.code)) IN ('.$placeholders.')';
    }

    /**
     * The quantity sold in the period by the combination named $combination, zero when it sold nothing.
     * A line is the sale of the combination whose id it kept; the lines that name none (the wrappings,
     * the orders of the oldest versions) or one that is gone (the combinations generated again) are matched
     * by reference, so that two combinations sharing a reference do not share the sales of the lines that do
     * name them.
     */
    protected static function soldSql(string $combination): string
    {
        return 'COALESCE((SELECT SUM(op.quantity) FROM order_product op '.self::salesJoin().' WHERE op.product_sale_elements_id = '.$combination.'.id), 0)
            + COALESCE((SELECT SUM(op.quantity) FROM order_product op '.self::salesJoin().' WHERE op.product_sale_elements_ref = '.$combination.'.ref AND NOT EXISTS (SELECT 1 FROM product_sale_elements named WHERE named.id = op.product_sale_elements_id)), 0)';
    }

    /**
     * The condition that the combination named $combination has no sale in the period.
     */
    protected static function withoutSaleSql(string $combination): string
    {
        return 'NOT EXISTS (SELECT 1 FROM order_product op '.self::salesJoin().' WHERE op.product_sale_elements_id = '.$combination.'.id)
            AND NOT EXISTS (SELECT 1 FROM order_product op '.self::salesJoin().' WHERE op.product_sale_elements_ref = '.$combination.'.ref AND NOT EXISTS (SELECT 1 FROM product_sale_elements named WHERE named.id = op.product_sale_elements_id))';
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
