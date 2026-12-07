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

namespace Thelia\Domain\Cart\Service;

use Thelia\Domain\Shipping\ProductRule\ProductShippingRuleQuoter;
use Thelia\Model\Cart;
use Thelia\Model\OrderPostage;

/**
 * What a coupon that offers the delivery leaves due on a cart: the surcharges of its products.
 *
 * The postage a free-delivery coupon writes on the cart is that amount, or nothing when the
 * products carry no surcharge. The same figure the coupon writes, read the same way.
 */
class FreeDeliverySurcharge
{
    public function __construct(private readonly ProductShippingRuleQuoter $productShippingRuleQuoter)
    {
    }

    public function of(Cart $cart): ?OrderPostage
    {
        return $this->productShippingRuleQuoter->surchargeLeftOnTheCart($cart);
    }
}
