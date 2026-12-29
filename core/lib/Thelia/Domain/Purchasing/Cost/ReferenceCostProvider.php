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

namespace Thelia\Domain\Purchasing\Cost;

use Propel\Runtime\ActiveQuery\Criteria;
use Symfony\Contracts\Service\ResetInterface;
use Thelia\Domain\Order\Sql\OrderAmountSql;
use Thelia\Domain\Pricing\CurrencyConverter;
use Thelia\Model\Currency;
use Thelia\Model\Map\ProductSaleElementsTableMap;
use Thelia\Model\Map\SupplierTableMap;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Model\ProductSaleElementsSupplierQuery;

/**
 * The reference cost of a product sale element, excluding taxes, in the default
 * currency: the purchase price of the sale element when the shop records one, else the
 * price of its main supplier converted at the rates of the shop, else unknown (null).
 * An unknown cost is never zero: the readers leave the line out instead.
 *
 * Replenishment, overstock and margin read the cost here and nowhere else.
 *
 * Whether any main supplier price exists is read once and kept until the service is reset,
 * so a shop with no supplier price at all reads nothing on each order beyond that one test.
 */
final class ReferenceCostProvider implements ResetInterface
{
    private ?bool $mainSupplierPriceExists = null;

    public function __construct(
        private readonly CurrencyConverter $currencyConverter,
    ) {
    }

