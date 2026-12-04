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

namespace Thelia\Tests\Unit\Domain\Credit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Thelia\Domain\TradeTerms\PaymentDelayStart;

final class PaymentDelayStartTest extends TestCase
{
    #[DataProvider('dueDates')]
    public function testTheDueDateFollowsThePointTheDelayStartsFrom(PaymentDelayStart $start, string $invoiceDate, int $delayDays, string $expected): void
    {
        self::assertSame($expected, $start->dueDate(new \DateTimeImmutable($invoiceDate.' 15:30:00'), $delayDays)->format('Y-m-d H:i:s'));
    }

    /**
     * @return iterable<string, array{PaymentDelayStart, string, int, string}>
     */
    public static function dueDates(): iterable
    {
        yield 'invoice date plus the delay' => [PaymentDelayStart::InvoiceDate, '2026-01-15', 30, '2026-02-14 00:00:00'];
        yield 'no delay is due the day of the invoice' => [PaymentDelayStart::InvoiceDate, '2026-01-15', 0, '2026-01-15 00:00:00'];
        yield 'end of the month the delay falls in' => [PaymentDelayStart::EndOfMonth, '2026-01-15', 30, '2026-02-28 00:00:00'];
        yield 'the delay stays in the month' => [PaymentDelayStart::EndOfMonth, '2026-01-02', 10, '2026-01-31 00:00:00'];
        yield 'a leap year ends February on the 29th' => [PaymentDelayStart::EndOfMonth, '2028-01-15', 30, '2028-02-29 00:00:00'];
        yield 'across the year' => [PaymentDelayStart::EndOfMonth, '2026-12-20', 45, '2027-02-28 00:00:00'];
    }
}
