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

namespace Thelia\Tests\Unit\Api\Resource;

use PHPUnit\Framework\TestCase;
use Thelia\Api\Resource\Cart;
use Thelia\Api\Resource\Order;

/**
 * The postage and the taxes an API resource exposes are rounded to the cent the way the cart and
 * the order models round them: 0.7 kg at 0.75 is 0.52499999999999991, and PHP 8.4's round() would
 * answer 0.52 where the model charges 0.53.
 */
final class MoneyGetterRoundingTest extends TestCase
{
    public function testACartPostageComputedFromAMeasureIsRoundedHalfUp(): void
    {
        self::assertSame(0.53, (new Cart())->setPostage(0.75 * 0.7)->getPostage());
    }

    public function testACartPostageTaxComputedFromAMeasureIsRoundedHalfUp(): void
    {
        self::assertSame(0.53, (new Cart())->setPostageTax(0.75 * 0.7)->getPostageTax());
    }

    public function testTheTaxesOfACartComputedFromAMeasureAreRoundedHalfUp(): void
    {
        $cart = new Cart();
        $cart->taxes = 0.75 * 0.7;

        self::assertSame(0.53, $cart->getTaxes());
    }

    public function testAnOrderPostageComputedFromAMeasureIsRoundedHalfUp(): void
    {
        self::assertSame(0.53, (new Order())->setPostage(0.75 * 0.7)->getPostage());
    }

    public function testAnOrderPostageTaxComputedFromAMeasureIsRoundedHalfUp(): void
    {
        self::assertSame(0.53, (new Order())->setPostageTax(0.75 * 0.7)->getPostageTax());
    }

    public function testAnAmountWithSevenDecimalsJustBelowHalfACentIsRoundedUp(): void
    {
        // 0.333333 x 0.015 is 0.004999995, 0.0000005 below half a cent: stored at six decimals it is 0.005, the cent is 0.01.
        $amount = 0.333333 * 0.015;
        $cart = new Cart();
        $cart->taxes = $amount;

        self::assertSame(0.01, (new Cart())->setPostage($amount)->getPostage());
        self::assertSame(0.01, (new Cart())->setPostageTax($amount)->getPostageTax());
        self::assertSame(0.01, $cart->getTaxes());
        self::assertSame(0.01, (new Order())->setPostage($amount)->getPostage());
        self::assertSame(0.01, (new Order())->setPostageTax($amount)->getPostageTax());
    }
}
