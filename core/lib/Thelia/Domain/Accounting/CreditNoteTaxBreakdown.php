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

use Thelia\Model\OrderQuery;

/**
 * What a credit note of the CreditNote module states: each of its lines, its totals, and the base and the
 * tax of each rate, the discount taken off. The amounts are those the sales journal books, in the currency
 * of the credit note, and add up from the lines to the total.
 */
final readonly class CreditNoteTaxBreakdown
{
    public function __construct(
        private CreditNoteReader $reader = new CreditNoteReader(),
        private CreditPieceBuilder $builder = new CreditPieceBuilder(),
        private InvoiceTaxBreakdown $invoiceBreakdown = new InvoiceTaxBreakdown(),
    ) {
    }

    /**
     * `gross` is the total without tax before the discount, `untaxed` the one after it; `fixed_taxes` is
     * what the bases hold of the taxes of a fixed amount, which `tax` counts as taxes. With
     * `rates_before_discount`, the amounts are those the credit note was issued with, see
     * {@see asIssued()}. Null when the credit note does not exist.
     *
     * @return array{lines: array<int, array{rate: float, untaxed: float, taxed: float}>, rates: list<array{rate: float, base: float, tax: float}>, rates_before_discount: bool, fixed_taxes: float, gross: float, untaxed_discount: float, untaxed: float, tax: float, taxed: float}|null
     */
    public function ofCreditNote(int $creditNoteId): ?array
    {
        $note = $this->reader->ofId($creditNoteId);

        if (null === $note) {
            return null;
        }

        $chart = $this->chartOf($note);
        $amounts = $this->builder->amountsByRate($note, $chart);

        if (null !== $note->totalWithoutTax && PieceAmounts::cents($note->totalWithoutTax) !== $amounts['untaxed']) {
            return $this->asIssued($note);
        }

        return [
            'lines' => array_map(
                static fn (array $line): array => ['rate' => $line['rate'], 'untaxed' => $line['untaxed'] / 100, 'taxed' => $line['taxed'] / 100],
                $this->builder->lines($note, $chart),
            ),
            'rates' => InvoiceTaxBreakdown::rows($amounts['products'], $amounts['shipping'], $amounts['taxes']),
            'rates_before_discount' => false,
            'fixed_taxes' => $amounts['fixedTaxes'] / 100,
            'gross' => ($amounts['untaxed'] + $amounts['untaxedDiscount']) / 100,
            'untaxed_discount' => $amounts['untaxedDiscount'] / 100,
            'untaxed' => $amounts['untaxed'] / 100,
            'tax' => ($amounts['total'] - $amounts['untaxed']) / 100,
            'taxed' => $amounts['total'] / 100,
        ];
    }

    /**
     * A document already handed to the customer does not change its tax when it is printed again. Before
     * its version 5.1.1, the module took the discount with its tax off the total without tax: the journal
     * untaxes that discount, the document keeps the totals the module wrote, and the rates of its lines
     * before the discount, a rate being the one of the order that gives the tax back or else the ratio of
     * the two prices.
     *
     * @return array{lines: array<int, array{rate: float, untaxed: float, taxed: float}>, rates: list<array{rate: float, base: float, tax: float}>, rates_before_discount: bool, fixed_taxes: float, gross: float, untaxed_discount: float, untaxed: float, tax: float, taxed: float}
     */
    private function asIssued(CreditNoteRecord $note): array
    {
        $order = null === $note->orderId ? null : OrderQuery::create()->findPk($note->orderId);
        $orderRates = null === $order ? [] : array_column($this->invoiceBreakdown->ofOrder($order), 'rate');
        $lines = [];
        $rates = [];

        foreach ($note->lines as $index => $line) {
            $rate = self::printedRate($line, $orderRates);
            $untaxed = $line->unitPrice * $line->quantity;
            $taxed = $line->unitPriceWithTax * $line->quantity;
            $lines[$line->id ?? $index] = ['rate' => $rate, 'untaxed' => $untaxed, 'taxed' => $taxed];
            $row = $rates[(string) $rate] ?? ['rate' => $rate, 'base' => 0.0, 'tax' => 0.0];
            $rates[(string) $rate] = ['rate' => $rate, 'base' => $row['base'] + $untaxed, 'tax' => $row['tax'] + $taxed - $untaxed];
        }

        usort($rates, static fn (array $left, array $right): int => $left['rate'] <=> $right['rate']);

        return [
            'lines' => $lines,
            'rates' => $rates,
            'rates_before_discount' => true,
            'fixed_taxes' => 0.0,
            'gross' => array_sum(array_column($lines, 'untaxed')),
            'untaxed_discount' => $note->discountWithoutTax ?? 0.0,
            'untaxed' => (float) $note->totalWithoutTax,
            'tax' => $note->totalWithTax - (float) $note->totalWithoutTax,
            'taxed' => $note->totalWithTax,
        ];
    }

    /**
     * @param list<float> $orderRates
     */
    private static function printedRate(CreditNoteLine $line, array $orderRates): float
    {
        if (0.0 === $line->unitPrice) {
            return 0.0;
        }

        $unitTax = $line->unitPriceWithTax - $line->unitPrice;
        $computed = round($unitTax / $line->unitPrice * 100, 2) + 0.0;
        $fitting = array_filter($orderRates, static fn (float $rate): bool => abs(round($line->unitPrice * $rate / 100, 2) - round($unitTax, 2)) < 0.005);
        usort($fitting, static fn (float $first, float $second): int => abs($first - $computed) <=> abs($second - $computed));

        return $fitting[0] ?? $computed;
    }

    /**
     * The rates of the order, those its invoice was split by.
     */
    private function chartOf(CreditNoteRecord $note): AccountingChart
    {
        $order = null === $note->orderId ? null : OrderQuery::create()->findPk($note->orderId);

        return InvoiceTaxBreakdown::chartOf(null === $order ? new FrozenOrderAmounts([], []) : FrozenOrderAmounts::ofOrders([(int) $order->getId()])[(int) $order->getId()]);
    }
}
