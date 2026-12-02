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
use Thelia\Model\ConfigQuery;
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

    /**
     * A long listing reads the keys of its page first, then their rows: the page holds the same
     * rows, in the order of the query and not in the order of their keys.
     */
    public function testALongListingServesTheRowsOfItsPageInTheOrderOfTheQuery(): void
    {
        $connection = $this->getPropelConnection();
        $rows = [];

        // The key rises with the name, the value falls: an order on the value is not the order of the keys.
        foreach (range(1, 520) as $index) {
            $rows[] = \sprintf("('pager_keys_first_%03d', '%03d', 0, 1)", $index, 521 - $index);
        }

        $connection->exec('INSERT INTO config (name, value, secured, hidden) VALUES '.implode(', ', $rows));

        $listing = static fn (): ModelCriteria => ConfigQuery::create()
            ->filterByName('pager_keys_first_%', Criteria::LIKE)
            ->groupById()
            ->orderByValue();

        $pager = new PrimaryKeyCountPager($listing(), 25);
        $pager->setPage(4);
        $pager->init($connection);

        $names = static fn (iterable $configs): array => array_map(static fn ($config): string => $config->getName(), iterator_to_array($configs));
        $expected = array_map(static fn (int $index): string => \sprintf('pager_keys_first_%03d', $index), range(445, 421));

        self::assertSame(520, $pager->getNbResults());
        self::assertSame($expected, array_values($names($pager->getResults())));
        self::assertSame($expected, array_values($names($listing()->offset(75)->limit(25)->find($connection))));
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
