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

namespace Thelia\Tests\Unit\Domain\Promotion\Coupon\Type;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Thelia\Condition\ConditionEvaluator;
use Thelia\Core\Translation\Translator;
use Thelia\Domain\Promotion\Coupon\FacadeInterface;
use Thelia\Domain\Promotion\Coupon\Type\BuyXGetY;
use Thelia\Domain\Promotion\Coupon\Type\CouponAbstract;
use Thelia\Domain\Promotion\Coupon\Type\RemoveXAmount;
use Thelia\Domain\Promotion\Coupon\Type\RemoveXPercent;

/**
 * The amount of a fixed amount coupon, as the back office stores it.
 */
final class AmountCouponTraitTest extends TestCase
{
    public function testAnAmountStoredAsTextIsGrantedAsANumber(): void
    {
        $facade = $this->facade();

        $coupon = (new RemoveXAmount($facade))->set(
            $facade,
            'TWELVE',
            'Twelve and a half off',
            '',
            '',
            [CouponAbstract::AMOUNT_FIELD_NAME => '12.5'],
            true,
            false,
            false,
            true,
            -1,
            new \DateTime('+1 month'),
            [],
            [],
            false,
        );

        self::assertSame(12.5, $coupon->exec());
    }

    #[DataProvider('amountsAsAMerchantTypesThem')]
    public function testAnAmountTypedWithADecimalCommaKeepsItsCents(string $typed, string $stored): void
    {
        self::assertSame($stored, (new RemoveXAmount($this->facade()))->getEffects(self::form(['amount' => $typed]))['amount']);
        self::assertSame($stored, (new BuyXGetY($this->facade()))->getEffects(self::form([
            BuyXGetY::TRIGGER_SCOPE_FIELD => BuyXGetY::TRIGGER_SCOPE_CART,
            BuyXGetY::TRIGGER_QUANTITY_FIELD => 2,
            BuyXGetY::TARGET_MODE_FIELD => BuyXGetY::TARGET_MODE_CHEAPEST,
            BuyXGetY::OFFERED_QUANTITY_FIELD => 1,
            BuyXGetY::DISCOUNT_TYPE_FIELD => BuyXGetY::DISCOUNT_TYPE_AMOUNT,
            BuyXGetY::DISCOUNT_VALUE_FIELD => $typed,
        ]))[BuyXGetY::DISCOUNT_VALUE_FIELD].'');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function amountsAsAMerchantTypesThem(): iterable
    {
        yield 'a point' => ['5.5', '5.5'];
        yield 'a comma' => ['5,5', '5.5'];
        yield 'a space between the thousands' => ['1 250,75', '1250.75'];
        yield 'a no-break space between the thousands' => ["1\u{202F}250,75", '1250.75'];
    }

    public function testAPercentageTypedWithADecimalCommaKeepsItsDecimals(): void
    {
        self::assertSame('5.5', (new RemoveXPercent($this->facade()))->getEffects(self::form(['percentage' => '5,5']))['percentage']);
    }

    #[DataProvider('textsThatAreNoAmount')]
    public function testATextThatIsNoAmountIsRefused(string $type, string $field, string $typed): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('is invalid');

        (new $type($this->facade()))->getEffects(self::form([$field => $typed]));
    }

    /**
     * @return iterable<string, array{class-string<CouponAbstract>, string, string}>
     */
    public static function textsThatAreNoAmount(): iterable
    {
        yield 'a word as an amount' => [RemoveXAmount::class, 'amount', 'abc'];
        yield 'two separators in an amount' => [RemoveXAmount::class, 'amount', '1.250,75'];
        yield 'a number followed by a word as a percentage' => [RemoveXPercent::class, 'percentage', '10abc'];
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return array<string, string>
     */
    private static function form(array $fields): array
    {
        return [CouponAbstract::COUPON_DATASET_NAME => json_encode($fields, \JSON_THROW_ON_ERROR)];
    }

    private function facade(): FacadeInterface
    {
        $translator = $this->createStub(Translator::class);
        $translator->method('trans')->willReturnArgument(0);
        $facade = $this->createStub(FacadeInterface::class);
        $facade->method('getTranslator')->willReturn($translator);
        $facade->method('getConditionEvaluator')->willReturn(new ConditionEvaluator());
        $facade->method('getCartTotalTaxPrice')->willReturn(100.0);

        return $facade;
    }
}
