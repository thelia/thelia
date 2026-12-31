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
use Thelia\Test\IntegrationTestCase;

/**
 * The `product-sale-elements` loop reads the combinations of a product by position, in both directions.
 */
final class ProductSaleElementsLoopPositionTest extends IntegrationTestCase
{
    public function testTheCombinationsComeByPositionInBothDirections(): void
    {
        $factory = $this->createFixtureFactory();
        $product = $factory->product($factory->category(), $factory->taxRule(), $factory->currency());
        $byPosition = [];

        foreach ([20, 40, 30] as $position) {
            $combination = $factory->productSaleElement($product);
            $combination->setPosition($position)->save($this->getPropelConnection());
            $byPosition[$position] = (int) $combination->getId();
        }

        ksort($byPosition);
        $ids = implode(',', $byPosition);

        self::assertSame(array_values($byPosition), $this->read($ids, 'position'));
        self::assertSame(array_reverse(array_values($byPosition)), $this->read($ids, 'position-reverse'));
    }

    /**
     * @return list<int>
     */
    private function read(string $ids, string $order): array
    {
        $found = [];

        foreach ($this->getService(LoopExecutor::class)->execute('product-sale-elements', ['id' => $ids, 'order' => $order]) as $row) {
            $found[] = (int) $row->get('ID');
        }

        return $found;
    }
}
