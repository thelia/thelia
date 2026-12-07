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

namespace Thelia\Tests\Unit\Domain\Catalog\Quantity;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Thelia\Domain\Catalog\Quantity\InvalidQuantityRuleException;
use Thelia\Domain\Catalog\Quantity\PackagingCode;
use Thelia\Domain\Catalog\Quantity\QuantityAdjustment;
use Thelia\Domain\Catalog\Quantity\QuantityConstraints;
use Thelia\Domain\Catalog\Quantity\QuantityPolicy;
use Thelia\Domain\Catalog\Quantity\QuantityRefusedException;
use Thelia\Domain\Catalog\Quantity\QuantityRule;
use Thelia\Domain\Catalog\Quantity\QuantityRuleMode;

final class QuantityMaximumAndRoundingTest extends TestCase
{
    private QuantityPolicy $policy;

    protected function setUp(): void
    {
        $this->policy = new QuantityPolicy();
    }

    /**
     * @return iterable<string, array{QuantityRule, float, ?float}>
     */
    public static function roundedUpQuantities(): iterable
    {
        yield 'below the minimum alone' => [new QuantityRule(minQuantity: 12), 3.0, 12.0];
        yield 'between two steps' => [new QuantityRule(step: 6), 15.0, 18.0];
        yield 'below the minimum and off the step' => [new QuantityRule(minQuantity: 12, step: 6), 3.0, 12.0];
        yield 'between two steps above the minimum' => [new QuantityRule(minQuantity: 12, step: 6), 15.0, 18.0];
        yield 'already conforming' => [new QuantityRule(minQuantity: 12, step: 6), 18.0, 18.0];
        yield 'a minimum that is no multiple of the step' => [new QuantityRule(minQuantity: 7, step: 6), 8.0, 12.0];
        yield 'quarters of a measure' => [new QuantityRule(minQuantity: 1, step: 0.25, decimals: 2), 1.3, 1.5];
        yield 'more decimals than sold' => [new QuantityRule(step: 0.25, decimals: 2), 1.251, 1.5];
        yield 'a half of a piece' => [new QuantityRule(), 1.5, 2.0];
        yield 'above the maximum' => [new QuantityRule(step: 6, maxQuantity: 24), 25.0, null];
        yield 'the next step above the maximum' => [new QuantityRule(step: 6, maxQuantity: 20), 19.0, null];
        yield 'up to the maximum' => [new QuantityRule(step: 6, maxQuantity: 24), 19.0, 24.0];
        yield 'no rule at all' => [new QuantityRule(), 3.0, 3.0];
    }

    #[DataProvider('roundedUpQuantities')]
    public function testRoundingUpGivesTheNextQuantitySoldOrNoneAboveTheMaximum(QuantityRule $rule, float $requested, ?float $expected): void
    {
        $decision = $this->policy->roundUp($requested, $rule);

        if (null === $expected) {
            self::assertNull($decision->quantity);
            self::assertSame(QuantityAdjustment::AboveMaximum, $decision->adjustment);

            return;
        }

        self::assertEqualsWithDelta($expected, $decision->quantity, 0.0000001);
    }

    public function testAQuantityAboveTheMaximumIsRefusedWithTheLargestOne(): void
    {
        $rule = new QuantityRule(maxQuantity: 100);

        try {
            $this->policy->assertAcceptable(120.0, $rule);
            self::fail('A quantity above the maximum is refused.');
        } catch (QuantityRefusedException $refusal) {
            self::assertSame(QuantityAdjustment::AboveMaximum, $refusal->decision->adjustment);
            self::assertSame('The largest quantity you can order is 100.', $refusal->getMessage());
            self::assertNull($refusal->decision->suggested);
        }

        self::assertEqualsWithDelta(100.0, $this->policy->assertAcceptable(100.0, $rule), 0.0000001);
    }

    public function testTheLargestQuantityIsTheLastStepUnderTheMaximum(): void
    {
        $rule = new QuantityRule(minQuantity: 12, step: 12, maxQuantity: 100);

        self::assertEqualsWithDelta(96.0, $rule->largestQuantity(), 0.0000001);

        $decision = $this->policy->normalize(150.0, $rule);
        self::assertEqualsWithDelta(96.0, $decision->quantity, 0.0000001);
        self::assertSame(QuantityAdjustment::AboveMaximum, $decision->adjustment);
        self::assertSame('The quantity was brought down to 96, the largest you can order.', $decision->message());
    }

    public function testAMaximumBelowTheSmallestQuantityIsNoRule(): void
    {
        $this->expectException(InvalidQuantityRuleException::class);

        new QuantityRule(minQuantity: 12, step: 12, maxQuantity: 10);
    }

