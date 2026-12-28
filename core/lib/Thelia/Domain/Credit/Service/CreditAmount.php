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

namespace Thelia\Domain\Credit\Service;

/**
 * Amounts of the credit account, kept as DECIMAL strings and computed in millionths so that no
 * float comes in: the columns hold ten digits and six decimals, which an integer holds whole.
 */
final class CreditAmount
{
    private const int SCALE = 1_000_000;

    /** What a DECIMAL(16,6) holds, with an optional minus sign. */
    private const string PATTERN = '/^-?\d{1,10}(\.\d{1,6})?$/';

    public static function isValid(string $amount): bool
    {
        return 1 === preg_match(self::PATTERN, $amount);
    }

    /**
     * @return int negative when $left is the smaller amount, zero when they are equal, positive otherwise
     */
    public static function compare(string $left, string $right): int
    {
        return self::toMillionths($left) <=> self::toMillionths($right);
    }

    public static function subtract(string $left, string $right): string
    {
        return self::fromMillionths(self::toMillionths($left) - self::toMillionths($right));
    }

    public static function add(string $left, string $right): string
    {
        return self::fromMillionths(self::toMillionths($left) + self::toMillionths($right));
    }

    /**
     * Rounded half away from zero to the decimals a currency counts.
     */
    public static function round(string $amount, int $decimals): string
    {
        $millionths = self::toMillionths($amount);
        $coin = 10 ** (6 - max(0, min(6, $decimals)));
        $rounded = intdiv(abs($millionths) + intdiv($coin, 2), $coin) * $coin;

        return self::fromMillionths($millionths < 0 ? -$rounded : $rounded);
    }

    /**
     * Normalised to six decimals, the way the database returns the column.
     */
    public static function normalize(string $amount): string
    {
        return self::fromMillionths(self::toMillionths($amount));
    }

    private static function toMillionths(string $amount): int
    {
        if (!self::isValid($amount)) {
            throw new \InvalidArgumentException(\sprintf('"%s" is not an amount of the credit account.', $amount));
        }

        $negative = str_starts_with($amount, '-');
        [$integer, $fraction] = array_pad(explode('.', ltrim($amount, '-'), 2), 2, '');
        $millionths = (int) $integer * self::SCALE + (int) str_pad($fraction, 6, '0');

        return $negative ? -$millionths : $millionths;
    }

    private static function fromMillionths(int $millionths): string
    {
        $sign = $millionths < 0 ? '-' : '';
        $absolute = abs($millionths);

        return \sprintf('%s%d.%06d', $sign, intdiv($absolute, self::SCALE), $absolute % self::SCALE);
    }
}
