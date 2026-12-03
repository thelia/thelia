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

namespace Thelia\Tests\Unit\Domain\Promotion;

use PHPUnit\Framework\TestCase;
use Thelia\Domain\Promotion\Coupon\Service\DiscountProration;

/**
 * The stored cart discount is the authoritative figure: what the promotions
 * price is scaled onto it, and whatever rounding leaves over lands on the last
 * line, so the listed amounts always add up to the stored discount to the cent.
 */
final class DiscountProrationTest extends TestCase
{
    public function testAmountsMatchingTheTargetAreKeptAsTheyAre(): void
    {
        self::assertSame([5.0, 3.0], DiscountProration::prorate([5.0, 3.0], 8.0));
    }

    public function testAmountsAreScaledOntoTheTarget(): void
    {
        self::assertSame([2.5, 1.5], DiscountProration::prorate([5.0, 3.0], 4.0));
    }

    public function testTheRoundingRemainderLandsOnTheLastLine(): void
    {
        $prorated = DiscountProration::prorate([5.0, 5.0, 5.0], 10.0);

        self::assertSame([3.33, 3.33, 3.34], $prorated);
        self::assertSame(10.0, round(array_sum($prorated), 2));
    }

    /**
     * A stored discount of 1.067 is distributed as 1.07: 40/50 of it is 0.856,
     * hence 0.86, and the last line takes the remaining 0.21.
     */
    public function testASubCentTargetIsRoundedToTheCentBeforeBeingDistributed(): void
    {
        $prorated = DiscountProration::prorate([40.0, 10.0], 1.067);

        self::assertSame([0.86, 0.21], $prorated);
        self::assertSame(1.07, round(array_sum($prorated), 2));
    }

    /**
     * Four shares of half a cent each round up to a cent: the first two use up
     * the two cents stored, and the others get nothing rather than a negative
     * amount on the last line.
     */
    public function testNoLineGoesNegativeWhenRoundingUpWouldOvershootTheTarget(): void
    {
        self::assertSame([0.01, 0.01, 0.0, 0.0], DiscountProration::prorate([1.0, 1.0, 1.0, 1.0], 0.02));
    }

    /**
     * Three shares of a cent and a half round up to two cents: the third one is cut
     * down to the cent the first two left, and the last line gets nothing.
     */
    public function testALineIsCutDownToWhatTheLinesBeforeItLeft(): void
    {
        self::assertSame([0.02, 0.02, 0.01, 0.0], DiscountProration::prorate([3.0, 3.0, 3.0, 1.0], 0.05));
    }

    public function testASingleAmountBecomesTheTargetItself(): void
    {
        self::assertSame([3.0], DiscountProration::prorate([5.0], 3.0));
    }

    public function testAZeroTargetDistributesNothing(): void
    {
        self::assertSame([], DiscountProration::prorate([5.0, 3.0], 0.0));
    }

    public function testANegativeTargetDistributesNothing(): void
    {
        self::assertSame([], DiscountProration::prorate([5.0], -1.0));
    }

    public function testNoAmountsToDistributeOverYieldsNothing(): void
    {
        self::assertSame([], DiscountProration::prorate([], 5.0));
        self::assertSame([], DiscountProration::prorate([0.0, 0.0], 5.0));
    }

    public function testTheFactorIsTheScaleBetweenPricedAndStored(): void
    {
        self::assertSame(0.5, DiscountProration::factor([5.0, 3.0], 4.0));
    }

    public function testTheFactorScalesOntoTheTargetRoundedToTheCent(): void
    {
        // 4.567 is stored as 4.57, and 4.57 over the 8.0 priced is 0.57125.
        self::assertSame(0.57125, DiscountProration::factor([6.0, 2.0], 4.567));
    }

    public function testTheFactorIsZeroWhenThereIsNothingToScale(): void
    {
        self::assertSame(0.0, DiscountProration::factor([], 4.0));
        self::assertSame(0.0, DiscountProration::factor([5.0], 0.0));
    }

    public function testATargetComputedAtHalfACentIsRoundedUp(): void
    {
        // 0.75 x 0.7 is 0.52499999… as a float: PHP 8.4 rounds it to 0.52, the cent is 0.53.
        self::assertSame([0.53], DiscountProration::prorate([1.0], 0.75 * 0.7));
        self::assertSame(0.265, DiscountProration::factor([1.0, 1.0], 0.75 * 0.7));
    }

    public function testAShareComputedAtHalfACentIsRoundedUp(): void
    {
        // The first line is 0.75 x 0.7 = 0.52499999… of the 0.7 stored: 0.53, and 0.17 is left for the last.
        self::assertSame([0.53, 0.17], DiscountProration::prorate([0.75, 0.25], 0.7));
    }

    public function testAmountsWithSevenDecimalsJustBelowHalfACentAreRoundedUp(): void
    {
        // 0.333333 x 0.015 is 0.004999995, 0.0000005 below half a cent: stored at six decimals it is 0.005, the cent is 0.01.
        self::assertSame([0.01], DiscountProration::prorate([1.0], 0.333333 * 0.015));
        // The first line is 0.333333 x (0.03 / 2) of the 0.03 stored: 0.01, and 0.02 is left for the last.
        self::assertSame([0.01, 0.02], DiscountProration::prorate([0.333333, 1.666667], 0.03));
    }
}
