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
use Propel\Runtime\ActiveQuery\Criteria;
use Thelia\Core\Propel\StableOrder;
use Thelia\Core\Template\Loop\LoopExecutor;
use Thelia\Model\Category;
use Thelia\Model\Currency;
use Thelia\Model\Map\ProductTableMap;
use Thelia\Model\ProductCategoryQuery;
use Thelia\Model\ProductQuery;
use Thelia\Test\IntegrationTestCase;

/**
 * Rows an order leaves equal keep their rank from one page of a loop to the next: walking the
 * pages gives each row once.
 */
final class LoopStablePagesTest extends IntegrationTestCase
{
    #[TestWith(['position'])]
    #[TestWith(['position_reverse'])]
    #[TestWith(['min_price'])]
    #[TestWith(['max_price'])]
    #[TestWith(['promo'])]
    #[TestWith(['visible_reverse'])]
    public function testWalkingThePagesOfEqualProductsGivesEachOnce(string $order): void
    {
        $category = $this->createFixtureFactory()->category();
        $expected = $this->equalProducts($category, 30);

        $found = $this->walk('product', ['category' => $category->getId(), 'order' => $order], 8);
        sort($found);

        self::assertSame($expected, $found);
    }

    public function testWalkingThePagesOfEqualCategoriesGivesEachOnce(): void
    {
        $factory = $this->createFixtureFactory();
        $parent = $factory->category();
        $expected = [];

        for ($i = 0; $i < 30; ++$i) {
            $child = $factory->category(['parent' => $parent->getId()]);
            $child->setLocale('en_US')->setTitle('Same title')->save($this->getPropelConnection());
            $expected[] = (int) $child->getId();
        }

        self::assertSame($expected, $this->walk('category', ['parent' => $parent->getId(), 'order' => 'alpha'], 8));
    }

    public function testARandomOrderStaysRandom(): void
    {
        $query = ProductQuery::create()->addAscendingOrderByColumn('RAND()');

        StableOrder::apply($query);

        self::assertSame(['RAND() ASC'], $query->getOrderByColumns());
    }

    public function testTheKeyFollowsTheDirectionOfAColumnOfTheTable(): void
    {
        $query = ProductQuery::create()->orderByCreatedAt(Criteria::DESC);

        StableOrder::apply($query);

        self::assertSame([ProductTableMap::COL_CREATED_AT.' DESC', ProductTableMap::COL_ID.' DESC'], $query->getOrderByColumns());
    }

    public function testAQueryAlreadyRankedOnItsKeyIsLeftAsItIs(): void
    {
        $query = ProductQuery::create()->orderById(Criteria::DESC);

        StableOrder::apply($query);

        self::assertSame([ProductTableMap::COL_ID.' DESC'], $query->getOrderByColumns());
    }

    public function testAQueryGroupedOnSomethingElseIsLeftAsItIs(): void
    {
        $query = ProductQuery::create()->groupByBrandId()->orderByBrandId();

        StableOrder::apply($query);

        self::assertSame([ProductTableMap::COL_BRAND_ID.' ASC'], $query->getOrderByColumns());
    }

    /**
     * @return list<int> the ids of the products, in ascending order
     */
    private function equalProducts(Category $category, int $count): array
    {
        $factory = $this->createFixtureFactory();
        $taxRule = $factory->taxRule();
        $ids = [];

        for ($i = 0; $i < $count; ++$i) {
            $ids[] = (int) $factory->product($category, $taxRule, Currency::getDefaultCurrency(), ['title' => 'Same title', 'basePrice' => 10.0])->getId();
        }

        ProductCategoryQuery::create()->filterByProductId($ids, Criteria::IN)->update(['Position' => 1], $this->getPropelConnection());

        return $ids;
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return list<int>
     */
    private function walk(string $loop, array $arguments, int $pages): array
    {
        $ids = [];

        for ($page = 1; $page <= $pages; ++$page) {
            foreach ($this->getService(LoopExecutor::class)->execute($loop, $arguments + ['limit' => 4, 'page' => $page]) as $row) {
                $ids[] = (int) $row->get('ID');
            }
        }

        return $ids;
    }
}
