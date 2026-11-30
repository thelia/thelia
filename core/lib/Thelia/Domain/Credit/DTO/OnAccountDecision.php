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

use Thelia\Domain\TradeTerms\PaymentDelayStart;

/**
 * What the shop answers a customer who wants to pay an amount on account.
 *
 * Meant for the front: it carries no amount, no limit and no outstanding, so that nobody can
 * deduce the limit from the refusals. The payment delay is the one of the trade terms, for
 * the reminder shown at checkout; it is null when the customer has no terms.
 */
final readonly class OnAccountDecision
{
    public function __construct(
        public OnAccountStatus $status,
        public ?int $paymentDelayDays = null,
        public ?PaymentDelayStart $paymentDelayStart = null,
    ) {
    }

    public function isAvailable(): bool
    {
        return OnAccountStatus::Available === $this->status;
    }
}
