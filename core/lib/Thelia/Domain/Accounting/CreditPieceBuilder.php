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

use Thelia\Domain\Pricing\OrderLineRounding;
use Thelia\Model\Currency;
use Thelia\Model\OrderQuery;

/**
 * The entries of a credit note, balanced to the cent: the reverse of an invoice. The customer
 * is credited of the total of the credit note, the sales, the shipping and the tax it gives
 * back are debited by rate.
 *
 * - A line of the order is filed as its invoice filed it, at the amounts frozen on the order and
 *   under its rounding rule; any other under the rate its unit amounts make, read from the chart.
 * - The discount is spread over the lines of the order as the invoice spread it, and brought to the
 *   total without tax the module wrote. Before its version 5.1.1, the module copied the discount of
 *   an order to both of its fields: the discount is then untaxed at the rate of each line.
 * - A commercial credit note (rebate, discount, refund of a difference) is debited to the
 *   account of commercial credit notes when the chart has one.
 * - The total of the credit note is the anchor: a cent of rounding goes to the largest rate.
 */
final class CreditPieceBuilder extends AbstractPieceBuilder
{
    /**
     * @throws OrderNotExportableException
     */
    public function build(CreditNoteRecord $note, AccountingChart $chart, Currency $shopCurrency, ?string $locale = null): AccountingPiece
    {
        $this->locale = $locale;
        $ref = $note->invoiceRef;
        $totalCents = PieceAmounts::cents($note->totalWithTax);

        if ($totalCents <= 0) {
            throw new OrderNotExportableException($this->trans('Credit note %ref: it amounts to nothing.', ['%ref' => $ref]));
        }

        ['products' => $products, 'shipping' => $shipping, 'taxes' => $taxes, 'difference' => $difference] = $this->amountsByRate($note, $chart);

        if ([] === $products && [] === $shipping) {
            throw new OrderNotExportableException($this->trans('Credit note %ref: none of its lines has an amount.', ['%ref' => $ref]));
        }

        $notes = [];

        if (0 !== $difference) {
            $notes[] = $this->trans('Credit note %ref: its total is %difference away from its lines; the difference is booked on its largest line.', ['%ref' => $ref, '%difference' => SalesJournal::amount($difference)]);
        }

        $entries = $this->invoiceEntries($chart, $ref, $totalCents, $products, $shipping, $taxes, $note->isCommercial() ? $chart->commercialCreditAccount : null);

        $foreignCurrencyCode = null;

        if ($note->currencyId !== (int) $shopCurrency->getId()) {
            if ($note->currencyRate <= 0) {
                throw new OrderNotExportableException($this->trans('Credit note %ref: it was issued in another currency without exchange rate, it cannot be booked in the shop currency.', ['%ref' => $ref]));
            }

            $foreignCurrencyCode = $note->currencyCode;
            $entries = PieceAmounts::inShopCurrency($entries, $note->currencyRate);
        }

        return new AccountingPiece(
            AccountingPiece::CREDIT_NOTE,
            $note->id,
            $ref,
            $note->invoiceDate,
            $note->customerRef,
            $note->customerName,
            $foreignCurrencyCode,
            array_map(static fn (AccountingEntry $entry): AccountingEntry => new AccountingEntry($entry->role, $entry->account, $entry->rateKey, $entry->creditCents, $entry->debitCents, $entry->foreignCents), $entries),
            $notes,
        );
    }

