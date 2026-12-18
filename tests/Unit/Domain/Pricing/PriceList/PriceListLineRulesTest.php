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

namespace Thelia\Tests\Unit\Domain\Pricing\PriceList;

use PHPUnit\Framework\TestCase;
use Thelia\Domain\Pricing\PriceList\PriceListLineRules;

final class PriceListLineRulesTest extends TestCase
{
    public function testADecimalIsRewrittenWithSixDecimals(): void
    {
        $rules = new PriceListLineRules();

        self::assertSame('9.500000', $rules->decimal('9,5'));
        self::assertSame('9.000000', $rules->decimal(' 9 '));
        self::assertNull($rules->decimal('-1'));
        self::assertNull($rules->decimal('1e3'));
        self::assertNull($rules->decimal('1.1234567'));
    }

    public function testADiscountIsMoreThanZeroAndAtMostOneHundred(): void
    {
        $rules = new PriceListLineRules();

        self::assertSame('100.000000', $rules->discount('100'));
        self::assertSame('0.500000', $rules->discount('0.5'));
        self::assertNull($rules->discount('0'));
        self::assertNull($rules->discount('100.000001'));
    }

    public function testAMinimumQuantityIsAWholeNumberOfOneOrMore(): void
    {
        $rules = new PriceListLineRules();

        self::assertTrue($rules->isMinimumQuantity('1'));
        self::assertFalse($rules->isMinimumQuantity('0'));
        self::assertFalse($rules->isMinimumQuantity('-2'));
        self::assertFalse($rules->isMinimumQuantity('1.5'));
    }
}
