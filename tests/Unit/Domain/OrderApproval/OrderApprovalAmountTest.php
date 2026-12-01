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

namespace Thelia\Tests\Unit\Domain\OrderApproval;

use PHPUnit\Framework\TestCase;
use Thelia\Domain\OrderApproval\Service\OrderApprovalAmount;
use Thelia\Domain\OrderApproval\Service\OrderApprovalText;

/**
 * Frozen amounts are added and compared in millionths, gaps may be negative; what a person writes
 * on a request is stored as plain text.
 */
final class OrderApprovalAmountTest extends TestCase
{
    public function testAmountsAreAddedSubtractedAndMultipliedWithoutDrift(): void
    {
        self::assertSame('0.300000', OrderApprovalAmount::add('0.100000', '0.200000'));
        self::assertSame('-12.500000', OrderApprovalAmount::subtract('87.5', '100'));
        self::assertSame('20.000001', OrderApprovalAmount::multiply('6.666667', 3.0));
        self::assertSame('1234.560000', OrderApprovalAmount::normalize('1234.56'));
        self::assertSame(OrderApprovalAmount::ZERO, OrderApprovalAmount::normalize(null));
        self::assertSame('-1.500000', OrderApprovalAmount::normalize('-1.5'));
        self::assertSame('-0.500000', OrderApprovalAmount::add('-1.5', '1'));
        self::assertTrue(OrderApprovalAmount::isZero('-0.000000'));
        self::assertFalse(OrderApprovalAmount::isZero('-0.000001'));
    }

    public function testTextIsStoredWithoutMarkupTrimmedAndBounded(): void
    {
        self::assertSame('Over budget', OrderApprovalText::clean('  <p>Over <b>budget</b></p> '));
        self::assertNull(OrderApprovalText::clean(' <br> '));
        self::assertNull(OrderApprovalText::clean(null));
        self::assertSame(OrderApprovalText::MAX_LENGTH, mb_strlen((string) OrderApprovalText::clean(str_repeat('é', OrderApprovalText::MAX_LENGTH + 10))));
    }
}
