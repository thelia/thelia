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

namespace Thelia\Domain\Purchasing\Margin;

use Thelia\Domain\Purchasing\Exception\InvalidPriceTargetException;

/**
 * The selling price excluding taxes that a cost and a target give, and the test of a price
 * under its cost. Amounts are decimal strings computed on whole millionths, never floats; the
 * price is rounded to the cent, half away from zero.
 */
final class PriceFromCost
{
    private const int CENT = 10_000;

    private function __construct()
    {
    }

    /**
     * cost × coefficient.
     *
     * @throws InvalidPriceTargetException when the coefficient is not a number above zero
     */
    public static function fromCoefficient(string $cost, string $coefficient): string
    {
        $coefficientMicro = self::read($coefficient, 'coefficient');

        if ($coefficientMicro <= 0) {
            throw new InvalidPriceTargetException('A coefficient must be above zero.');
        }

        $costMicro = self::cost($cost);

        if ($coefficientMicro > 1_000_000 * MarginDecimal::SCALE) {
            throw new InvalidPriceTargetException('The price is too large to be computed.');
        }

        return self::cents($costMicro, $coefficientMicro, MarginDecimal::SCALE);
    }

    /**
     * cost / (1 − rate / 100): the margin is the given share of the price.
     *
     * @throws InvalidPriceTargetException when the rate is not a number from 0 included to 100 excluded
     */
    public static function fromMarkupRate(string $cost, string $ratePercent): string
    {
        $rateMicro = self::read($ratePercent, 'markup rate');

        if ($rateMicro < 0 || $rateMicro >= 100 * MarginDecimal::SCALE) {
            throw new InvalidPriceTargetException('A markup rate must be at least 0 % and below 100 %.');
        }

        $hundred = 100 * MarginDecimal::SCALE;

        return self::cents(self::cost($cost), $hundred, $hundred - $rateMicro);
    }

    /**
     * Whether a price excluding taxes is under the cost excluding taxes. An unknown cost is
     * never a loss; a price equal to the cost is not one either.
     */
    public static function isBelowCost(string $priceExcludingTaxes, ?string $cost): bool
    {
        if (null === $cost || '' === trim($cost) || '' === trim($priceExcludingTaxes)) {
            return false;
        }

        return MarginDecimal::toMicro($priceExcludingTaxes) < MarginDecimal::toMicro($cost);
    }

    private static function read(string $value, string $label): int
    {
        $text = str_replace(',', '.', trim($value));

        try {
            return MarginDecimal::toMicro($text);
        } catch (\InvalidArgumentException|\TypeError $e) {
            throw new InvalidPriceTargetException(\sprintf('The %s is not a number.', $label), previous: $e);
        }
    }

    private static function cost(string $cost): int
    {
        try {
            $micro = MarginDecimal::toMicro($cost);
        } catch (\InvalidArgumentException|\TypeError $e) {
            throw new InvalidPriceTargetException('The cost is not a number.', previous: $e);
        }

        if ($micro < 0) {
            throw new InvalidPriceTargetException('The cost cannot be negative.');
        }

        return $micro;
    }

    /**
     * factor × multiplier / divisor, on millionths, rounded once to the cent, half away from zero,
     * as a decimal of scale 6. The factor is divided first (factor = quotient × divisor + remainder),
     * so no intermediate product overflows while the price itself fits.
     *
     * @throws InvalidPriceTargetException when the price is too large to be computed
     */
    private static function cents(int $factor, int $multiplier, int $divisor): string
    {
        $quotient = intdiv($factor, $divisor);

        if ($quotient > intdiv(\PHP_INT_MAX >> 2, $multiplier)) {
            throw new InvalidPriceTargetException('The price is too large to be computed.');
        }

        // remainder < divisor (at most 10^8) and multiplier at most 10^12: the product stays below 10^18.
        $rest = ($factor % $divisor) * $multiplier;
        $micro = $quotient * $multiplier + intdiv($rest, $divisor);
        $cents = intdiv($micro, self::CENT);

        // What is left under the cent, millionths and their fraction, compared with half a cent.
        if (2 * (($micro % self::CENT) * $divisor + $rest % $divisor) >= self::CENT * $divisor) {
            ++$cents;
        }

        return MarginDecimal::fromMicro($cents * self::CENT);
    }
}
