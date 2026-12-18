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

namespace Thelia\Domain\Promotion\Coupon\Service;

use Thelia\Domain\SaleUnit\Config\SaleUnitConfigScope;

/**
 * The sale unit whose promotions apply: its own, and the national ones it falls
 * back to. A code names the promotion of that unit when it has one, the national
 * one otherwise.
 *
 * It is the unit of the cart being priced. A cart priced outside of the session
 * (CartDiscountScope) carries it; the cart of the session follows the unit of the
 * request before anything reads it, so the unit of the request is read instead,
 * which neither restores a cart nor runs a query. Null is the national scope: a
 * single shop, the back office, a command.
 */
final class CouponSaleUnitScope
{
    public static function current(): ?int
    {
        $scopedCart = CartDiscountScope::cart();

        if (null !== $scopedCart) {
            return null === $scopedCart->getSaleUnitId() ? null : (int) $scopedCart->getSaleUnitId();
        }

        return SaleUnitConfigScope::current();
    }
}
