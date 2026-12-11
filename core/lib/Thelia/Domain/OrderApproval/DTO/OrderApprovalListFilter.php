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
 * What a list of requests is narrowed to. A status of pending lists the requests still waiting
 * (their delay not run out); expired lists the ones recorded expired and the pending ones past
 * their delay.
 */
final readonly class OrderApprovalListFilter
{
    public const int MAX_PER_PAGE = 100;

    public function __construct(
        public ?int $companyId = null,
        public ?OrderApprovalStatus $status = null,
        public ?int $requesterId = null,
        public int $page = 1,
        public int $perPage = 20,
    ) {
    }

    public function page(): int
    {
        return max(1, $this->page);
    }

    public function perPage(): int
    {
        return min(self::MAX_PER_PAGE, max(1, $this->perPage));
    }
}
