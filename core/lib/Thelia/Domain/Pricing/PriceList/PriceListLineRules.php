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

namespace Thelia\Domain\Pricing\PriceList;

/**
 * The rules of the amount of a price list line, shared by every writer of lines: a decimal is
 * non-negative, typed with a comma or a point, six decimals at most; a discount is more than 0
 * and 100 at most.
 */
final readonly class PriceListLineRules
{
    private const string DECIMAL_PATTERN = '/^(\d{1,10})(?:\.(\d{1,6}))?$/';

    /**
     * The decimal rewritten with exactly 6 decimals ('9.5' => '9.500000'); null for anything else,
     * signs and exponents included.
     */
    public function decimal(string $value): ?string
    {
        if (1 !== preg_match(self::DECIMAL_PATTERN, str_replace(',', '.', trim($value)), $parts)) {
            return null;
        }

        return $parts[1].'.'.str_pad($parts[2] ?? '', 6, '0');
    }

    /**
     * The discount as a decimal, or null when it is not one or is out of ]0, 100].
     */
    public function discount(string $value): ?string
    {
        $discount = $this->decimal($value);

        if (null === $discount || (float) $discount <= 0.0 || (float) $discount > 100.0) {
            return null;
        }

        return $discount;
    }

    public function isMinimumQuantity(string $value): bool
    {
        return 1 === preg_match('/^\d{1,9}$/', $value) && (int) $value >= 1;
    }
}
