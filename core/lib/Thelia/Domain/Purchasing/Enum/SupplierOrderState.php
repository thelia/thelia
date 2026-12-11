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

namespace Thelia\Domain\Purchasing\Enum;

/**
 * Where a supplier order stands. Only SupplierOrderService and SupplierOrderReceiver move an
 * order from one state to another, through canMoveTo().
 */
enum SupplierOrderState: string
{
    /** Being prepared: nothing was sent to the supplier. */
    case Draft = 'draft';

    /** Sent to the supplier, nothing received yet. */
    case Sent = 'sent';

    /** Some of it was received, the rest is still expected. */
    case PartiallyReceived = 'partially_received';

    /** Everything ordered, or confirmed, was received. */
    case Received = 'received';

    /** Partially received, and what was left was given up. */
    case Closed = 'closed';

    /** Given up before anything was received. */
    case Cancelled = 'cancelled';

    /**
     * The moves back (to Sent, to PartiallyReceived) only follow the cancellation of a reception.
     */
    public function canMoveTo(self $to): bool
    {
        return match ($this) {
            self::Draft => \in_array($to, [self::Sent, self::Cancelled], true),
            self::Sent => \in_array($to, [self::Cancelled, self::PartiallyReceived, self::Received], true),
            self::PartiallyReceived => \in_array($to, [self::Received, self::Closed, self::Sent], true),
            // An order received in one go goes back to Sent when that reception is cancelled.
            self::Received => \in_array($to, [self::PartiallyReceived, self::Sent], true),
            self::Closed, self::Cancelled => false,
        };
    }

    /** Still expected to change: lines may be added, received, or the order sent. */
    public function isOpen(): bool
    {
        return \in_array($this, [self::Draft, self::Sent, self::PartiallyReceived], true);
    }

    /** Sent to the supplier and still waiting for goods. */
    public function isAwaitingGoods(): bool
    {
        return \in_array($this, [self::Sent, self::PartiallyReceived], true);
    }
}
