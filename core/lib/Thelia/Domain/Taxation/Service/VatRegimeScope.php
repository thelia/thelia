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

namespace Thelia\Domain\Taxation\Service;

use Thelia\Domain\Taxation\Enum\VatRegime;

/**
 * The VAT regime an order was placed under, while that order is taxed again.
 *
 * Every calculator reads the regime of the shop by itself, down to the ones a delivery module
 * builds for its postage: the regime of the order is read here instead of being handed to them.
 */
final class VatRegimeScope
{
    private static ?VatRegime $regime = null;

    /**
     * @template T
     *
     * @param callable(): T $call
     *
     * @return T
     */
    public static function within(VatRegime $regime, callable $call): mixed
    {
        $previousRegime = self::$regime;
        self::$regime = $regime;

        try {
            return $call();
        } finally {
            self::$regime = $previousRegime;
        }
    }

    /** Null outside the taxation of an order already placed. */
    public static function current(): ?VatRegime
    {
        return self::$regime;
    }
}