    /**
     * A credit note split by tax rate, in whole cents of its own currency: what is booked for it, and what
     * the document printed for it states rate by rate.
     *
     * `products` and `shipping` are the bases, the discount taken off, and `fixedTaxes` what they hold of the
     * taxes of a fixed amount. `untaxed` is the total without tax, `untaxedDiscount` what the discount took off
     * it. `difference` is what the total is away from the lines, when it is more than their rounding.
     *
     * @return array{total: int, untaxed: int, untaxedDiscount: int, products: array<string, int>, shipping: array<string, int>, taxes: array<string, int>, fixedTaxes: int, difference: int}
     */
    public function amountsByRate(CreditNoteRecord $note, AccountingChart $chart): array
    {
        ['goods' => $goods, 'goodsTaxes' => $goodsTaxes, 'goodsUntaxed' => $goodsUntaxed, 'fixedTaxes' => $fixedTaxes, 'others' => $others, 'othersTaxes' => $othersTaxes, 'shipping' => $shipping, 'shippingTaxes' => $shippingTaxes]
            = $this->linesByRate($note, $chart);

        $totalCents = PieceAmounts::cents($note->totalWithTax);
        $discountCents = PieceAmounts::cents($note->discountWithTax);
        $goodsCents = PieceAmounts::cents($goodsUntaxed);
        $goodsWithTaxCents = PieceAmounts::cents(array_sum($goods) + array_sum($goodsTaxes));
        $othersCents = array_sum($others) + array_sum($shipping);
        $othersTaxCents = array_sum($othersTaxes) + array_sum($shippingTaxes);
        $difference = $totalCents - ($goodsWithTaxCents + $othersCents + $othersTaxCents - $discountCents);
        $roundings = \count($note->lines);

        if (abs($difference) <= $roundings) {
            $difference = 0;
        }

        $untaxedDiscountCents = $discountCents - self::taxOfTheDiscount($note->discountWithTax, $goods, $goodsTaxes, $goodsUntaxed);
        $untaxedCents = $goodsCents + $othersCents - $untaxedDiscountCents + $difference;

        // The total without tax the module wrote is the one to state, unless its discount was not untaxed.
        if (0 === $difference && null !== $note->totalWithoutTax) {
            $statedCents = PieceAmounts::cents($note->totalWithoutTax);
            $statedDiscountCents = PieceAmounts::cents($note->discountWithoutTax ?? 0.0);

            if (abs($statedCents - ($goodsCents + $othersCents - $statedDiscountCents)) <= $roundings
                && (abs($statedDiscountCents - $untaxedDiscountCents) <= $roundings || $this->isUntaxedAsOnTheOrder($note, $statedDiscountCents))) {
                $untaxedCents = $statedCents;
                $untaxedDiscountCents = $statedDiscountCents;
            }
        }

        $taxCents = $totalCents - $untaxedCents;
        $fixedTaxCents = 0;

        if ([] === $goods) {
            $shipping = self::fromFrozen($untaxedCents - array_sum($others), self::inUnits($shipping), false, self::inUnits($shipping));
            $taxes = self::fromFrozen($taxCents - array_sum($othersTaxes), self::inUnits($shippingTaxes), false, self::inUnits($shippingTaxes));
            $products = [];
        } else {
            $productCents = $untaxedCents - $othersCents;
            $productTaxCents = $taxCents - $othersTaxCents;

            if (0.0 !== $fixedTaxes) {
                $fixedTaxCents = self::fixedTaxCents($fixedTaxes, $productCents, $goodsUntaxed, $productTaxCents);
            }

            $discounted = $discountCents > 0;
            $products = self::fromFrozen($productCents + $fixedTaxCents, $goods, $discounted, $goods);
            $taxes = self::added(self::fromFrozen($productTaxCents - $fixedTaxCents, $goodsTaxes, $discounted, [] !== array_filter($goodsTaxes) ? $goodsTaxes : $goods), $shippingTaxes);
        }

        return [
            'total' => $totalCents,
            'untaxed' => $untaxedCents,
            'untaxedDiscount' => $untaxedDiscountCents,
            'products' => self::added($products, $others),
            'shipping' => array_filter($shipping),
            'taxes' => self::added($taxes, $othersTaxes),
            'fixedTaxes' => $fixedTaxCents,
            'difference' => $difference,
        ];
    }

    /**
     * What each line of the credit note gives back, the discount aside: its rate, and its amounts to the cent
     * without tax and with it. The amounts with tax add up to the total and the discount.
     *
     * @return array<int, array{rate: float, untaxed: int, taxed: int}> by line id
     */
    public function lines(CreditNoteRecord $note, AccountingChart $chart): array
    {
        $rates = [];
        $untaxed = [];
        $taxed = [];

        foreach ($note->lines as $index => $line) {
            $filed = $this->filed($note, $line, $chart);
            $key = $line->id ?? $index;
            $rates[$key] = (float) $filed['rate'];
            $untaxed[$key] = $filed['amount'];
            $taxed[$key] = $filed['amount'] + $filed['tax'] + $filed['fixedTax'];
        }

        ['untaxed' => $untaxedCents, 'untaxedDiscount' => $untaxedDiscountCents] = $this->amountsByRate($note, $chart);
        $untaxed = PieceAmounts::centsAddingUpTo($untaxedCents + $untaxedDiscountCents, $untaxed);
        $taxed = PieceAmounts::centsAddingUpTo(PieceAmounts::cents($note->totalWithTax) + PieceAmounts::cents($note->discountWithTax), $taxed);
        $lines = [];

        foreach ($rates as $key => $rate) {
            $lines[$key] = ['rate' => $rate, 'untaxed' => $untaxed[$key], 'taxed' => $taxed[$key]];
        }

        return $lines;
    }

