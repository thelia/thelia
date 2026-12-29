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

namespace Thelia\Tests\Integration\Domain\Promotion;

use PHPUnit\Framework\Attributes\DataProvider;
use Thelia\Condition\ConditionCollection;
use Thelia\Condition\ConditionFactory;
use Thelia\Condition\Operators;
use Thelia\Model\Currency;

/**
 * The amount of a promotion is typed in the default currency: a cart in another currency gets it
 * at the rate its prices follow.
 */
final class AmountCouponCurrencyTest extends ActionIntegrationPromotionTestCase
{
    /**
     * @return iterable<string, array{float}>
     */
    public static function rates(): iterable
    {
        yield 'the default currency' => [1.0];
        yield 'another currency' => [2.0];
    }

    #[DataProvider('rates')]
    public function testAnAmountOffTheCartFollowsTheRate(float $rate): void
    {
        self::assertSame(5.0 * $rate, $this->discountOfTwoUnits($rate, 'thelia.coupon.type.remove_x_amount', static fn (int $productId): array => ['amount' => 5.0]));
    }

    #[DataProvider('rates')]
    public function testAnAmountOffEveryUnitOfAProductFollowsTheRate(float $rate): void
    {
        self::assertSame(6.0 * $rate, $this->discountOfTwoUnits($rate, 'thelia.coupon.type.remove_amount_on_products', static fn (int $productId): array => ['amount' => 3.0, 'products' => [$productId]]));
    }

    #[DataProvider('rates')]
    public function testAnAmountOffAnOfferedUnitFollowsTheRate(float $rate): void
    {
        self::assertSame(4.0 * $rate, $this->discountOfTwoUnits($rate, 'thelia.coupon.type.buy_x_get_y', static fn (int $productId): array => [
            'trigger_scope' => 'cart',
            'trigger_ids' => [],
            'trigger_quantity' => 2,
            'target_mode' => 'cheapest',
            'target_product_id' => null,
            'offered_quantity' => 1,
            'discount_type' => 'amount',
            'discount_value' => 4.0,
        ]));
    }

    /**
     * @param callable(int): array<string, mixed> $effects
     */
    private function discountOfTwoUnits(float $rate, string $type, callable $effects): float
    {
        $currency = 1.0 === $rate ? Currency::getDefaultCurrency() : $this->factory->currency(['code' => 'ZZD', 'symbol' => 'Z', 'rate' => $rate]);
        $this->session()->setCurrency($currency);
        $product = $this->product(['basePrice' => 100.0]);
        $conditions = new ConditionCollection();
        $conditions[] = $this->getService(ConditionFactory::class)->build('thelia.condition.match_for_x_articles', ['quantity' => Operators::SUPERIOR_OR_EQUAL], ['quantity' => 1]);
        $this->automaticPromotion($type, $effects((int) $product->getId()), $this->getService(ConditionFactory::class)->serializeConditionCollection($conditions));

        try {
            $cart = $this->newEmptyCart();
            $line = $this->addItem($cart, $product, 2);
            self::assertSame(100.0 * $rate, (float) $line->getPrice(), 'The line is priced in the currency of the cart.');

            return (float) $this->session()->getSessionCart($this->dispatcher)->getDiscount();
        } finally {
            $this->session()->setCurrency(Currency::getDefaultCurrency());
        }
    }
}
