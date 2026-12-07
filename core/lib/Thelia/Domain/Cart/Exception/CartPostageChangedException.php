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

namespace Thelia\Domain\Cart\Exception;

use Thelia\Domain\Checkout\Enum\CheckoutViolationCode;
use Thelia\Domain\Checkout\Exception\CheckoutException;

/**
 * The delivery of the cart is not free any more.
 *
 * A coupon that offers the delivery leaves the cart with no postage. When that coupon expires
 * before the payment, nothing gives the postage back: the payment quotes it again and stops,
 * and the buyer, who sees what the delivery costs now, confirms it. Also raised when the
 * carrier cannot quote at that moment: the order is not written on a delivery nobody agreed to.
 */
final class CartPostageChangedException extends CheckoutException
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('The price of the delivery has changed. Please review your cart before paying.', 0, $previous);
    }

    public function violationCode(): string
    {
        return CheckoutViolationCode::CartPostageChanged->value;
    }
}
