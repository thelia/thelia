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

namespace Thelia\Tests\Unit\Domain\DataTransfer\Export\Type;

use PHPUnit\Framework\TestCase;
use Thelia\Domain\DataTransfer\Export\Type\AbstractSalesReportExport;

final class AbstractSalesReportExportTest extends TestCase
{
    public function testAnAmountComputedAtHalfACentIsStatedRoundedUp(): void
    {
        // 0.75 x 0.7 is 0.52499999… as a float: PHP 8.4 rounds it to 0.52, the cent is 0.53.
        self::assertSame(0.53, self::amount(0.75 * 0.7));
        self::assertSame(0.0, self::amount(-0.0));
    }

    public function testAnAmountWithSevenDecimalsJustBelowHalfACentIsStatedRoundedUp(): void
    {
        // 0.333333 x 0.015 is 0.004999995, 0.0000005 below half a cent: stored at six decimals it is 0.005, the cent is 0.01.
        self::assertSame(0.01, self::amount(0.333333 * 0.015));
    }

    private static function amount(float $amount): float
    {
        return (new \ReflectionMethod(AbstractSalesReportExport::class, 'amount'))->invoke(null, $amount);
    }
}
