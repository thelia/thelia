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

use Thelia\Domain\Pricing\MoneyRounding;

/**
 * The arithmetic the pieces of the journal share: whole cents, split in proportion, sorted
 * by rate, converted to the shop currency.
 */
final class PieceAmounts
{
    /**
     * The rate the chart files an amount and its tax under (AccountingChart::rateFor()); the
     * rate the two amounts make when the chart has none that fits, for the refusal to name it.
     */
    public static function rateOf(AccountingChart $chart, float $amount, float $tax, bool $isPercentRecorded = false): string
    {
        return $chart->rateFor($amount, $tax, $isPercentRecorded) ?? AccountingChart::rateKey(0.0 !== $amount ? $tax / $amount * 100 : 0.0);
    }

    /**
     * How a frozen line is filed: under the percentage its order kept, and, for an order placed
     * before that was kept, under the rate its amounts make. A tax of a fixed amount beside a
     * percentage (an eco-contribution) is no VAT: it is part of the base the percentage taxed,
     * or untaxed when it was added after it. Several percentages on a line make one rate, theirs.
     *
     * @param list<float>  $unitTaxes
     * @param list<?float> $unitTaxRates
     *
     * @return array{rate: string, fixedTaxRate: string, ratedTaxes: list<float>, fixedTax: float}
     */
    public static function lineFiling(AccountingChart $chart, float $unitPrice, array $unitTaxes, array $unitTaxRates): array
    {
        $rates = array_filter($unitTaxRates, static fn (?float $rate): bool => null !== $rate);

        if ([] === $rates) {
            $rate = self::rateOf($chart, $unitPrice, array_sum($unitTaxes));

            return ['rate' => $rate, 'fixedTaxRate' => $rate, 'ratedTaxes' => $unitTaxes, 'fixedTax' => 0.0];
        }

        $ratedTaxes = array_values(array_intersect_key($unitTaxes, $rates));
        $tax = array_sum($ratedTaxes);
        $fixedTax = array_sum($unitTaxes) - $tax;
        $base = $unitPrice + $fixedTax;
        $percent = 1 === \count($rates) ? reset($rates) : self::percentOfSeveral($rates, $unitPrice, $base, $tax);
        $fixedTaxIsUntaxed = null !== $percent && abs($tax - $unitPrice * $percent / 100) < abs($tax - $base * $percent / 100);
        $rate = null === $percent || 0.0 === (float) $percent
            ? self::rateOf($chart, $fixedTaxIsUntaxed ? $unitPrice : $base, $tax, true)
            : $chart->rateForPercent($percent) ?? AccountingChart::rateKey($percent);

        return [
            'rate' => $rate,
            'fixedTaxRate' => $fixedTaxIsUntaxed ? AccountingChart::rateKey(0.0) : $rate,
            'ratedTaxes' => $ratedTaxes,
            'fixedTax' => $fixedTax,
        ];
    }

    /**
     * What several percentages come to: their sum, or their product when one is charged on top of
     * the other. The one that gives the tax back is kept rather than the rate the amounts make,
     * which the six decimals of a low price would move by a hundredth.
     *
     * @param array<int, float> $percents
     */
    private static function percentOfSeveral(array $percents, float $unitPrice, float $base, float $tax): ?float
    {
        $sum = array_sum($percents);
        $onTopOfEachOther = (array_product(array_map(static fn (float $percent): float => 1 + $percent / 100, $percents)) - 1) * 100;

        foreach ([$sum, $onTopOfEachOther] as $percent) {
            foreach ([$unitPrice, $base] as $taxed) {
                if (abs($tax - $taxed * $percent / 100) < 0.0000005 * (\count($percents) + 1)) {
                    return $percent;
                }
            }
        }

        return $base > 0.0 && $tax > 0.0 ? $tax / $base * 100 : null;
    }

    /**
     * The rate a postage is filed under. The tax of a low amount fits several rates to the
     * cent: one that is known to be at work on the order is preferred to any other.
     *
     * @param list<?float> $knownRates
     */
    public static function postageRateOf(AccountingChart $chart, float $amount, float $tax, array $knownRates): string
    {
        foreach ($knownRates as $rate) {
            if (null !== $rate && $tax > 0.0
                && null !== $chart->accountsOf(AccountingChart::rateKey($rate))
                && self::cents($amount * $rate / 100) === self::cents($tax)) {
                return AccountingChart::rateKey($rate);
            }
        }

        return self::rateOf($chart, $amount, $tax);
    }