    public function reset(): void
    {
        $this->mainSupplierPriceExists = null;
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, string|null> by product sale element id, a decimal of scale 6 or null when unknown
     */
    public function forSaleElements(array $ids): array
    {
        $ids = array_values(array_unique(array_map(intval(...), $ids)));
        $costs = array_fill_keys($ids, null);

        if ([] === $ids) {
            return [];
        }

        foreach ($this->purchasePrices($ids) as $id => $purchasePrice) {
            $costs[$id] = $purchasePrice;
        }

        $withoutCost = array_keys(array_filter($costs, static fn (?string $cost): bool => null === $cost));

        if ([] !== $withoutCost && $this->hasMainSupplierPrice()) {
            foreach ($this->mainSupplierPrices($withoutCost) as $id => $price) {
                $costs[$id] = $price;
            }
        }

        return $costs;
    }

    /**
     * The same cost as an SQL expression, NULL when unknown, for a reader that sorts or sums it
     * over a whole table instead of reading it by id. The price of a main supplier in another
     * currency is converted at the rates of the shop, as forSaleElements() does.
     *
     * @param string $saleElementsAlias the alias of product_sale_elements in the query
     */
    public static function sqlExpression(string $saleElementsAlias): string
    {
        if (1 !== preg_match('/^[a-z_][a-z0-9_]*$/i', $saleElementsAlias)) {
            throw new \InvalidArgumentException(\sprintf('"%s" is not an SQL alias.', $saleElementsAlias));
        }

        $defaultCurrency = Currency::getDefaultCurrency();
        $defaultRate = (float) $defaultCurrency->getRate();
        $converted = $defaultRate > 0.0 ? 'pss.price * '.number_format($defaultRate, 12, '.', '').' / '.OrderAmountSql::exchangeRate('currency.rate') : 'NULL';

        return \sprintf(
            'COALESCE(%1$s.purchase_price, (SELECT CASE WHEN supplier.currency_id = %2$d THEN pss.price WHEN currency.rate > 0 THEN %3$s END
                FROM product_sale_elements_supplier pss
                JOIN supplier ON supplier.id = pss.supplier_id
                LEFT JOIN currency ON currency.id = supplier.currency_id
                WHERE pss.product_sale_elements_id = %1$s.id AND pss.is_main = 1 AND pss.price IS NOT NULL
                LIMIT 1))',
            $saleElementsAlias,
            (int) $defaultCurrency->getId(),
            $converted,
        );
    }

    public function forSaleElement(int $id): ?string
    {
        return $this->forSaleElements([$id])[$id] ?? null;
    }

    /**
     * The cost of a pack: the sum of the costs of its components, each times its quantity in
     * the pack. A single component without cost makes the cost of the pack unknown: a partial
     * sum would read as a cost, and the margin of the pack would be overstated.
     *
     * @param array<int, float> $quantitiesBySaleElementId the quantity of each component in the pack
     *
     * @return string|null a decimal of scale 6, null when unknown or when the pack has no component
     */
    public function forComposition(array $quantitiesBySaleElementId): ?string
    {
        if ([] === $quantitiesBySaleElementId) {
            return null;
        }

        return self::sumOf($quantitiesBySaleElementId, $this->forSaleElements(array_keys($quantitiesBySaleElementId)));
    }

    /**
     * The same sum, on costs already read: null as soon as one component has none.
     *
     * @param array<int, float>       $quantitiesBySaleElementId
     * @param array<int, string|null> $costs                     by sale element id
     */
    public static function sumOf(array $quantitiesBySaleElementId, array $costs): ?string
    {
        if ([] === $quantitiesBySaleElementId) {
            return null;
        }

        $total = 0;

        foreach ($quantitiesBySaleElementId as $saleElementsId => $quantity) {
            $cost = $costs[$saleElementsId] ?? null;

            if (null === $cost) {
                return null;
            }

            // Whole millionths times a quantity of at most three decimals: exact well past any price.
            $total += (int) round(self::micro($cost) * $quantity);
        }

        return self::fromMicro($total);
    }

    private static function micro(string $decimal): int
    {
        [$whole, $fraction] = array_pad(explode('.', $decimal, 2), 2, '');

        return (int) $whole * 1_000_000 + (int) str_pad(substr($fraction, 0, 6), 6, '0');
    }

    private static function fromMicro(int $micro): string
    {
        return intdiv($micro, 1_000_000).'.'.str_pad((string) ($micro % 1_000_000), 6, '0', \STR_PAD_LEFT);
    }

    /**
     * Whether the shop stores a purchase price on its combinations: always, since the column
     * ships with the core. Kept for the themes and modules that ask before offering it.
     */
    public function hasPurchasePriceColumn(): bool
    {
        return true;
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, string> the sale elements that have a purchase price
     */
    private function purchasePrices(array $ids): array
    {
        /** @var array<int|string, float|string> $stored */
        $stored = ProductSaleElementsQuery::create()
            ->filterById($ids, Criteria::IN)
            ->filterByPurchasePrice(null, Criteria::ISNOTNULL)
            ->select([ProductSaleElementsTableMap::COL_ID, ProductSaleElementsTableMap::COL_PURCHASE_PRICE])
            ->find()
            ->toKeyValue(ProductSaleElementsTableMap::COL_ID, ProductSaleElementsTableMap::COL_PURCHASE_PRICE);

        $prices = [];

        foreach ($stored as $id => $purchasePrice) {
            // A DECIMAL(16,6) comes back as its exact string; a float would round it.
            $prices[(int) $id] = \is_string($purchasePrice) ? $purchasePrice : self::decimal($purchasePrice);
        }

        return $prices;
    }

    private function hasMainSupplierPrice(): bool
    {
        return $this->mainSupplierPriceExists ??= ProductSaleElementsSupplierQuery::create()
            ->filterByIsMain(1)
            ->filterByPrice(null, Criteria::ISNOTNULL)
            ->exists();
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, string> the sale elements whose main supplier has a convertible price
     */
    private function mainSupplierPrices(array $ids): array
    {
        $links = ProductSaleElementsSupplierQuery::create()
            ->filterByProductSaleElementsId($ids, Criteria::IN)
            ->filterByIsMain(1)
            ->filterByPrice(null, Criteria::ISNOTNULL)
            ->joinWith(SupplierTableMap::getTableMap()->getPhpName())
            // The currency of each supplier read with it: one query whatever the number of links.
            ->joinWith(SupplierTableMap::getTableMap()->getPhpName().'.Currency')
            ->find();

        $defaultCurrency = Currency::getDefaultCurrency();
        $prices = [];

        foreach ($links as $link) {
            $supplier = $link->getSupplier();
            $currency = $supplier?->getCurrency();

            if (null === $currency) {
                continue;
            }

            if ($currency->getId() === $defaultCurrency->getId()) {
                $prices[$link->getProductSaleElementsId()] = self::decimal((float) $link->getPrice());

                continue;
            }

            $converted = $this->currencyConverter->toDefaultCurrency((float) $link->getPrice(), $currency);

            if (null !== $converted) {
                $prices[$link->getProductSaleElementsId()] = self::decimal($converted);
            }
        }

        return $prices;
    }

    private static function decimal(float $amount): string
    {
        return number_format($amount, 6, '.', '');
    }
}
