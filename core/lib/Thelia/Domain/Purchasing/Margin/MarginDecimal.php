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

/**
 * Signed decimal arithmetic on whole millionths, the scale of the DECIMAL(16,6) columns: an
 * amount never goes through a float, so 0.1 + 0.2 is 0.3. Ratios are rounded half away from
 * zero.
 *
 * @internal
 */
final class MarginDecimal
{
    public const int SCALE = 1_000_000;

    private const string PATTERN = '/^(-)?(\d{1,13})(?:\.(\d{0,6})\d*)?$/D';

    private function __construct()
    {
    }

    /**
     * Reads a decimal (a DECIMAL column, "12.5", "-3"); digits past the sixth decimal are cut.
     *
     * @throws \InvalidArgumentException on anything that is not a decimal
     */
    public static function toMicro(string|int $value): int
    {
        $text = trim((string) $value);

        if (1 !== preg_match(self::PATTERN, $text, $matches)) {
            throw new \InvalidArgumentException(\sprintf('"%s" is not a decimal amount.', mb_strimwidth($text, 0, 40, '...')));
        }

        $micro = (int) $matches[2] * self::SCALE + (int) str_pad($matches[3] ?? '', 6, '0');

        return '-' === $matches[1] ? -$micro : $micro;
    }

    /**
     * Writes millionths as a decimal of scale 6: "15.000000", "-0.500000".
     */
    public static function fromMicro(int $micro): string
    {
        return self::format($micro, 6);
    }

    /**
     * numerator / denominator in percent, two decimals; null when the denominator is zero.
     */
    public static function percentOf(int $numerator, int $denominator): ?string
    {
        return 0 === $denominator ? null : self::format(self::ratio($numerator, $denominator, 10_000), 2);
    }

    /**
     * numerator / denominator, two decimals; null when the denominator is zero.
     */
    public static function quotient(int $numerator, int $denominator): ?string
    {
        return 0 === $denominator ? null : self::format(self::ratio($numerator, $denominator, 100), 2);
    }

    /**
     * numerator × multiplier / denominator, rounded half away from zero. Both terms lose their
     * last digits together while the product would overflow: the ratio stays the same.
     */
    private static function ratio(int $numerator, int $denominator, int $multiplier): int
    {
        while (abs($numerator) > intdiv(\PHP_INT_MAX, 4 * $multiplier) || abs($denominator) > intdiv(\PHP_INT_MAX, 4)) {
            $numerator = intdiv($numerator, 10);
            $denominator = intdiv($denominator, 10);
        }

        if (0 === $denominator) {
            throw new \DivisionByZeroError('A ratio of amounts whose denominator is too small to be read.');
        }

        $negative = ($numerator < 0) !== ($denominator < 0);
        $scaled = abs($numerator) * $multiplier;
        $divisor = abs($denominator);
        $rounded = intdiv(2 * $scaled + $divisor, 2 * $divisor);

        return $negative ? -$rounded : $rounded;
    }

    private static function format(int $units, int $decimals): string
    {
        $scale = 10 ** $decimals;
        $sign = $units < 0 ? '-' : '';
        $absolute = abs($units);

        return $sign.intdiv($absolute, $scale).'.'.str_pad((string) ($absolute % $scale), $decimals, '0', \STR_PAD_LEFT);
    }
}
