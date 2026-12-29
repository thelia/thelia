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
use Thelia\Api\Resource\SaleUnitProductPrice;

final class SaleUnitProductPriceTest extends TestCase
{
    public function testAPriceBuiltInPhpReadsItsPromoPriceBeforeOneIsSet(): void
    {
        self::assertSame(0.0, (new SaleUnitProductPrice())->getPromoPrice());
        self::assertSame(12.5, (new SaleUnitProductPrice())->setPromoPrice(12.5)->getPromoPrice());
    }
}
