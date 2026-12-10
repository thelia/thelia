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
 * An unpaid order and the step it is due.
 */
final readonly class DueUnpaidFollowup
{
    public function __construct(
        public int $orderId,
        public UnpaidFollowupStep $step,
    ) {
    }
}
