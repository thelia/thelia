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

namespace Thelia\Domain\Pricing\PriceVisibility;

use Thelia\Domain\Catalog\Product\ProductTaxedPriceResolver;
use Thelia\Domain\Pricing\CustomerPrice\CustomerPriceContextInterface;
use Thelia\Domain\Pricing\CustomerPrice\ResolvedPrice;
use Thelia\Domain\Pricing\PriceList\PriceListResolverInterface;
use Thelia\Domain\Pricing\PriceList\PriceListTierPolicy;
use Thelia\Model\Currency;
use Thelia\Model\Customer;

/**
 * The tiers of the price list that prices a sale element for a customer, in the shape the front
 * publishes them (`price`, `promoPrice` untaxed, `taxedPrice`, `taxedPromoPrice` with the taxes):
 * the readers other than the API resource, such as the data access of a product page, ask it
 * and compute nothing of their own.
 *
 * A tier publishes what the customer pays at its minimum quantity, as the cart will charge it under the
 * shop policy ({@see PriceListTierPolicy}): the promotional price is the price. Under the policies that
 * weigh the tier against the promotions and the discounts, a tier is published when it changes what the
 * one before it charges, a rise included; the one before the first tier is one unit, so a first tier that
 * charges what one unit charges is not published: whatever the quantity, the price of the greatest tier
 * published at or under it, or the price of one unit when there is none, is what the cart charges. A tier
 * from one unit is the price of one unit and is published. Under the tier policy every tier of the list is
 * published, as the tier is the price.
 */
final readonly class PriceTierPublisher
{
    public function __construct(
        private PriceListResolverInterface $priceListResolver,
        private CustomerPriceContextInterface $customerPriceContext,
        private ProductTaxedPriceResolver $productTaxedPriceResolver,
    ) {
    }

    /**
     * @param list<int> $productSaleElementsIds the sale elements of one product; with no product id the taxed prices are null
     *
     * @return array<int, list<array{minQuantity: int, price: float, promoPrice: float, taxedPrice: float|null, taxedPromoPrice: float|null}>> indexed by sale element id; absent means no tier
     */
    public function forProduct(?int $productId, array $productSaleElementsIds, Currency $currency, ?Customer $customer): array
    {
        if ([] === $productSaleElementsIds) {
            return [];
        }

        $tiersBySaleElement = $this->priceListResolver->tiersFor($productSaleElementsIds, $currency, $customer);
        $weighing = PriceListTierPolicy::Tier !== PriceListTierPolicy::fromShopConfiguration();
        $effectivePrices = $weighing ? $this->effectivePricesOf($tiersBySaleElement, $currency, $customer) : [];
        $oneUnitPrices = $weighing ? $this->oneUnitPricesOf($tiersBySaleElement, $currency, $customer) : [];
        $published = [];

        foreach ($tiersBySaleElement as $productSaleElementsId => $tiers) {
            $previousPrice = $oneUnitPrices[$productSaleElementsId] ?? null;

            foreach ($tiers as $position => $tier) {
                $effectivePrice = $effectivePrices[$productSaleElementsId][$position] ?? null;
                $price = null === $effectivePrice ? (float) $tier['untaxedPrice'] : $effectivePrice->chargedPrice();

                if ($weighing) {
                    if (null !== $previousPrice && round($price, 6) === round($previousPrice, 6)) {
                        continue;
                    }

                    $previousPrice = $price;
                }

                $taxedPrice = null === $productId ? null : $this->productTaxedPriceResolver->taxedPrice($productId, $price);

                $published[$productSaleElementsId][] = [
                    'minQuantity' => $tier['minQuantity'],
                    'price' => $price,
                    'promoPrice' => $price,
                    'taxedPrice' => $taxedPrice,
                    'taxedPromoPrice' => $taxedPrice,
                ];
            }
        }

        return $published;
    }

    /**
     * What one unit is charged, for the sale elements whose first tier starts above one unit.
     *
     * @param array<int, list<array{minQuantity: int, untaxedPrice: string}>> $tiersBySaleElement
     *
     * @return array<int, float> by sale element
     */
    private function oneUnitPricesOf(array $tiersBySaleElement, Currency $currency, ?Customer $customer): array
    {
        $quantities = [];

        foreach ($tiersBySaleElement as $productSaleElementsId => $tiers) {
            if ([] !== $tiers && $tiers[0]['minQuantity'] > 1) {
                $quantities[$productSaleElementsId] = 1;
            }
        }

        if ([] === $quantities) {
            return [];
        }

        $oneUnitPrices = [];

        foreach ($this->customerPriceContext->resolve(array_keys($quantities), $currency, $customer, $quantities) as $productSaleElementsId => $resolvedPrice) {
            $oneUnitPrices[$productSaleElementsId] = $resolvedPrice->chargedPrice();
        }

        return $oneUnitPrices;
    }

    /**
     * What each tier is charged at its minimum quantity, one batch per position in the tiers.
     *
     * @param array<int, list<array{minQuantity: int, untaxedPrice: string}>> $tiersBySaleElement
     *
     * @return array<int, array<int, ResolvedPrice>> by sale element, then position in its tiers
     */
    private function effectivePricesOf(array $tiersBySaleElement, Currency $currency, ?Customer $customer): array
    {
        $effectivePrices = [];

        for ($position = 0;; ++$position) {
            $quantities = [];

            foreach ($tiersBySaleElement as $productSaleElementsId => $tiers) {
                if (isset($tiers[$position])) {
                    $quantities[$productSaleElementsId] = $tiers[$position]['minQuantity'];
                }
            }

            if ([] === $quantities) {
                return $effectivePrices;
            }

            foreach ($this->customerPriceContext->resolve(array_keys($quantities), $currency, $customer, $quantities) as $productSaleElementsId => $resolvedPrice) {
                $effectivePrices[$productSaleElementsId][$position] = $resolvedPrice;
            }
        }
    }
}
