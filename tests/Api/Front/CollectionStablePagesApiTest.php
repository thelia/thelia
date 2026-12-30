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

namespace Thelia\Tests\Api\Front;

use PHPUnit\Framework\Attributes\TestWith;
use Propel\Runtime\ActiveQuery\Criteria;
use Thelia\Model\Currency;
use Thelia\Model\ProductCategoryQuery;
use Thelia\Model\ProductQuery;
use Thelia\Test\ApiTestCase;

/**
 * Members an order leaves equal keep their rank from one page of a collection to the next:
 * walking the pages gives each member once.
 */
final class CollectionStablePagesApiTest extends ApiTestCase
{
    #[TestWith([''])]
    #[TestWith(['&order[position]=asc'])]
    #[TestWith(['&order[position]=desc'])]
    #[TestWith(['&order[productCategories.position]=asc'])]
    #[TestWith(['&order[productCategories.position]=desc'])]
    #[TestWith(['&order[title]=asc'])]
    public function testWalkingThePagesOfEqualProductsGivesEachOnce(string $order): void
    {
        $factory = $this->createFixtureFactory();
        $category = $factory->category();
        $taxRule = $factory->taxRule();
        $expected = [];

        for ($i = 0; $i < 30; ++$i) {
            $expected[] = (int) $factory->product($category, $taxRule, Currency::getDefaultCurrency(), ['title' => 'Same title'])->getId();
        }

        ProductQuery::create()->filterById($expected, Criteria::IN)->update(['Position' => 1], $this->getPropelConnection());
        ProductCategoryQuery::create()->filterByProductId($expected, Criteria::IN)->update(['Position' => 1], $this->getPropelConnection());

        $found = [];

        for ($page = 1; $page <= 8; ++$page) {
            $response = $this->jsonRequest('GET', \sprintf('/api/front/products?productCategories.category.id=%d&itemsPerPage=4&page=%d%s', $category->getId(), $page, $order));
            self::assertJsonResponseSuccessful($response);
            $found = [...$found, ...array_column(json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR)['hydra:member'], 'id')];
        }

        sort($found);

        self::assertSame($expected, $found);
    }
}
