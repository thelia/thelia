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
 * How many orders are due a step now, all of them: a run only follows up some of them.
 */
final readonly class UnpaidFollowupForecast
{
    public function __construct(
        public int $reminders = 0,
        public int $cancellations = 0,
    ) {
    }

    public function total(): int
    {
        return $this->reminders + $this->cancellations;
    }

    public function runsNeeded(int $ordersPerRun = UnpaidOrderFollowup::ORDERS_PER_RUN): int
    {
        return (int) ceil($this->total() / $ordersPerRun);
    }
}
