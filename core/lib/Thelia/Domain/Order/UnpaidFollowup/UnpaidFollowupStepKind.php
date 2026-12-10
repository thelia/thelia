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
 * What a step of the unpaid order follow-up does once its delay has passed.
 */
enum UnpaidFollowupStepKind: string
{
    /** E-mails the customer a reminder, with the link back to the payment of the order. */
    case REMINDER = 'reminder';

    /** Cancels the order through the status flow, which gives its stock back. */
    case CANCEL = 'cancel';
}
