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

use Psr\Clock\ClockInterface;
use Thelia\Domain\OrderApproval\OrderApprovalStatus;
use Thelia\Model\OrderApprovalRequest;

/**
 * Whether a request is expired, read from its date: a pending request whose delay ran out is
 * expired from that moment on, whether or not the expiry command has written it yet.
 */
final readonly class OrderApprovalExpiry
{
    public function __construct(private ClockInterface $clock)
    {
    }

    public function statusOf(OrderApprovalRequest $request): OrderApprovalStatus
    {
        $stored = OrderApprovalStatus::from((string) $request->getStatus());

        return OrderApprovalStatus::Pending === $stored && $this->isPastItsDelay($request) ? OrderApprovalStatus::Expired : $stored;
    }

    public function isPastItsDelay(OrderApprovalRequest $request): bool
    {
        $expiresAt = $request->getExpiresAt();

        return $expiresAt instanceof \DateTimeInterface && $expiresAt <= $this->clock->now();
    }
}
