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

namespace Thelia\Domain\OrderApproval;

use Thelia\Model\ConfigQuery;

/**
 * The three settings of the order approval, read from the configuration of the shop.
 */
final readonly class OrderApprovalSettings
{
    public const string EXPIRY_DAYS = 'order_approval_expiry_days';
    public const string REMINDER_HOURS = 'order_approval_reminder_hours';
    public const string SELF_APPROVAL = 'order_approval_self_approval';

    private const int DEFAULT_EXPIRY_DAYS = 7;
    private const int DEFAULT_REMINDER_HOURS = 24;

    /**
     * Days a pending request waits for a decision; 7 when the setting is not a whole number above zero.
     */
    public function expiryDays(): int
    {
        $days = ConfigQuery::read(self::EXPIRY_DAYS, (string) self::DEFAULT_EXPIRY_DAYS);

        return is_numeric($days) && (int) $days > 0 ? (int) $days : self::DEFAULT_EXPIRY_DAYS;
    }

    /**
     * Hours before the expiry at which the approvers are reminded; 0 for no reminder.
     */
    public function reminderHours(): int
    {
        $hours = ConfigQuery::read(self::REMINDER_HOURS, (string) self::DEFAULT_REMINDER_HOURS);

        return is_numeric($hours) && (int) $hours >= 0 ? (int) $hours : self::DEFAULT_REMINDER_HOURS;
    }

    /**
     * Whether a buyer who may approve orders may approve their own. Off unless the merchant says so.
     */
    public function selfApprovalAllowed(): bool
    {
        return 1 === (int) ConfigQuery::read(self::SELF_APPROVAL, '0');
    }
}
