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

namespace Thelia\Tests\Unit\Domain\Pricing;

use PHPUnit\Framework\TestCase;
use Thelia\Domain\Pricing\SettledPrice;

final class SettledPriceTest extends TestCase
{
    public function testTheTaxedSavingComputedAtHalfACentIsRoundedUp(): void
    {
        // 0.7 taxed at 0.75 is 0.75 x 0.7 = 0.52499999… as a float: PHP 8.4 rounds it to 0.52, the cent is 0.53.
        $price = new SettledPrice(0.7, 0.0, true, true, false);

        self::assertSame(0.53, $price->taxedSaving(static fn (float $untaxed): float => $untaxed * 0.75));
    }

    public function testTheTaxedSavingWithSevenDecimalsJustBelowHalfACentIsRoundedUp(): void
    {
        // 0.333333 taxed at 0.015 is 0.004999995, 0.0000005 below half a cent: stored at six decimals it is 0.005, the cent is 0.01.
        $price = new SettledPrice(0.333333, 0.0, true, true, false);

        self::assertSame(0.01, $price->taxedSaving(static fn (float $untaxed): float => $untaxed * 0.015));
    }
}