    /**
     * The lines by rate, before the discount. The goods are the lines of the order, added up before they are
     * rounded as the order adds them up, or every product of a credit note that has none; the discount is
     * theirs. The other amounts (a fee kept, a gesture) and the shipping are rounded one by one, in cents.
     *
     * @return array{goods: array<string, float>, goodsTaxes: array<string, float>, goodsUntaxed: float, fixedTaxes: float, others: array<string, int>, othersTaxes: array<string, int>, shipping: array<string, int>, shippingTaxes: array<string, int>}
     */
    private function linesByRate(CreditNoteRecord $note, AccountingChart $chart): array
    {
        $goods = [];
        $goodsTaxes = [];
        $goodsUntaxed = 0.0;
        $fixedTaxes = 0.0;
        $rounded = ['others' => [], 'shipping' => []];
        $roundedTaxes = ['others' => [], 'shipping' => []];
        $hasOrderLines = [] !== array_filter($note->lines, static fn (CreditNoteLine $line): bool => $line->ofOrder && $line->quantity > 0);

        foreach ($note->lines as $line) {
            ['rate' => $rate, 'fixedTaxRate' => $fixedTaxRate, 'amount' => $amount, 'tax' => $tax, 'fixedTax' => $fixedTax] = $this->filed($note, $line, $chart);

            if ($line->quantity <= 0 || (0.0 === $amount && 0.0 === $tax && 0.0 === $fixedTax)) {
                continue;
            }

            if ($line->isShipping() || ($hasOrderLines && !$line->ofOrder)) {
                $kind = $line->isShipping() ? 'shipping' : 'others';
                $cents = PieceAmounts::cents($amount);
                $rounded[$kind][$rate] = ($rounded[$kind][$rate] ?? 0) + $cents;
                $roundedTaxes[$kind][$rate] = ($roundedTaxes[$kind][$rate] ?? 0) + PieceAmounts::cents($amount + $tax) - $cents;

                continue;
            }

            if (0.0 !== $fixedTax) {
                $goods[$fixedTaxRate] = ($goods[$fixedTaxRate] ?? 0.0) + $fixedTax;
                $fixedTaxes += $fixedTax;
            }

            $goodsUntaxed += $amount;
            $goods[$rate] = ($goods[$rate] ?? 0.0) + $amount;
            $goodsTaxes[$rate] = ($goodsTaxes[$rate] ?? 0.0) + $tax;
        }

        return [
            'goods' => $goods,
            'goodsTaxes' => $goodsTaxes,
            'goodsUntaxed' => $goodsUntaxed,
            'fixedTaxes' => $fixedTaxes,
            'others' => $rounded['others'],
            'othersTaxes' => $roundedTaxes['others'],
            'shipping' => $rounded['shipping'],
            'shippingTaxes' => $roundedTaxes['shipping'],
        ];
    }

    /**
     * @return array{rate: string, fixedTaxRate: string, amount: float, tax: float, fixedTax: float}
     */
    private function filed(CreditNoteRecord $note, CreditNoteLine $line, AccountingChart $chart): array
    {
        if (null !== $line->soldLine && null !== $note->orderId) {
            return self::filedLine($chart, OrderLineRounding::ofOrder($note->orderId), $line->quantity, $line->unitPrice, $line->soldLine['unitTaxes'], $line->soldLine['unitTaxRates']);
        }

        $unitTax = $line->unitPriceWithTax - $line->unitPrice;
        [$rate, $fixedTax] = $line->isShipping()
            ? [PieceAmounts::postageRateOf($chart, $line->unitPrice, $unitTax, self::keptRates($note)), 0.0]
            : self::lineRate($line, $chart);

        return [
            'rate' => $rate,
            'fixedTaxRate' => $rate,
            'amount' => $line->unitPrice * $line->quantity,
            'tax' => ($unitTax - $fixedTax) * $line->quantity,
            'fixedTax' => $fixedTax * $line->quantity,
        ];
    }

