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
 * What applying a step to an order came to.
 */
enum UnpaidFollowupOutcome: string
{
    case REMINDED = 'reminded';
    case CANCELLED = 'cancelled';
    /** Paid, cancelled or followed up by someone else between the reading and its turn. */
    case SKIPPED = 'skipped';
    /** The e-mail did not leave or the cancellation was refused: tried again on the next run. */
    case FAILED = 'failed';
}
