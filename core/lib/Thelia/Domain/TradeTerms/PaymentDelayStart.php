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

namespace Thelia\Domain\TradeTerms;

/**
 * Where the payment delay of a set of trade terms starts counting from.
 */
enum PaymentDelayStart: string
{
    /** The due date is the invoice date plus the delay. */
    case InvoiceDate = 'invoice_date';

    /** The due date is the end of the month the invoice date plus the delay falls in. */
    case EndOfMonth = 'end_of_month';

    public function dueDate(\DateTimeInterface $invoiceDate, int $delayDays): \DateTimeImmutable
    {
        $due = \DateTimeImmutable::createFromInterface($invoiceDate)->setTime(0, 0)->modify(\sprintf('%+d days', $delayDays));

        return self::EndOfMonth === $this ? $due->modify('last day of this month') : $due;
    }
}
