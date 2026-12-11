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

namespace Thelia\Tests\Integration\Model;

use Thelia\Model\SaleProduct;
use Thelia\Test\IntegrationTestCase;

/**
 * The products of a sale are read on a session that may keep ONLY_FULL_GROUP_BY (the
 * kernel only removes it when the server lets it): one row per product, without a
 * GROUP BY over columns the query does not aggregate.
 */
final class SaleProductListStrictGroupByTest extends IntegrationTestCase
{
    private string $originalSqlMode = '';

    protected function setUp(): void
    {
        parent::setUp();

        $connection = $this->getPropelConnection();
        $this->originalSqlMode = (string) $connection->query('SELECT @@SESSION.sql_mode')->fetchColumn();
        $connection->exec("SET SESSION sql_mode = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'");
    }

    protected function tearDown(): void
    {
        $this->getPropelConnection()->exec(\sprintf("SET SESSION sql_mode = '%s'", addslashes($this->originalSqlMode)));

        parent::tearDown();
    }

    public function testEachProductComesOnceInProductOrderWithItsFirstRow(): void
    {
        $factory = $this->createFixtureFactory();
        $category = $factory->category();
        $taxRule = $factory->taxRule();
        $currency = $factory->currency();
        $first = $factory->product($category, $taxRule, $currency);
        $second = $factory->product($category, $taxRule, $currency);
        $attribute = $factory->attribute();
        $sale = $factory->sale();
        $otherSale = $factory->sale();

        // The second product is put in first, the first one under two attribute values.
        $secondRow = $factory->saleProduct($sale, $second);
        $firstRow = $factory->saleProduct($sale, $first, $factory->attributeAv($attribute));
        $factory->saleProduct($sale, $first, $factory->attributeAv($attribute));
        $factory->saleProduct($otherSale, $first);

        $rows = array_map(
            static fn (SaleProduct $row): array => [(int) $row->getProductId(), (int) $row->getId()],
            iterator_to_array($sale->getSaleProductList(), false),
        );

        self::assertSame(
            [[(int) $first->getId(), (int) $firstRow->getId()], [(int) $second->getId(), (int) $secondRow->getId()]],
            $rows,
        );
    }
}
