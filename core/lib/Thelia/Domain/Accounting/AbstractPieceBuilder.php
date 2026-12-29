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

use Thelia\Core\Translation\Translator;
use Thelia\Domain\Pricing\OrderLineRounding;

/**
 * What the builders of the pieces of the journal share: the entries of a piece, written as
 * those of an invoice, and the language of what they say.
 */
abstract class AbstractPieceBuilder
{
    protected ?string $locale = null;

    /**
     * The customer debited of the total, the sales, the shipping and the tax credited, each by
     * rate with the highest rate first.
     *
     * @param array<string, int> $products       by rate, in cents
     * @param array<string, int> $shipping       by rate, in cents
     * @param array<string, int> $taxes          by rate, in cents
     * @param string|null        $productAccount the account of the sales instead of the one of their rate
     *
     * @return list<AccountingEntry>
     *
     * @throws OrderNotExportableException when the chart of accounts has no account for a rate
     */
    protected function invoiceEntries(AccountingChart $chart, string $ref, int $totalCents, array $products, array $shipping, array $taxes, ?string $productAccount = null): array
    {
        $entries = [new AccountingEntry(AccountingEntry::ROLE_CUSTOMER, $chart->customerAccount, null, $totalCents, 0)];

        foreach (PieceAmounts::byRate($products) as $rate => $cents) {
            $account = $this->accountsOf($chart, $rate, $ref)['product'];
            $entries[] = new AccountingEntry(AccountingEntry::ROLE_PRODUCT, $productAccount ?? $account, $rate, 0, $cents);
        }

        // The shipping has an account of its own: only its tax needs the accounts of its rate.
        foreach (PieceAmounts::byRate($shipping) as $rate => $cents) {
            $entries[] = new AccountingEntry(AccountingEntry::ROLE_SHIPPING, $chart->shippingAccount, $rate, 0, $cents);
        }

        foreach (PieceAmounts::byRate($taxes) as $rate => $cents) {
            $taxAccount = $this->accountsOf($chart, $rate, $ref)['tax'] ?? throw new OrderNotExportableException($this->noTaxAccountMessage($ref, $rate));
            $entries[] = new AccountingEntry(AccountingEntry::ROLE_TAX, $taxAccount, $rate, 0, $cents);
        }

        return $entries;
    }

    abstract protected function noAccountsMessage(string $ref, string $rate): string;

    abstract protected function noTaxAccountMessage(string $ref, string $rate): string;

    /**
     * @return array{product: string, tax: ?string}
     */
    private function accountsOf(AccountingChart $chart, string $rate, string $ref): array
    {
        return $chart->accountsOf($rate) ?? throw new OrderNotExportableException($this->noAccountsMessage($ref, $rate));
    }

    /**
     * A line of the order filed by rate, its amounts being those its order charged for the quantity.
     *
     * @param list<float>  $unitTaxes
     * @param list<?float> $unitTaxRates
     *
     * @return array{rate: string, fixedTaxRate: string, amount: float, tax: float, fixedTax: float}
     */
    protected static function filedLine(AccountingChart $chart, OrderLineRounding $rounding, float $quantity, float $unitPrice, array $unitTaxes, array $unitTaxRates): array
    {
        ['rate' => $rate, 'fixedTaxRate' => $fixedTaxRate, 'ratedTaxes' => $ratedTaxes, 'fixedTax' => $fixedTax] = PieceAmounts::lineFiling($chart, $unitPrice, $unitTaxes, $unitTaxRates);
        [$amount, $tax] = $rounding->lineAmounts($quantity, $unitPrice, $ratedTaxes);

        return [
            'rate' => $rate,
            'fixedTaxRate' => $fixedTaxRate,
            'amount' => $amount,
            'tax' => $tax,
            'fixedTax' => 0.0 !== $fixedTax ? $rounding->lineAmounts($quantity, $unitPrice, $unitTaxes)[1] - $tax : 0.0,
        ];
    }

    /**
     * What is left of the fixed taxes: a discount takes off as much of them as of the products.
     */
    protected static function fixedTaxCents(float $fixedTaxes, int $productCents, float $productsBeforeDiscount, int $productTaxCents): int
    {
        return min($productTaxCents, PieceAmounts::cents($productsBeforeDiscount > 0.0 ? $fixedTaxes * $productCents / 100 / $productsBeforeDiscount : $fixedTaxes));
    }

    /**
     * The amounts of each rate as the order froze them, rounded to the cent, brought to the
     * total of the invoice. What the discount took off is spread over the rates in proportion
     * of the weights; without discount, the difference is the rounding of the invoice and goes
     * to the largest line.
     *
     * @param array<string, float> $frozen
     * @param array<string, float> $weights
     *
     * @return array<string, int>
     */
    protected static function fromFrozen(int $total, array $frozen, bool $discounted, array $weights): array
    {
        if ([] === $frozen) {
            return PieceAmounts::allocate($total, $weights);
        }

        $shares = array_map(PieceAmounts::cents(...), $frozen);
        $difference = $total - array_sum($shares);

        if (0 === $difference) {
            return array_filter($shares, static fn (int $share): bool => 0 !== $share);
        }

        if ($discounted) {
            $sign = $difference < 0 ? -1 : 1;

            foreach (PieceAmounts::allocate(abs($difference), $weights) as $rate => $cents) {
                $shares[$rate] = ($shares[$rate] ?? 0) + $sign * $cents;
            }
        } else {
            $shares[PieceAmounts::largest($shares)] += $difference;
        }

        return array_filter($shares, static fn (int $share): bool => 0 !== $share);
    }

    /**
     * @param array<string, string> $parameters
     */
    protected function trans(string $message, array $parameters): string
    {
        return Translator::getInstance()->trans($message, $parameters, null, $this->locale);
    }
}
