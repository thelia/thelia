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

namespace Thelia\Domain\OrderApproval\Rule;

use Thelia\Domain\Checkout\Exception\CheckoutException;

/**
 * Why a rule sends the order to an approver: a code to branch on, a sentence the buyer and the
 * approver read (already translated) and the figures behind it.
 */
final readonly class OrderApprovalTrigger
{
    /**
     * @param array<string, scalar|null> $details
     */
    public function __construct(
        public string $code,
        public string $message,
        public array $details = [],
    ) {
    }

    /**
     * The refusal the tunnel used to answer, kept as the reason of the approval.
     */
    public static function fromRefusal(CheckoutException $refusal): self
    {
        return new self($refusal->violationCode(), $refusal->getMessage(), $refusal->violationDetails());
    }

    /**
     * @return array{code: string, message: string, details: array<string, scalar|null>}
     */
    public function toArray(): array
    {
        return ['code' => $this->code, 'message' => $this->message, 'details' => $this->details];
    }

    /**
     * @param array<array-key, mixed> $row
     */
    public static function fromArray(array $row): self
    {
        /** @var array<string, scalar|null> $details */
        $details = \is_array($row['details'] ?? null) ? $row['details'] : [];

        return new self((string) ($row['code'] ?? ''), (string) ($row['message'] ?? ''), $details);
    }
}