    /**
     * @return list<?float>
     */
    private static function keptRates(CreditNoteRecord $note): array
    {
        return array_merge(...array_map(static fn (CreditNoteLine $line): array => $line->soldLine['unitTaxRates'] ?? [$line->rate], $note->lines));
    }

    /**
     * A line given back at the price it was sold goes where its invoice filed it: under the
     * percentage the order kept, its taxes of a fixed amount being part of the base.
     *
     * @return array{string, float} the rate, and the fixed taxes of a unit
     */
    private static function lineRate(CreditNoteLine $line, AccountingChart $chart): array
    {
        if (null !== $line->rate && null !== $chart->accountsOf(AccountingChart::rateKey($line->rate))) {
            $fixedTax = $line->unitPrice * $line->fixedTaxShare;
            $base = $line->unitPrice + $fixedTax;

            if (abs($line->unitPriceWithTax - $base * (1 + $line->rate / 100)) <= 0.0101) {
                return [AccountingChart::rateKey($line->rate), $fixedTax];
            }
        }

        // A percentage the chart has no account for is refused by name, as on the invoice.
        $keptRates = array_filter($line->soldLine['unitTaxRates'] ?? [$line->rate], static fn (?float $rate): bool => null !== $rate);
        $isMissingFromTheChart = [] !== $keptRates && (null === $line->rate || null === $chart->accountsOf(AccountingChart::rateKey($line->rate)));

        return [PieceAmounts::rateOf($chart, $line->unitPrice, $line->unitPriceWithTax - $line->unitPrice, $isMissingFromTheChart), 0.0];
    }

    /**
     * The tax a discount takes off, in cents: the discount is spread over the goods in proportion of their
     * amount with tax, and untaxed at the rate of each. Their fixed taxes shrink with them.
     *
     * @param array<string, float> $goods
     * @param array<string, float> $goodsTaxes
     */
    private static function taxOfTheDiscount(float $discountWithTax, array $goods, array $goodsTaxes, float $goodsUntaxed): int
    {
        $goodsWithTax = array_sum($goods) + array_sum($goodsTaxes);

        return $goodsWithTax > 0.0 ? PieceAmounts::cents($discountWithTax * ($goodsWithTax - $goodsUntaxed) / $goodsWithTax) : 0;
    }

    /**
     * Whether the discount was untaxed the way the invoice of the order untaxed its own: an order placed before
     * the discount was untaxed rate by rate took the tax off at another proportion, and its credit note follows it.
     */
    private function isUntaxedAsOnTheOrder(CreditNoteRecord $note, int $untaxedDiscountCents): bool
    {
        $order = null === $note->orderId ? null : OrderQuery::create()->findPk($note->orderId);
        $orderDiscount = (float) $order?->getDiscount();

        return null !== $order && $orderDiscount > 0.0
            && abs($untaxedDiscountCents - PieceAmounts::cents($note->discountWithTax * $order->getUntaxedDiscount() / $orderDiscount)) <= \count($note->lines);
    }

    /**
     * @param array<string, int> $cents
     *
     * @return array<string, float>
     */
    private static function inUnits(array $cents): array
    {
        return array_map(static fn (int $amount): float => $amount / 100, $cents);
    }

    /**
     * @param array<string, int> $amounts
     * @param array<string, int> $others
     *
     * @return array<string, int>
     */
    private static function added(array $amounts, array $others): array
    {
        foreach ($others as $rate => $cents) {
            $amounts[$rate] = ($amounts[$rate] ?? 0) + $cents;
        }

        return array_filter($amounts, static fn (int $cents): bool => 0 !== $cents);
    }

    protected function noAccountsMessage(string $ref, string $rate): string
    {
        return $this->trans('Credit note %ref: it gives back an amount taxed at %rate, a rate the chart of accounts has no account for.', ['%ref' => $ref, '%rate' => $rate.'%']);
    }

    protected function noTaxAccountMessage(string $ref, string $rate): string
    {
        return $this->trans('Credit note %ref: it gives back tax at %rate, a rate the chart of accounts gives no tax account.', ['%ref' => $ref, '%rate' => $rate.'%']);
    }
}
