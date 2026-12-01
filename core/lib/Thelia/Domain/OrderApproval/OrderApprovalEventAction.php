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
 * What the history of a request records, one row of `order_approval_request_event` each.
 */
enum OrderApprovalEventAction: string
{
    case Created = 'created';
    case Commented = 'commented';
    case Accepted = 'accepted';
    case Rejected = 'rejected';
    case Expired = 'expired';
    case Cancelled = 'cancelled';
    case Extended = 'extended';
    case Reminded = 'reminded';
    case Resumed = 'resumed';
    case Ordered = 'ordered';
}
