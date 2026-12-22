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

use PHPUnit\Framework\Attributes\TestWith;
use Thelia\Core\Template\Loop\LoopExecutor;
use Thelia\Model\Currency;
use Thelia\Test\IntegrationTestCase;

/**
 * The weight bounds of the product loop.
 */
final class ProductLoopWeightTest extends IntegrationTestCase
{
    #[TestWith([false])]
    #[TestWith([true])]
    public function testTheWeightBoundsKeepTheProductsBetweenThem(bool $complex): void
    {
        $factory = $this->createFixtureFactory();
        $category = $factory->category();
        $ids = [];

        foreach ([1, 2, 3] as $weight) {
            $product = $factory->product($category, $factory->taxRule(), Currency::getDefaultCurrency(), ['title' => 'Weighed product']);
            $product->getDefaultSaleElements()->setWeight($weight)->save($this->getPropelConnection());
            $ids[$weight] = (int) $product->getId();
        }

        $weighing = fn (array $bounds): array => $this->ids($bounds + ['category' => $category->getId(), 'complex' => $complex, 'order' => 'id']);

        self::assertSame([$ids[1], $ids[2]], $weighing(['max_weight' => 2]));
        self::assertSame([$ids[2], $ids[3]], $weighing(['min_weight' => 2]));
        self::assertSame([$ids[2]], $weighing(['min_weight' => 1.5, 'max_weight' => 2.5]));
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return list<int>
     */
    private function ids(array $arguments): array
    {
        $ids = [];

        foreach ($this->getService(LoopExecutor::class)->execute('product', $arguments) as $row) {
            $ids[] = (int) $row->get('ID');
        }

        return $ids;
    }
}
