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
use Thelia\Domain\Catalog\Quantity\LineQuantityFormatter;
use Thelia\Model\ProductSaleElements;

final class LineQuantityFormatterTest extends TestCase
{
    /**
     * @return iterable<string, array{float, int|null, string|null, string}>
     */
    public static function lines(): iterable
    {
        yield 'sold by the piece' => [12.0, 0, null, '12'];
        yield 'sold by measure' => [1.5, 2, 'kg', '1,50 kg'];
        yield 'sold with fewer decimals since' => [1.5, 0, null, '1,5'];
        yield 'the product is gone' => [1.25, null, null, '1,25'];
        yield 'the product is gone, a whole quantity' => [10.0, null, null, '10'];
    }

    #[DataProvider('lines')]
    public function testTheQuantityOfALineIsNeverRounded(float $quantity, ?int $decimals, ?string $unitCode, string $expected): void
    {
        $saleElements = null === $decimals ? null : (new ProductSaleElements())->setQuantityDecimals($decimals)->setUnitCode($unitCode);

        self::assertSame($expected, (new LineQuantityFormatter())->format($quantity, $saleElements, 'fr_FR'));
    }
}
