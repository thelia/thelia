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

use Thelia\Domain\TradeTerms\TradeTermsOrigin;

/**
 * The credit account of a customer at one moment, in the default currency of the shop.
 *
 * `limit` and `available` are null when the customer has no right to pay on account (no trade
 * terms, or terms with no limit). `available` is the limit less the outstanding and goes
 * negative once the limit is exceeded; a block or an override does not change it, they are read
 * from `blocked` and `overrideActive`.
 */
final readonly class CreditPosition
{
    public function __construct(
        public ?string $limit,
        public string $outstanding,
        public ?string $available,
        public bool $blocked,
        public ?\DateTimeImmutable $overrideUntil,
        public bool $overrideActive,
        public ?int $tradeTermsId,
        public ?TradeTermsOrigin $tradeTermsOrigin,
    ) {
    }

    public function hasCreditRight(): bool
    {
        return null !== $this->limit;
    }
}
