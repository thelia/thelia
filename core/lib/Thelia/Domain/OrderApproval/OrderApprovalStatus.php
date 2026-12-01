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

namespace Thelia\Domain\OrderApproval;

/**
 * The state of an order approval request, as `order_approval_request.status` holds it.
 *
 * Only a pending request changes, once: an approver accepts or rejects it, its delay runs out,
 * or the shop closes it (the buyer left the company, the request no longer has a purpose). No
 * other value is ever written to the column.
 */
enum OrderApprovalStatus: string
{
    case Pending = 'pending';
    case Accepted = 'accepted';
    case Rejected = 'rejected';
    case Expired = 'expired';
    case Cancelled = 'cancelled';

    public function isFinal(): bool
    {
        return self::Pending !== $this;
    }
}
