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

namespace Thelia\Tests\Unit\Domain\Purchasing;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Thelia\Domain\Purchasing\Margin\MarginCalculator;
use Thelia\Domain\Purchasing\Margin\MarginDecimal;

final class MarginOfPriceTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string, string|null, string|null}>
     */
    public static function prices(): iterable
    {
        yield 'bought 10, sold 25' => ['25', '10.000000', '15.000000', '60.00', '2.50'];
        yield 'sold below cost' => ['8.000000', '10.000000', '-2.000000', '-25.00', '0.80'];
        yield 'free article' => ['0', '10', '-10.000000', null, '0.00'];
        yield 'cost of zero' => ['12.5', '0', '12.500000', '100.00', null];
        yield 'thirds rounded half away from zero' => ['3', '1', '2.000000', '66.67', '3.00'];
        yield 'decimals kept exact' => ['0.3', '0.1', '0.200000', '66.67', '3.00'];
        yield 'amounts past a float mantissa' => ['9999999999.999999', '1.000001', '9999999998.999998', '100.00', '9999990000.01'];
    }

    #[DataProvider('prices')]
    public function testTheMarginOfAPrice(string $price, string $cost, string $amount, ?string $markupRate, ?string $coefficient): void
    {
        $margin = MarginCalculator::ofPrice($price, $cost);

        self::assertNotNull($margin);
        self::assertSame($amount, $margin->amount);
        self::assertSame($markupRate, $margin->markupRate);
        self::assertSame($coefficient, $margin->coefficient);
    }

    public function testAnUnknownCostGivesNoMarginNeverAMarginOfZero(): void
    {
        self::assertNull(MarginCalculator::ofPrice('25', null));
        self::assertNull(MarginCalculator::ofPrice('25', ''));
    }

    public function testADecimalIsReadToTheMillionth(): void
    {
        self::assertSame(-1_500_000, MarginDecimal::toMicro('-1.5'));
        self::assertSame(1_234_567, MarginDecimal::toMicro('1.2345678'));
        self::assertSame('-0.500000', MarginDecimal::fromMicro(-500_000));

        $this->expectException(\InvalidArgumentException::class);
        MarginDecimal::toMicro('1e3');
    }
}
