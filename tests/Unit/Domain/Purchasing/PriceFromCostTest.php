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
use Thelia\Domain\Purchasing\Enum\PriceMode;
use Thelia\Domain\Purchasing\Exception\InvalidPriceTargetException;
use Thelia\Domain\Purchasing\Margin\PriceFromCost;
use Thelia\Domain\Purchasing\Margin\PriceTarget;

final class PriceFromCostTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function coefficients(): iterable
    {
        yield 'cost 10, coefficient 3' => ['10', '3', '30.000000'];
        yield 'decimal comma typed' => ['10.000000', '2,5', '25.000000'];
        yield 'rounded to the cent half up' => ['3.333333', '1.5', '5.000000'];
        yield 'no float drift' => ['0.1', '3', '0.300000'];
        yield 'free article stays free' => ['0', '2', '0.000000'];
        yield 'a cost of 25 000' => ['25000', '3', '75000.000000'];
        yield 'rounded once, not to the millionth first' => ['0.009999', '0.5', '0.000000'];
    }

    #[DataProvider('coefficients')]
    public function testThePriceOfACoefficient(string $cost, string $coefficient, string $price): void
    {
        self::assertSame($price, PriceFromCost::fromCoefficient($cost, $coefficient));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function markupRates(): iterable
    {
        yield 'cost 10, markup rate 60 %' => ['10', '60', '25.000000'];
        yield 'rate of zero is the cost' => ['10', '0', '10.000000'];
        yield 'thirds rounded to the cent' => ['10', '30', '14.290000'];
        yield 'rate of 99.99' => ['1', '99.99', '10000.000000'];
        yield 'a cost of 25 000 at 60 %' => ['25000', '60', '62500.000000'];
        yield 'a cost of a million at 99.99 %' => ['1000000', '99.99', '10000000000.000000'];
        yield 'rounded once, not to the millionth first' => ['0.004561', '8.777778', '0.000000'];
    }

    #[DataProvider('markupRates')]
    public function testThePriceOfAMarkupRate(string $cost, string $rate, string $price): void
    {
        self::assertSame($price, PriceFromCost::fromMarkupRate($cost, $rate));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedRates(): iterable
    {
        yield 'exactly 100' => ['100'];
        yield 'above 100' => ['120.5'];
        yield 'negative' => ['-5'];
        yield 'not a number' => ['abc'];
        yield 'empty' => [''];
    }

    #[DataProvider('refusedRates')]
    public function testAMarkupRateOfOneHundredPercentOrMoreIsRefused(string $rate): void
    {
        $this->expectException(InvalidPriceTargetException::class);

        PriceFromCost::fromMarkupRate('10', $rate);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedCoefficients(): iterable
    {
        yield 'zero' => ['0'];
        yield 'negative' => ['-2'];
        yield 'not a number' => ['x'];
        yield 'too large to compute' => ['9999999999999'];
    }

    #[DataProvider('refusedCoefficients')]
    public function testACoefficientThatCannotGiveAPriceIsRefused(string $coefficient): void
    {
        $this->expectException(InvalidPriceTargetException::class);

        PriceFromCost::fromCoefficient('10', $coefficient);
    }

    public function testATargetIsCheckedWhenItIsBuilt(): void
    {
        $this->expectException(InvalidPriceTargetException::class);

        new PriceTarget(PriceMode::MarkupRate, '100');
    }

    public function testATargetGivesThePriceOfACost(): void
    {
        self::assertSame('30.000000', (new PriceTarget(PriceMode::Coefficient, '3'))->priceFor('10'));
        self::assertSame('25.000000', (new PriceTarget(PriceMode::MarkupRate, '60'))->priceFor('10'));
    }

    public function testAPriceUnderTheCostIsALoss(): void
    {
        self::assertTrue(PriceFromCost::isBelowCost('9', '10'));
        self::assertTrue(PriceFromCost::isBelowCost('9.999999', '10.000000'));
        self::assertFalse(PriceFromCost::isBelowCost('10', '10.000000'));
        self::assertFalse(PriceFromCost::isBelowCost('30', '10'));
    }

    public function testAnUnknownCostIsNeverALoss(): void
    {
        self::assertFalse(PriceFromCost::isBelowCost('0', null));
        self::assertFalse(PriceFromCost::isBelowCost('0', ''));
        self::assertFalse(PriceFromCost::isBelowCost('', '10'));
    }
}
