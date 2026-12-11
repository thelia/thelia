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
use Propel\Runtime\Propel;
use Symfony\Contracts\Service\ResetInterface;
use Thelia\Domain\Pricing\CurrencyConverter;
use Thelia\Model\Currency;
use Thelia\Model\Map\ProductSaleElementsTableMap;
use Thelia\Model\Map\SupplierTableMap;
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
    private const string PURCHASE_PRICE_COLUMN = 'purchase_price';

    /**
     * @param bool|null $purchasePriceColumn whether product_sale_elements has a purchase price;
     *                                       null reads it from the Propel table map
     */
    private ?bool $mainSupplierPriceExists = null;

    public function __construct(
        private readonly CurrencyConverter $currencyConverter,
        private readonly ?bool $purchasePriceColumn = null,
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

        if ($this->hasPurchasePriceColumn()) {
            foreach ($this->purchasePrices($ids) as $id => $purchasePrice) {
                $costs[$id] = $purchasePrice;
            }
        }

        $withoutCost = array_keys(array_filter($costs, static fn (?string $cost): bool => null === $cost));

        if ([] !== $withoutCost && $this->hasMainSupplierPrice()) {
            foreach ($this->mainSupplierPrices($withoutCost) as $id => $price) {
                $costs[$id] = $price;
            }
        }

        return $costs;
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
     * Whether the shop stores a purchase price on its combinations (the column ships apart from the suppliers).
     */
    public function hasPurchasePriceColumn(): bool
    {
        return $this->purchasePriceColumn
            ?? ProductSaleElementsTableMap::getTableMap()->hasColumn(self::PURCHASE_PRICE_COLUMN);
    }

    /**
     * Read in SQL: the generated model has no getter for a column it may not know.
     *
     * @param list<int> $ids
     *
     * @return array<int, string> the sale elements that have a purchase price
     */
    private function purchasePrices(array $ids): array
    {
        $connection = Propel::getServiceContainer()->getReadConnection(ProductSaleElementsTableMap::DATABASE_NAME);
        $statement = $connection->prepare(\sprintf(
            'SELECT `id`, `%s` FROM `%s` WHERE `id` IN (%s) AND `%1$s` IS NOT NULL',
            self::PURCHASE_PRICE_COLUMN,
            ProductSaleElementsTableMap::TABLE_NAME,
            implode(', ', $ids),
        ));
        $statement->execute();

        $prices = [];

        /** @var array{0: int|string, 1: int|float|string} $row */
        foreach ($statement->fetchAll(\PDO::FETCH_NUM) as $row) {
            // A DECIMAL(16,6) comes back as its exact string; a float would round it.
            $prices[(int) $row[0]] = \is_string($row[1]) ? $row[1] : self::decimal((float) $row[1]);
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
