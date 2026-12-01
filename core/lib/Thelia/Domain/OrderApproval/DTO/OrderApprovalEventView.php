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

/**
 * One line of the history of a request. `actorType` tells an administrator from an approver of
 * the company: `admin`, `customer` or `system`.
 */
final readonly class OrderApprovalEventView
{
    public function __construct(
        public string $action,
        public string $actorType,
        public ?int $customerId,
        public ?int $adminId,
        public ?string $actorName,
        public ?string $comment,
        public \DateTimeImmutable $createdAt,
    ) {
    }
}
