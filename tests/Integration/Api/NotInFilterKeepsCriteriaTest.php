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

use Thelia\Api\Bridge\Propel\Filter\NotInFilter;
use Thelia\Api\Resource\Product;
use Thelia\Model\ProductQuery;
use Thelia\Test\IntegrationTestCase;

/**
 * The not_in filter must add its NOT IN to the conditions a module already set on
 * the same column, not replace them: a price or stock filter written as a raw
 * where() on product.id would otherwise vanish as soon as ids are excluded.
 */
final class NotInFilterKeepsCriteriaTest extends IntegrationTestCase
{
    public function testExistingConditionOnTheSameColumnSurvives(): void
    {
        $query = ProductQuery::create()->where('product.id > ?', 100);

        $this->applyNotIn($query, [1, 2, 3]);

        $sql = $this->selectSql($query);
        self::assertStringContainsString('`product`.`id` > ', $sql);
        self::assertStringContainsString('NOT IN', $sql);
    }

    public function testSingleExcludedIdKeepsTheExistingCondition(): void
    {
        $query = ProductQuery::create()->where('product.id > ?', 100);

        $this->applyNotIn($query, [7]);

        $sql = $this->selectSql($query);
        self::assertStringContainsString('`product`.`id` > ', $sql);
        self::assertStringContainsString('NOT IN', $sql);
    }

    public function testNotInAloneStillFilters(): void
    {
        $query = ProductQuery::create();

        $this->applyNotIn($query, [1, 2]);

        self::assertStringContainsString('NOT IN', $this->selectSql($query));
    }

    /**
     * @param list<int> $ids
     */
    private function applyNotIn(ProductQuery $query, array $ids): void
    {
        $filter = new NotInFilter(properties: ['id' => null]);
        $context = [
            'resource_class' => Product::class,
            'filters' => ['not_in' => ['id' => $ids]],
        ];

        $filter->apply($query, Product::class, null, $context);
    }

    private function selectSql(ProductQuery $query): string
    {
        $params = [];

        return $query->createSelectSql($params);
    }
}
