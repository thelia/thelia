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

namespace Thelia\Domain\Credit\DTO;

/**
 * An order with something left to settle. The amounts are DECIMAL strings in the currency of the
 * order; $remaining is what the order adds to the outstanding, in the default currency of the shop.
 */
final readonly class DuePayment
{
    public function __construct(
        public int $orderId,
        public string $orderRef,
        public int $customerId,
        public string $customerName,
        public ?int $companyId,
        public ?string $companyName,
        public ?\DateTimeImmutable $orderedAt,
        public ?\DateTimeImmutable $dueDate,
        public string $currencyCode,
        public string $total,
        public string $settled,
        public string $balance,
        public string $remaining,
        public int $daysOverdue,
    ) {
    }
}