    public function testARefusalSuggestsTheNextQuantitySold(): void
    {
        try {
            $this->policy->decide(15.0, new QuantityRule(minQuantity: 12, step: 6), QuantityRuleMode::Refuse);
            self::fail('Fifteen is not sold by six.');
        } catch (QuantityRefusedException $refusal) {
            self::assertSame(QuantityAdjustment::OffStep, $refusal->decision->adjustment);
            self::assertEqualsWithDelta(18.0, $refusal->decision->suggested, 0.0000001);
        }
    }

    public function testTheRoundUpModeRaisesTheQuantityAndSaysSo(): void
    {
        $decision = $this->policy->decide(15.0, new QuantityRule(minQuantity: 12, step: 6), QuantityRuleMode::RoundUp);

        self::assertEqualsWithDelta(18.0, $decision->quantity, 0.0000001);
        self::assertTrue($decision->roundedUp);
        self::assertSame('The quantity was raised to 18.', $decision->message());
    }

    public function testTheRoundUpModeLeavesAConformingQuantityAlone(): void
    {
        $decision = $this->policy->decide(18.0, new QuantityRule(minQuantity: 12, step: 6), QuantityRuleMode::RoundUp);

        self::assertFalse($decision->roundedUp);
        self::assertFalse($decision->isAdjusted());
        self::assertSame('', $decision->message());
    }

    public function testTheRoundUpModeStillRefusesAboveTheMaximum(): void
    {
        $this->expectException(QuantityRefusedException::class);

        $this->policy->decide(120.0, new QuantityRule(maxQuantity: 100), QuantityRuleMode::RoundUp);
    }

    public function testTheRoundUpModeLowersALineToTheStepBelowWhenTheBuyerTakesSomeOff(): void
    {
        $rule = new QuantityRule(minQuantity: 6, step: 6);

        $lowered = $this->policy->decide(11.0, $rule, QuantityRuleMode::RoundUp, 12.0);
        self::assertSame(6.0, $lowered->quantity);
        self::assertFalse($lowered->roundedUp);

        self::assertSame(18.0, $this->policy->decide(13.0, $rule, QuantityRuleMode::RoundUp, 12.0)->quantity);
    }

    public function testTheRoundUpModeRefusesToTakeALineBelowItsMinimum(): void
    {
        $this->expectException(QuantityRefusedException::class);

        $this->policy->decide(5.0, new QuantityRule(minQuantity: 6, step: 6), QuantityRuleMode::RoundUp, 6.0);
    }

    public function testAnUnknownModeIsTheRefusal(): void
    {
        self::assertSame(QuantityRuleMode::Refuse, QuantityRuleMode::fromConfig('round'));
        self::assertSame(QuantityRuleMode::Refuse, QuantityRuleMode::fromConfig(null));
        self::assertSame(QuantityRuleMode::Refuse, QuantityRuleMode::fromConfig('0'));
        self::assertSame(QuantityRuleMode::RoundUp, QuantityRuleMode::fromConfig(' round_up '));
    }

    public function testConstraintsFallBackFieldByField(): void
    {
        $customer = new QuantityConstraints(minQuantity: 100.0);
        $combination = new QuantityConstraints(step: 6.0);
        $product = new QuantityConstraints(minQuantity: 12.0, step: 12.0, maxQuantity: 600.0, packagingQuantity: 12.0, packagingCode: PackagingCode::CARTON);

        $merged = $customer->over($combination->over($product));

        self::assertSame(100.0, $merged->minQuantity);
        self::assertSame(6.0, $merged->step);
        self::assertSame(600.0, $merged->maxQuantity);
        self::assertSame(12.0, $merged->packagingQuantity);
        self::assertSame(PackagingCode::CARTON, $merged->packagingCode);
    }

    public function testEmptyConstraintsGiveTheRuleOfBefore(): void
    {
        $rule = (new QuantityRule(decimals: 2))->withConstraints(new QuantityConstraints());

        self::assertSame(1.0, $rule->minQuantity);
        self::assertSame(1.0, $rule->step);
        self::assertNull($rule->maxQuantity);
        self::assertNull($rule->packagingQuantity);
        self::assertSame(2, $rule->decimals);
        self::assertTrue((new QuantityConstraints())->isEmpty());
    }

    public function testAPackagingWithMoreDecimalsThanSoldIsNoRule(): void
    {
        $this->expectException(InvalidQuantityRuleException::class);

        new QuantityRule(packagingQuantity: 1.5);
    }
}
