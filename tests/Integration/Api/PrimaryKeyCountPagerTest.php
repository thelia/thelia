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

namespace Thelia\Tests\Integration\Api;

use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\ActiveQuery\ModelCriteria;
use Thelia\Api\Bridge\Propel\Extension\PrimaryKeyCountPager;
use Thelia\Model\Category;
use Thelia\Model\Currency;
use Thelia\Model\Map\ProductTableMap;
use Thelia\Model\ProductQuery;
use Thelia\Test\IntegrationTestCase;

/**
 * A listing counts the same products whether its count reads the key alone or every column it
 * eager loads: the products of a category, each with its translations and every category it
 * is filed in, one row per pair before the GROUP BY.
 */
final class PrimaryKeyCountPagerTest extends IntegrationTestCase
{
    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        $factory = $this->createFixtureFactory();
        $this->category = $factory->category();
        $otherCategory = $factory->category();
        $taxRule = $factory->taxRule();
        $currency = Currency::getDefaultCurrency();

        foreach (range(1, 7) as $index) {
            $product = $factory->product($this->category, $taxRule, $currency, ['ref' => 'PAGER-'.$index]);

            // A second category doubles the rows of the joined collection, not the products.
            if (0 === $index % 2) {
                $factory->productCategory($product, $otherCategory);
            }
        }
    }

    public function testAGroupedListingIsCountedByItsKeyToTheSameTotal(): void
    {
        $counting = PrimaryKeyCountPager::countingQuery($this->listing());

        self::assertSame([ProductTableMap::COL_ID], $counting->getSelectColumns());
        self::assertSame($this->listing()->count($this->getPropelConnection()), $counting->count($this->getPropelConnection()));
        self::assertSame(7, $counting->count($this->getPropelConnection()));
    }

    public function testThePagerServesThePageOfTheTotalItCounted(): void
    {
        $pager = new PrimaryKeyCountPager($this->listing(), 3);
        $pager->setPage(3);
        $pager->init($this->getPropelConnection());

        self::assertSame(7, $pager->getNbResults());
        self::assertSame(3, $pager->getLastPage());
        self::assertSame(['PAGER-7'], array_map(static fn ($product): string => $product->getRef(), iterator_to_array($pager->getResults())));
    }

    public function testAHavingKeepsTheColumnsItReads(): void
    {
        $query = $this->listing()->having('COUNT('.ProductTableMap::COL_ID.') > 0');
        $selected = (clone $query)->getSelectColumns();

        self::assertSame($selected, PrimaryKeyCountPager::countingQuery($query)->getSelectColumns());
    }

    private function listing(): ModelCriteria
    {
        return ProductQuery::create()
            ->joinWithI18n('en_US', Criteria::LEFT_JOIN)
            ->useProductCategoryQuery('every_category', Criteria::LEFT_JOIN)
            ->endUse()
            ->useProductCategoryQuery('browsed_category', Criteria::INNER_JOIN)
                ->filterByCategoryId($this->category->getId())
            ->endUse()
            ->groupById()
            ->orderByRef();
    }
}
