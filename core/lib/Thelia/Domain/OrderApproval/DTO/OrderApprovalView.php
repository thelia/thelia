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
use Thelia\Domain\OrderApproval\Rule\OrderApprovalTrigger;

/**
 * A request as its screens show it: the buyer and the company, why it waits, the frozen lines
 * with their gaps and availability, the frozen addresses and carriers, the decision, the history.
 *
 * `postage` is the postage as the cart quoted it; `deliveryAmount` is what the buyer pays of it.
 *
 * `status` is the status as it is now (a pending request past its delay reads expired);
 * `isDecidable` says whether a decision can still be taken on it, whoever takes it.
 */
final readonly class OrderApprovalView
{
    /**
     * @param list<OrderApprovalTrigger>      $triggers
     * @param array<string, scalar|null>|null $deliveryAddress
     * @param array<string, scalar|null>|null $invoiceAddress
     * @param list<OrderApprovalLineView>     $lines
     * @param list<OrderApprovalEventView>    $events
     */
    public function __construct(
        public int $id,
        public int $companyId,
        public string $companyName,
        public ?int $requesterId,
        public ?string $requesterName,
        public ?string $requesterEmail,
        public OrderApprovalStatus $status,
        public array $triggers,
        public ?string $buyerComment,
        public int $currencyId,
        public string $currencyCode,
        public string $totalAmount,
        public string $totalAmountDefaultCurrency,
        public string $postage,
        public string $discount,
        public ?array $deliveryAddress,
        public ?array $invoiceAddress,
        public ?int $deliveryModuleId,
        public ?string $deliveryModuleCode,
        public ?int $paymentModuleId,
        public ?string $paymentModuleCode,
        public \DateTimeImmutable $createdAt,
        public \DateTimeImmutable $expiresAt,
        public ?\DateTimeImmutable $decidedAt,
        public ?int $decidedByCustomerId,
        public ?int $decidedByAdminId,
        public ?string $decisionReason,
        public ?int $orderId,
        public array $lines,
        public array $events,
        public ?string $deliveryAmount = null,
        public ?string $giftWrappingAmount = null,
        public ?string $giftWrappingTitle = null,
    ) {
    }

    public function isDecidable(): bool
    {
        return OrderApprovalStatus::Pending === $this->status;
    }

    /**
     * @return list<OrderApprovalLineView>
     */
    public function unavailableLines(): array
    {
        return array_values(array_filter($this->lines, static fn (OrderApprovalLineView $line): bool => !$line->isAvailable()));
    }
}
