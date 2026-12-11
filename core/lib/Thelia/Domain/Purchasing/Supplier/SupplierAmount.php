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

namespace Thelia\Domain\Purchasing\Supplier;

use Thelia\Domain\Purchasing\Exception\InvalidSupplierDataException;

/**
 * An amount typed by an administrator, as the decimal of scale 6 a DECIMAL(16,6) column
 * stores: a comma is read as the decimal separator, empty means unknown.
 */
final class SupplierAmount
{
    public static function normalize(?string $value, string $field): ?string
    {
        $value = null === $value ? null : str_replace(',', '.', trim($value));

        if (null === $value || '' === $value) {
            return null;
        }

        if (!is_numeric($value) || (float) $value < 0) {
            throw new InvalidSupplierDataException('An amount must be a positive number.', $field);
        }

        return number_format((float) $value, 6, '.', '');
    }
}
