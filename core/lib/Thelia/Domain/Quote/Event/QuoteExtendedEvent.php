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

namespace Thelia\Domain\Quote\Event;

use Thelia\Model\Quote;

/**
 * The shop pushed the validity of the quote back.
 */
final class QuoteExtendedEvent extends QuoteEvent
{
    public function __construct(
        Quote $quote,
        int $revisionNumber,
        private readonly bool $wasExpired = false,
    ) {
        parent::__construct($quote, $revisionNumber);
    }

    /**
     * Whether the validity was over: the quote waits for the buyer again.
     */
    public function wasExpired(): bool
    {
        return $this->wasExpired;
    }
}
