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
 * The follow-up schedule stored in the settings of the shop cannot be read; the message says
 * which rule it breaks, in words a merchant can act on.
 */
final class InvalidUnpaidFollowupScheduleException extends \InvalidArgumentException
{
}
