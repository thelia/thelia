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
use Thelia\Domain\Credit\Service\CreditAmount;

final class CreditAmountTest extends TestCase
{
    public function testAmountsAreSubtractedWithoutAFloat(): void
    {
        self::assertSame('0.100000', CreditAmount::subtract('0.3', '0.2'));
        self::assertSame('-800.000000', CreditAmount::subtract('1200', '2000'));
        self::assertSame('1234567890.123456', CreditAmount::add('1234567890', '0.123456'));
    }

    public function testAnAmountIsRoundedHalfAwayFromZeroToTheDecimalsOfTheCurrency(): void
    {
        self::assertSame('3695.350000', CreditAmount::round('3695.345', 2));
        self::assertSame('3695.340000', CreditAmount::round('3695.344999', 2));
        self::assertSame('-0.010000', CreditAmount::round('-0.005', 2));
        self::assertSame('11.000000', CreditAmount::round('10.5', 0));
        self::assertSame('10.555556', CreditAmount::round('10.555556', 6));
    }

    public function testAmountsAreComparedByValueWhateverTheirWriting(): void
    {
        self::assertSame(0, CreditAmount::compare('10', '10.000000'));
        self::assertSame(-1, CreditAmount::compare('9.999999', '10'));
        self::assertSame(1, CreditAmount::compare('10.000001', '10'));
        self::assertSame(-1, CreditAmount::compare('-1', '0'));
    }

    #[DataProvider('invalidAmounts')]
    public function testAnythingButADecimalIsRefused(string $amount): void
    {
        self::assertFalse(CreditAmount::isValid($amount));

        $this->expectException(\InvalidArgumentException::class);
        CreditAmount::normalize($amount);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidAmounts(): iterable
    {
        yield 'empty' => [''];
        yield 'text' => ['ten'];
        yield 'exponent' => ['1e3'];
        yield 'too many decimals' => ['1.0000001'];
        yield 'too many digits' => ['12345678901'];
        yield 'comma' => ['1,5'];
    }
}
