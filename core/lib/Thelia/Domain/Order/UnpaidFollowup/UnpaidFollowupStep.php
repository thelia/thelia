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

namespace Thelia\Domain\Order\UnpaidFollowup;

/**
 * One step of the follow-up: what is done to an unpaid order once it is this many hours old.
 */
final readonly class UnpaidFollowupStep
{
    public function __construct(
        public int $delayHours,
        public UnpaidFollowupStepKind $kind,
        public ?string $messageCode = null,
    ) {
    }

    public function isCancellation(): bool
    {
        return UnpaidFollowupStepKind::CANCEL === $this->kind;
    }
}
