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

namespace Thelia\Domain\OrderApproval\DTO;

use Thelia\Domain\OrderApproval\OrderApprovalStatus;

/**
 * A request in a list: enough to recognise it and open it. `status` is the status as it is now,
 * a pending request past its delay read as expired.
 */
final readonly class OrderApprovalSummary
{
    public function __construct(
        public int $id,
        public int $companyId,
        public string $companyName,
        public ?int $requesterId,
        public ?string $requesterName,
        public OrderApprovalStatus $status,
        public string $totalAmount,
        public int $currencyId,
        public string $currencyCode,
        public \DateTimeImmutable $createdAt,
        public \DateTimeImmutable $expiresAt,
        public ?\DateTimeImmutable $decidedAt,
        public ?int $orderId,
    ) {
    }
}
