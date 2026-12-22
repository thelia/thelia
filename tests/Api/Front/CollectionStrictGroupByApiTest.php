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

use Thelia\Model\Category;
use Thelia\Model\Currency;
use Thelia\Model\Product;
use Thelia\Model\ProductCategoryQuery;
use Thelia\Test\ApiTestCase;
use Thelia\Test\FixtureFactory;
use Thelia\Tests\Support\Database\KeepsOnlyFullGroupBy;

/**
 * The collections filtered or ordered on what they join, on a session keeping
 * ONLY_FULL_GROUP_BY: one member per resource.
 */
final class CollectionStrictGroupByApiTest extends ApiTestCase
{
    use KeepsOnlyFullGroupBy;

    private FixtureFactory $factory;

    private Category $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->keepOnlyFullGroupBy();
        $this->factory = $this->createFixtureFactory();
        $this->root = $this->factory->category();
        $branch = $this->factory->category(['parent' => $this->root->getId()]);
        $taxRule = $this->factory->taxRule();

        // Reference => price, then the position in the root and in the branch.
        foreach (['STRICT-A' => [30.0, 1, 5], 'STRICT-B' => [10.0, 2, 9], 'STRICT-C' => [20.0, 3, 4]] as $ref => [$price, $rootPosition, $branchPosition]) {
            $product = $this->factory->product($this->root, $taxRule, Currency::getDefaultCurrency(), ['ref' => $ref, 'basePrice' => $price]);
            $this->factory->productSaleElement($product)->setPromo(1)->save($this->getPropelConnection());
            $this->factory->productSaleElement($product)->setPromo(1)->save($this->getPropelConnection());
            $this->factory->productCategory($product, $branch);
            $this->position($product, $this->root, $rootPosition);
            $this->position($product, $branch, $branchPosition);
        }
    }

    public function testABranchListsOnceAProductOfSeveralOfItsCategories(): void
    {
        self::assertSame(['STRICT-A', 'STRICT-B', 'STRICT-C'], $this->references('order[ref]=asc'));
    }

    public function testTheOrderOnThePositionReadsTheLowestThenTheHighestOfTheBranch(): void
    {
        self::assertSame(['STRICT-A', 'STRICT-B', 'STRICT-C'], $this->references('order[productCategories.position]=asc'));
        self::assertSame(['STRICT-B', 'STRICT-A', 'STRICT-C'], $this->references('order[productCategories.position]=desc'));
    }

    public function testTheOrderOnThePriceReadsTheDefaultCombination(): void
    {
        self::assertSame(['STRICT-B', 'STRICT-C', 'STRICT-A'], $this->references('untaxed_price_order=asc'));
        self::assertSame(['STRICT-A', 'STRICT-C', 'STRICT-B'], $this->references('untaxed_price_order=desc'));
    }

    public function testAFilterOnTheSaleElementsListsAProductOnce(): void
    {
        self::assertSame(['STRICT-A', 'STRICT-B', 'STRICT-C'], $this->references('productSaleElements.promo=true&order[ref]=asc'));
    }

    public function testAFilterOnTheDefaultFolderListsAContentOnce(): void
    {
        $content = $this->factory->content($this->factory->folder());

        $response = $this->jsonRequest('GET', '/api/front/contents?contentFolders.defaultFolder=true&id='.$content->getId());
        self::assertJsonResponseSuccessful($response);

        self::assertCount(1, json_decode((string) $response->getContent(), true)['hydra:member']);
    }

    private function position(Product $product, Category $category, int $position): void
    {
        ProductCategoryQuery::create()
            ->filterByProductId($product->getId())
            ->filterByCategoryId($category->getId())
            ->update(['Position' => $position], $this->getPropelConnection());
    }

    /**
     * @return list<string>
     */
    private function references(string $query): array
    {
        $response = $this->jsonRequest('GET', '/api/front/products?productCategories.category.id='.$this->root->getId().'&depth=2&'.$query);
        self::assertJsonResponseSuccessful($response);

        return array_column(json_decode((string) $response->getContent(), true)['hydra:member'], 'ref');
    }
}
