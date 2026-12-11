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

namespace Thelia\Domain\Sales\Impersonation;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The impersonation the session runs, as the session keeps it: who acts on behalf of whom, the
 * line of the log that records it, and what the session held before, given back at the end.
 *
 * Read on every request without touching the database: the banner, the guards and the order
 * stamp all start from it.
 */
#[Exclude]
final readonly class ImpersonationMarker
{
    public function __construct(
        public int $logId,
        public int $adminId,
        public int $customerId,
        public ?int $previousCustomerId,
        public ?int $previousCartId,
        public string $customerName,
    ) {
    }

    /**
     * @param array<mixed> $stored
     */
    public static function fromSession(mixed $stored): ?self
    {
        if (!\is_array($stored) || !isset($stored['logId'], $stored['adminId'], $stored['customerId'])) {
            return null;
        }

        return new self(
            (int) $stored['logId'],
            (int) $stored['adminId'],
            (int) $stored['customerId'],
            isset($stored['previousCustomerId']) ? (int) $stored['previousCustomerId'] : null,
            isset($stored['previousCartId']) ? (int) $stored['previousCartId'] : null,
            (string) ($stored['customerName'] ?? ''),
        );
    }

    /**
     * @return array<string, int|string|null>
     */
    public function toSession(): array
    {
        return [
            'logId' => $this->logId,
            'adminId' => $this->adminId,
            'customerId' => $this->customerId,
            'previousCustomerId' => $this->previousCustomerId,
            'previousCartId' => $this->previousCartId,
            'customerName' => $this->customerName,
        ];
    }
}
