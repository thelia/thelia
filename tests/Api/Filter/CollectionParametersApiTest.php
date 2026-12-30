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

namespace Thelia\Tests\Api\Filter;

use ApiPlatform\Metadata\Exception\InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Response;
use Thelia\Api\Bridge\Propel\Filter\SearchFilter;
use Thelia\Api\Resource\ProductCategory;
use Thelia\Model\Category;
use Thelia\Model\Currency;
use Thelia\Model\Product;
use Thelia\Model\ProductCategoryQuery;
use Thelia\Test\ApiTestCase;

/**
 * Documented parameters of the collections, and values nobody expects, that answered a 500.
 */
final class CollectionParametersApiTest extends ApiTestCase
{
    /** @var array<string, Product> */
    private array $products = [];

    private Category $first;

    private Category $second;

    protected function setUp(): void
    {
        parent::setUp();

        $factory = $this->createFixtureFactory();
        $this->first = $factory->category();
        $this->second = $factory->category();

        foreach (['PARAM-A' => 3, 'PARAM-B' => 1, 'PARAM-C' => 2] as $ref => $position) {
            $this->products[$ref] = $factory->product($this->first, $factory->taxRule(), Currency::getDefaultCurrency(), ['ref' => $ref]);
            ProductCategoryQuery::create()
                ->filterByProductId($this->products[$ref]->getId())
                ->update(['Position' => $position, 'CreatedAt' => '2024-01-0'.$position.' 10:00:00'], $this->getPropelConnection());
        }

        // In both categories: excluded as soon as one of them is.
        $factory->productCategory($this->products['PARAM-C'], $this->second);
    }

    #[TestWith(['front', 'productCategories.position'])]
    #[TestWith(['admin', 'productCategories.position'])]
    #[TestWith(['front', 'productCategories.createdAt'])]
    #[TestWith(['admin', 'productCategories.createdAt'])]
    public function testProductsAreSortedOnTheirCategoryLinkWithoutACategoryFilter(string $side, string $property): void
    {
        ProductCategoryQuery::create()
            ->filterByCategoryId($this->second->getId())
            ->update(['Position' => 2, 'CreatedAt' => '2024-01-02 10:00:00'], $this->getPropelConnection());

        self::assertSame(['PARAM-B', 'PARAM-C', 'PARAM-A'], $this->references('order['.$property.']=asc', $side));
        self::assertSame(['PARAM-A', 'PARAM-C', 'PARAM-B'], $this->references('order['.$property.']=desc', $side));
    }

    public function testFeatureValuesAreSortedOnTheirProduct(): void
    {
        $factory = $this->createFixtureFactory();
        $feature = $factory->feature();
        $expected = [];

        foreach (['PARAM-B', 'PARAM-A'] as $ref) {
            $expected[$this->products[$ref]->getId()] = (int) $factory->featureProduct($this->products[$ref], $factory->featureAv($feature))->getId();
        }

        ksort($expected);
        $uri = '/api/front/feature_products?feature.id='.$feature->getId().'&order[product.id]=';

        self::assertSame(array_values($expected), array_column($this->members($this->jsonRequest('GET', $uri.'asc')), 'id'));
        self::assertSame(array_reverse(array_values($expected)), array_column($this->members($this->jsonRequest('GET', $uri.'desc')), 'id'));
    }

    public function testAProductOfAnExcludedCategoryIsLeftOut(): void
    {
        self::assertSame(['PARAM-A', 'PARAM-B'], $this->references('order[ref]=asc&not_in[productCategories.category.id][]='.$this->second->getId()));
        self::assertSame(['PARAM-A', 'PARAM-B'], $this->references('order[ref]=asc&productCategories.category.id='.$this->first->getId().'&not_in[productCategories.category.id][]='.$this->second->getId()));
    }

    public function testAProductOfAnExcludedTaxRuleIsLeftOut(): void
    {
        $taxRuleId = (int) $this->products['PARAM-A']->getTaxRuleId();

        self::assertSame([], $this->references('not_in[taxRule.id][]='.$taxRuleId));
        self::assertSame(['PARAM-A', 'PARAM-B', 'PARAM-C'], $this->references('order[ref]=asc&not_in[taxRule.id][]='.($taxRuleId + 1000)));
    }

    /**
     * The total of an order is computed, it has no column to be searched on.
     */
    public function testTheTotalOfAnOrderIsNotAFilter(): void
    {
        $token = $this->authenticateAsAdmin();

        foreach (['totalAmount=a', 'totalAmount=100', 'totalAmount[]=100'] as $parameter) {
            self::assertSame(200, $this->jsonRequest('GET', '/api/admin/orders?'.$parameter, token: $token)->getStatusCode(), $parameter);
        }
    }

    public function testAnEmptyDateIsAClientError(): void
    {
        self::assertSame(400, $this->jsonRequest('GET', '/api/front/products?createdAt[after]=')->getStatusCode());
    }

    /**
     * No resource of the core searches a date exactly, a module may.
     */
    public function testADateSearchedExactlyExpectsADate(): void
    {
        $filter = new SearchFilter(properties: ['createdAt' => null]);
        $search = function (string $date) use ($filter): int {
            $query = ProductCategoryQuery::create()->filterByProductId($this->products['PARAM-A']->getId());
            $filter->apply($query, ProductCategory::class, null, ['filters' => ['createdAt' => $date], 'resource_class' => ProductCategory::class]);

            return $query->count($this->getPropelConnection());
        };

        self::assertSame(1, $search('2024-01-03 10:00:00'));
        self::assertSame(0, $search('2024-01-04 10:00:00'));

        $this->expectException(InvalidArgumentException::class);
        $search('text');
    }

    #[TestWith(['0=a'])]
    #[TestWith(['order[]=asc'])]
    #[TestWith(['order[ref][]=asc'])]
    #[TestWith(['createdAt=2020-01-01'])]
    #[TestWith(['productSaleElements.productPrices.price=10'])]
    #[TestWith(['productSaleElements.productPrices.price[]=10'])]
    #[TestWith(['productSaleElements.productPrices.price[foo]=10'])]
    public function testAParameterTheFiltersCannotReadIsIgnored(string $parameter): void
    {
        self::assertCount(3, $this->references($parameter));
    }

    /**
     * @return list<string>
     */
    private function references(string $query, string $side = 'front'): array
    {
        $scope = implode('&', array_map(static fn (Product $product): string => 'id[]='.$product->getId(), $this->products));
        $token = 'admin' === $side ? $this->authenticateAsAdmin() : null;

        return array_column($this->members($this->jsonRequest('GET', '/api/'.$side.'/products?'.$scope.'&'.$query, token: $token)), 'ref');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function members(Response $response): array
    {
        self::assertJsonResponseSuccessful($response);

        return json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR)['hydra:member'];
    }
}
