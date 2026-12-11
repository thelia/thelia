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

        if ($coefficientMicro > 1_000_000 * MarginDecimal::SCALE || $costMicro > intdiv(\PHP_INT_MAX, 4 * $coefficientMicro)) {
            throw new InvalidPriceTargetException('The price is too large to be computed.');
        }

        return self::cents($costMicro * $coefficientMicro, MarginDecimal::SCALE);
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

        $costMicro = self::cost($cost);
        $hundred = 100 * MarginDecimal::SCALE;

        if ($costMicro > intdiv(\PHP_INT_MAX, 4 * $hundred)) {
            throw new InvalidPriceTargetException('The price is too large to be computed.');
        }

        return self::cents($costMicro * $hundred, $hundred - $rateMicro);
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
        } catch (\InvalidArgumentException|\TypeError) {
            throw new InvalidPriceTargetException(\sprintf('The %s is not a number.', $label));
        }
    }

    private static function cost(string $cost): int
    {
        try {
            $micro = MarginDecimal::toMicro($cost);
        } catch (\InvalidArgumentException|\TypeError) {
            throw new InvalidPriceTargetException('The cost is not a number.');
        }

        if ($micro < 0) {
            throw new InvalidPriceTargetException('The cost cannot be negative.');
        }

        return $micro;
    }

    /**
     * numerator / denominator on millionths, rounded to the cent half away from zero, as a decimal of scale 6.
     */
    private static function cents(int $numerator, int $denominator): string
    {
        $micro = intdiv(2 * $numerator + $denominator, 2 * $denominator);
        $rounded = intdiv(2 * $micro + self::CENT, 2 * self::CENT) * self::CENT;

        return MarginDecimal::fromMicro($rounded);
    }
}
