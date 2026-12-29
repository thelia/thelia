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

namespace Thelia\Domain\Accounting;

use Thelia\Model\Order;
use Thelia\Model\OrderProductQuery;
use Thelia\Model\TaxQuery;

/**
 * What an invoice states rate by rate: the base without tax and the tax of each rate, the postage and
 * the discount included, and the postage split over several rates share by share. The amounts are those
 * the sales journal books, in the currency of the order.
 */
final readonly class InvoiceTaxBreakdown
{
    public function __construct(
        private SalesPieceBuilder $salesPieceBuilder = new SalesPieceBuilder(),
    ) {
    }

    /**
     * Highest rate first. Empty for an order that has no invoice to split: one that amounts to nothing,
     * or whose discount is larger than its products.
     *
     * @return list<array{rate: float, base: float, tax: float}>
     */
    public function ofOrder(Order $order): array
    {
        $frozen = $this->frozenAmountsOf($order);

        try {
            ['products' => $products, 'shipping' => $shipping, 'taxes' => $taxes] = $this->salesPieceBuilder->amountsByRate($order, $this->chartOf($frozen), $frozen);
        } catch (OrderNotExportableException) {
            return [];
        }

        $rows = [];

        foreach (PieceAmounts::byRate($taxes + array_fill_keys(array_keys($products + $shipping), 0)) as $rate => $taxCents) {
            $baseCents = ($products[$rate] ?? 0) + ($shipping[$rate] ?? 0);

            if (0 !== $baseCents || 0 !== $taxCents) {
                $rows[] = ['rate' => (float) $rate, 'base' => $baseCents / 100, 'tax' => $taxCents / 100];
            }
        }

        return $rows;
    }

    /**
     * What the bases of {@see ofOrder()} hold of the taxes of a fixed amount (an eco-contribution):
     * the totals of the invoice count them as taxes, so they say what a base adds to them.
     */
    public function fixedTaxesInBaseOfOrder(Order $order): float
    {
        $frozen = $this->frozenAmountsOf($order);

        try {
            return $this->salesPieceBuilder->amountsByRate($order, $this->chartOf($frozen), $frozen)['fixedTaxes'] / 100;
        } catch (OrderNotExportableException) {
            return 0.0;
        }
    }

    /**
     * The rate each line of the order was taxed at, by order line id; a line without price nor tax,
     * as a component of a bundle, has none.
     *
     * @return array<int, float>
     */
    public function lineRatesOfOrder(Order $order): array
    {
        $frozen = $this->frozenAmountsOf($order);
        $chart = $this->chartOf($frozen);
        $rates = [];

        $lineIds = OrderProductQuery::create()->filterByOrderId($order->getId())->select(['Id'])->find()->getData();

        foreach (FrozenOrderAmounts::ofLines(array_map('intval', $lineIds)) as $lineId => ['unitPrice' => $unitPrice, 'unitTaxes' => $unitTaxes, 'unitTaxRates' => $unitTaxRates]) {
            if ($unitPrice > 0.0 || array_sum($unitTaxes) > 0.0) {
                $rates[$lineId] = (float) PieceAmounts::lineFiling($chart, $unitPrice, $unitTaxes, $unitTaxRates)['rate'];
            }
        }

        return $rates;
    }

    /**
     * The postage of an order taxed at more than one rate, share by share; empty for a postage that has
     * one rate, which the order states itself.
     *
     * @return list<array{rate: float, base: float, tax: float}>
     */
    public function splitPostageOfOrder(Order $order): array
    {
        $frozen = $this->frozenAmountsOf($order);

        if (\count($frozen->postageShares) < 2) {
            return [];
        }

        $chart = $this->chartOf($frozen);

        return array_map(
            static fn (array $share): array => [
                'rate' => $share['rate'] ?? (float) PieceAmounts::postageRateOf($chart, $share['untaxed'], $share['tax'], []),
                'base' => $share['untaxed'],
                'tax' => $share['tax'],
            ],
            $frozen->postageShares,
        );
    }

    private function frozenAmountsOf(Order $order): FrozenOrderAmounts
    {
        return FrozenOrderAmounts::ofOrders([(int) $order->getId()])[(int) $order->getId()];
    }

    /**
     * The rates an amount may be filed under: those the order kept, and the percentages of the taxes of
     * the shop for an order placed before its rates were kept.
     */
    private function chartOf(FrozenOrderAmounts $frozen): AccountingChart
    {
        $rates = [...array_merge(...array_column($frozen->lines, 'unitTaxRates')), ...array_column($frozen->postageShares, 'rate')];

        foreach (TaxQuery::create()->find() as $tax) {
            try {
                $rates[] = $tax->getRequirements()['percent'] ?? null;
            } catch (\Throwable) {
                continue;
            }
        }

        return AccountingChart::forTaxReturn(array_values(array_filter($rates, is_numeric(...))));
    }
}
