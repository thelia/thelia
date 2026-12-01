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

namespace Thelia\Domain\OrderApproval\Service;

/**
 * Amounts as the DECIMAL(16,6) columns hold them, added and subtracted in millionths, never
 * through a float, so that a frozen price is the price that was frozen. A gap may be negative.
 */
final class OrderApprovalAmount
{
    private const int SCALE = 1_000_000;

    public const string ZERO = '0.000000';

    public static function fromFloat(float $amount): string
    {
        return self::fromMicros((int) round($amount * self::SCALE));
    }

    public static function normalize(string|float|int|null $amount): string
    {
        if (null === $amount || '' === $amount) {
            return self::ZERO;
        }

        return \is_string($amount) ? self::fromMicros(self::toMicros($amount)) : self::fromFloat((float) $amount);
    }

    public static function add(string ...$amounts): string
    {
        return self::fromMicros(array_sum(array_map(self::toMicros(...), $amounts)));
    }

    public static function subtract(string $left, string $right): string
    {
        return self::fromMicros(self::toMicros($left) - self::toMicros($right));
    }

    public static function multiply(string $amount, float $factor): string
    {
        return self::fromMicros((int) round(self::toMicros($amount) * $factor));
    }

    public static function isZero(string $amount): bool
    {
        return 0 === self::toMicros($amount);
    }

    public static function toMicros(string $amount): int
    {
        $amount = trim($amount);
        $negative = str_starts_with($amount, '-');
        [$integer, $fraction] = array_pad(explode('.', ltrim($amount, '+-'), 2), 2, '');
        $micros = ((int) $integer * self::SCALE) + (int) str_pad(substr($fraction, 0, 6), 6, '0');

        return $negative ? -$micros : $micros;
    }

    public static function fromMicros(int $micros): string
    {
        $sign = $micros < 0 ? '-' : '';
        $micros = abs($micros);

        return $sign.intdiv($micros, self::SCALE).'.'.str_pad((string) ($micros % self::SCALE), 6, '0', \STR_PAD_LEFT);
    }
}
