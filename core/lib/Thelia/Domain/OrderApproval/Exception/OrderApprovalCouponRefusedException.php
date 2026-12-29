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

namespace Thelia\Domain\OrderApproval\Exception;

/**
 * A promo code typed on a cart that still holds what an approver accepted: its discount is part of
 * the approval, and another one would silently send the order back to the approver.
 */
final class OrderApprovalCouponRefusedException extends OrderApprovalException
{
    public const string CODE = 'order-approval-coupon-refused';

    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('A promo code cannot be used on an approved order.', previous: $previous);
    }

    public function errorCode(): string
    {
        return self::CODE;
    }
}
