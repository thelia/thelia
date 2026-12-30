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

namespace Thelia\Tests\Integration\Core\Template;

use Thelia\Core\Template\Loop\LoopExecutor;
use Thelia\Model\Product;
use Thelia\Test\IntegrationTestCase;
use Thelia\Tests\Support\Database\KeepsOnlyFullGroupBy;

/**
 * The sale loop filtered by product, on a session keeping ONLY_FULL_GROUP_BY: one row per
 * operation covering one of the products.
 */
final class SaleLoopStrictGroupByTest extends IntegrationTestCase
{
    use KeepsOnlyFullGroupBy;

    public function testEveryOperationCoveringOneOfTheProductsComesOnce(): void
    {
        $this->keepOnlyFullGroupBy();
        $factory = $this->createFixtureFactory();
        $category = $factory->category();
        $taxRule = $factory->taxRule();
        $currency = $factory->currency();
        $first = $factory->product($category, $taxRule, $currency);
        $second = $factory->product($category, $taxRule, $currency);
        $attribute = $factory->attribute();
        $onBoth = $factory->sale(['active' => true]);
        $onFirst = $factory->sale(['active' => true]);
        $onNone = $factory->sale(['active' => true]);

        $factory->saleProduct($onBoth, $first, $factory->attributeAv($attribute));
        $factory->saleProduct($onBoth, $first, $factory->attributeAv($attribute));
        $factory->saleProduct($onBoth, $second);
        $factory->saleProduct($onFirst, $first);
        $factory->saleProduct($onNone, $factory->product($category, $taxRule, $currency));

        self::assertSame([(int) $onBoth->getId(), (int) $onFirst->getId()], $this->salesOf($first, $second));
        self::assertSame([(int) $onBoth->getId(), (int) $onFirst->getId()], $this->salesOf($first));
        self::assertSame([(int) $onBoth->getId()], $this->salesOf($second));
    }

    /**
     * @return list<int>
     */
    private function salesOf(Product ...$products): array
    {
        $ids = [];
        $arguments = [
            'product' => implode(',', array_map(static fn (Product $product): int => (int) $product->getId(), $products)),
            'order' => 'id',
        ];

        foreach ($this->getService(LoopExecutor::class)->execute('sale', $arguments) as $row) {
            $ids[] = (int) $row->get('ID');
        }

        return $ids;
    }
}