    /**
     * Splits whole cents in proportion of the weights; the cents the rounding leaves go to
     * the largest remainders, so the shares add up to the total exactly. Nothing to weigh
     * puts everything on the first key.
     *
     * @param array<string, float> $weights
     *
     * @return array<string, int>
     */
    public static function allocate(int $cents, array $weights): array
    {
        if (0 === $cents) {
            return [];
        }

        $sum = array_sum(array_map(abs(...), $weights));

        if ([] === $weights || $sum <= 0.0) {
            return [array_key_first($weights) ?? AccountingChart::rateKey(0.0) => $cents];
        }

        $shares = [];
        $remainders = [];

        foreach ($weights as $key => $weight) {
            $exact = $cents * abs($weight) / $sum;
            $shares[$key] = (int) floor($exact);
            $remainders[$key] = $exact - $shares[$key];
        }

        arsort($remainders);

        foreach (array_keys($remainders) as $key) {
            if (array_sum($shares) >= $cents) {
                break;
            }

            ++$shares[$key];
        }

        return array_filter($shares, static fn (int $share): bool => 0 !== $share);
    }

    /**
     * Amounts rounded to the cent so that they add up to the total printed under them. The cents
     * the rounding of each one adds or drops are taken back where it moved the amount the most; a
     * total further away than a cent an amount is another matter, and they are left as they are.
     *
     * @param array<int, float> $amounts
     *
     * @return array<int, int> in cents, with the keys of the amounts
     */
    public static function centsAddingUpTo(int $totalCents, array $amounts): array
    {
        $cents = array_map(self::cents(...), $amounts);
        $difference = $totalCents - array_sum($cents);
        $adjustable = array_filter($cents, static fn (int $amount): bool => 0 !== $amount);

        if (0 === $difference || abs($difference) > \count($adjustable)) {
            return $cents;
        }

        $step = $difference <=> 0;
        $drifts = [];

        foreach (array_keys($adjustable) as $key) {
            $drifts[$key] = round($step * ($amounts[$key] * 100 - $cents[$key]), 4);
        }

        arsort($drifts);

        foreach (\array_slice(array_keys($drifts), 0, abs($difference)) as $key) {
            $cents[$key] += $step;
        }

        return $cents;
    }

    /**
     * @param array<string, int> $amounts
     *
     * @return array<string, int> the highest rate first
     */
    public static function byRate(array $amounts): array
    {
        uksort($amounts, static fn (string $left, string $right): int => (float) $right <=> (float) $left);

        return $amounts;
    }

    /**
     * Each line converted at the rate of the order and rounded half up to the cent the way
     * {@see cents()} rounds, so that the piece is the same on every PHP version; the cent the
     * conversion leaves goes on the largest credit so that the piece still balances.
     *
     * @param list<AccountingEntry> $entries
     *
     * @return list<AccountingEntry>
     */
    public static function inShopCurrency(array $entries, float $rate): array
    {
        $rate = $rate > 0 ? $rate : 1.0;
        $converted = [];

        foreach ($entries as $entry) {
            $converted[] = new AccountingEntry(
                $entry->role,
                $entry->account,
                $entry->rateKey,
                self::cents($entry->debitCents / 100 / $rate),
                self::cents($entry->creditCents / 100 / $rate),
                $entry->debitCents + $entry->creditCents,
            );
        }

        $difference = array_sum(array_map(static fn (AccountingEntry $entry): int => $entry->debitCents - $entry->creditCents, $converted));

        if (0 !== $difference) {
            // On the largest sale rather than on a tax: the tax stays the converted tax.
            $largest = null;

            foreach ([AccountingEntry::ROLE_PRODUCT, AccountingEntry::ROLE_SHIPPING, AccountingEntry::ROLE_TAX] as $role) {
                foreach ($converted as $index => $entry) {
                    if ($role === $entry->role && $entry->creditCents > 0 && (null === $largest || $entry->creditCents > $converted[$largest]->creditCents)) {
                        $largest = $index;
                    }
                }

                if (null !== $largest) {
                    break;
                }
            }

            if (null !== $largest) {
                $entry = $converted[$largest];
                $converted[$largest] = new AccountingEntry($entry->role, $entry->account, $entry->rateKey, 0, $entry->creditCents + $difference, $entry->foreignCents);
            }
        }

        return array_values(array_filter($converted, static fn (AccountingEntry $entry): bool => 0 !== $entry->debitCents || 0 !== $entry->creditCents));
    }

    /**
     * The rate of the largest amount, the first one when several are as large.
     *
     * @param array<string, int> $amounts
     */
    public static function largest(array $amounts): ?string
    {
        $largest = null;

        foreach ($amounts as $rate => $cents) {
            if (null === $largest || abs($cents) > abs($amounts[$largest])) {
                $largest = (string) $rate;
            }
        }

        return $largest;
    }

    public static function cents(float $amount): int
    {
        return (int) round(MoneyRounding::toTheCent($amount) * 100);
    }
}
