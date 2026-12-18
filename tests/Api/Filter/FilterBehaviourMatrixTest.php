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

use Thelia\Model\Product;
use Thelia\Model\Tag;
use Thelia\Test\ApiTestCase;

/**
 * What each family of collection filter keeps and in which order, through real requests: the
 * reference the declaration of the filters must not move.
 *
 * Every request is narrowed to the products (or tags) the test created with `id[]`, so what is
 * read is the filter and not the rest of the table. The refs of the products tell them apart:
 *
 *   MX-ALPHA  "Blue Shirt"  visible  30 EUR  1.0 kg  created 2022-06-15  root category
 *   MX-BRAVO  "Red Shirt"   visible  10 EUR  2.0 kg  created 2024-02-01  child category, on promotion
 *   MX-CHARLIE "Shoe Blue"  hidden   20 EUR  3.0 kg  created 2021-01-10  other category
 *   MX-DELTA  "Green Cap"   visible  40 EUR  0.5 kg  created 2023-09-20  grandchild category
 *
 * The statuses given to a malformed input are today's, so a change to them shows up here.
 */
final class FilterBehaviourMatrixTest extends ApiTestCase
{
    private const ALPHA = 'MX-ALPHA';
    private const BRAVO = 'MX-BRAVO';
    private const CHARLIE = 'MX-CHARLIE';
    private const DELTA = 'MX-DELTA';

    private string $token;

    /** @var array<string, Product> */
    private array $products = [];

    /** @var array<string, Tag> */
    private array $tags = [];

    private int $rootCategoryId;

    // ------------------------------------------------------------------
    // SearchFilter
    // ------------------------------------------------------------------

    public function testSearchExactKeepsTheProductsOfTheValues(): void
    {
        $this->seedProducts();

        self::assertSame([self::BRAVO], $this->refs('ref='.self::BRAVO));
        self::assertSame([self::ALPHA, self::DELTA], $this->refs('ref[]='.self::ALPHA.'&ref[]='.self::DELTA));
        self::assertSame([], $this->refs('ref=MX-NOBODY'));
    }

    public function testSearchWordStartMatchesTheStartOfAnyWordOfTheTitle(): void
    {
        $this->seedProducts();

        // "Blue Shirt" starts with it, "Shoe Blue" has it as its second word.
        self::assertSame([self::ALPHA, self::CHARLIE], $this->refs('title=Blue&locale=en_US'));
        // Three titles hold a word that starts with "Sh".
        self::assertSame([self::ALPHA, self::BRAVO, self::CHARLIE], $this->refs('title=Sh&locale=en_US'));
        // A word is matched at its start, never inside.
        self::assertSame([], $this->refs('title=hirt&locale=en_US'));
    }

    public function testSearchPartialMatchesAnywhereInTheLabel(): void
    {
        $this->seedTags();

        self::assertSame([$this->tags['alpha-red']->getId(), $this->tags['beta-red']->getId()], $this->tagIds('label=Red'));
        self::assertSame([$this->tags['alpha-red']->getId()], $this->tagIds('label=pha%20R'));
        self::assertSame([], $this->tagIds('label=Green'));
    }

    public function testSearchIgnoresAValueThatIsNotAListOfScalars(): void
    {
        $this->seedProducts();
        $this->seedTags();

        // A key that is not a position leaves no value: the filter is dropped, the list stays whole.
        self::assertSame([self::ALPHA, self::BRAVO, self::CHARLIE, self::DELTA], $this->refs('ref[foo]='.self::ALPHA));
        self::assertCount(3, $this->tagIds('label[foo]=Red'));
    }

    public function testSearchOnALocalizedFieldRefusesALocaleThatIsNotActive(): void
    {
        $this->seedProducts();

        // SearchFilter::getLocalizedPropertyQueryPath throws the API Platform InvalidArgumentException, mapped to 400
        // in core/lib/Thelia/Config/Resources/packages/api_platform.php:60.
        self::assertSame(400, $this->statusOf('/api/admin/products?title=Blue&locale=xx_XX'));
    }

    // ------------------------------------------------------------------
    // OrderFilter and the product order filters
    // ------------------------------------------------------------------

    public function testOrderSortsOnAColumnInBothDirections(): void
    {
        $this->seedProducts();

        self::assertSame([self::DELTA, self::CHARLIE, self::BRAVO, self::ALPHA], $this->refs('order[ref]=desc', sortedByRef: false));
        self::assertSame([self::CHARLIE, self::ALPHA, self::DELTA, self::BRAVO], $this->refs('order[createdAt]=asc', sortedByRef: false));
        self::assertSame([self::BRAVO, self::DELTA, self::ALPHA, self::CHARLIE], $this->refs('order[createdAt]=desc', sortedByRef: false));
    }

    public function testSeveralOrdersApplyInTheOrderTheQueryGivesThem(): void
    {
        $this->seedProducts();

        // The first key sorts, the next ones only break its ties, whatever order the resource declares them in.
        self::assertSame([self::BRAVO, self::DELTA, self::ALPHA, self::CHARLIE], $this->refs('order[createdAt]=desc&order[ref]=asc', sortedByRef: false));
        self::assertSame([self::CHARLIE, self::ALPHA, self::DELTA, self::BRAVO], $this->refs('order[createdAt]=asc&order[ref]=desc', sortedByRef: false));
        self::assertSame([self::DELTA, self::CHARLIE, self::BRAVO, self::ALPHA], $this->refs('order[ref]=desc&order[createdAt]=asc', sortedByRef: false));
    }

    public function testOrderAppliesAfterTheFiltersThatNarrowTheList(): void
    {
        $this->seedProducts();

        self::assertSame([self::BRAVO, self::DELTA, self::ALPHA], $this->refs('visible=true&order[createdAt]=desc', sortedByRef: false));
    }

    public function testOrderIgnoresADirectionOrAKeyItDoesNotKnow(): void
    {
        $this->seedProducts();
        $everyRef = [self::ALPHA, self::BRAVO, self::CHARLIE, self::DELTA];

        // OrderFilter::normalizeValue and ::filterProperty return without sorting: 200, whole list. The order of
        // the answer is the database's, so only its content is asserted.
        foreach (['order[ref]=sideways', 'order[bogus]=asc', 'order=asc'] as $query) {
            self::assertSame(200, $this->statusOf($this->uri($query)), $query);

            $refs = $this->refs($query, sortedByRef: false);
            sort($refs);
            self::assertSame($everyRef, $refs, $query);
        }
    }

    public function testTheTitleOrderFollowsTheTitleInTheLocaleAsked(): void
    {
        $this->seedProducts();

        // Blue Shirt, Green Cap, Red Shirt, Shoe Blue.
        self::assertSame([self::ALPHA, self::DELTA, self::BRAVO, self::CHARLIE], $this->refs('order[title]=asc&locale=en_US', sortedByRef: false));
        self::assertSame([self::CHARLIE, self::BRAVO, self::DELTA, self::ALPHA], $this->refs('order[title]=desc&locale=en_US', sortedByRef: false));
        // ProductTitleOrderFilter::normalizeDirection: a direction it does not know is not a sort.
        self::assertSame(200, $this->statusOf($this->uri('order[title]=sideways&locale=en_US')));
    }

    public function testThePriceOrderRanksOnTheCatalogPriceInTheBackOffice(): void
    {
        $this->seedProducts();

        self::assertSame([self::BRAVO, self::CHARLIE, self::ALPHA, self::DELTA], $this->refs('untaxed_price_order=asc', sortedByRef: false));
        self::assertSame([self::DELTA, self::ALPHA, self::CHARLIE, self::BRAVO], $this->refs('untaxed_price_order=desc', sortedByRef: false));
        // ProductPriceOrderFilter::filterProperty: a direction it does not know sorts nothing.
        self::assertSame(200, $this->statusOf($this->uri('untaxed_price_order=sideways')));
    }

    // ------------------------------------------------------------------
    // BooleanFilter and PromotionFilter
    // ------------------------------------------------------------------

    public function testBooleanKeepsTheRowsOfTheFlag(): void
    {
        $this->seedProducts();

        self::assertSame([self::ALPHA, self::BRAVO, self::DELTA], $this->refs('visible=true'));
        self::assertSame([self::ALPHA, self::BRAVO, self::DELTA], $this->refs('visible=1'));
        self::assertSame([self::CHARLIE], $this->refs('visible=false'));
        self::assertSame([self::CHARLIE], $this->refs('visible=0'));
    }

    public function testBooleanReadsAValueThatIsNotABooleanAsFalse(): void
    {
        $this->seedProducts();

        // BooleanFilter::filterProperty: filter_var(…, FILTER_VALIDATE_BOOLEAN) without NULL_ON_FAILURE is false
        // for anything it does not know: 200, the hidden products.
        self::assertSame([self::CHARLIE], $this->refs('visible=maybe'));
    }

    public function testPromotionKeepsTheProductsWhoseSaleElementsAreOnPromotion(): void
    {
        $this->seedProducts();

        // Back office: PromotionFilter::shownPriceClause is null off the front, so it is the BooleanFilter on the flag.
        self::assertSame([self::BRAVO], $this->refs('productSaleElements.promo=true'));
        self::assertSame([self::ALPHA, self::CHARLIE, self::DELTA], $this->refs('productSaleElements.promo=false'));
        self::assertSame([self::ALPHA, self::CHARLIE, self::DELTA], $this->refs('productSaleElements.promo=maybe'));
    }

    // ------------------------------------------------------------------
    // NotInFilter
    // ------------------------------------------------------------------

    public function testNotInExcludesTheValuesGivenAsAJsonList(): void
    {
        $this->seedProducts();

        self::assertSame([self::CHARLIE, self::DELTA], $this->refs('not_in[ref]='.rawurlencode('["'.self::ALPHA.'","'.self::BRAVO.'"]')));
        self::assertSame([self::ALPHA, self::BRAVO, self::DELTA], $this->refs('not_in[ref]='.rawurlencode('["'.self::CHARLIE.'"]')));
    }

    public function testNotInExcludesTheValuesGivenAsAnArray(): void
    {
        $this->seedProducts();

        self::assertSame([self::BRAVO, self::CHARLIE], $this->refs('not_in[ref][]='.self::ALPHA.'&not_in[ref][]='.self::DELTA));
    }

    public function testNotInRefusesAValueThatIsNotAList(): void
    {
        $this->seedProducts();

        // Text that is not JSON, and JSON that is not an array: the client's mistake.
        self::assertSame(400, $this->statusOf($this->uri('not_in[ref]=notjson')));
        self::assertSame(400, $this->statusOf($this->uri('not_in[ref]=5')));
    }

    // ------------------------------------------------------------------
    // DateFilter
    // ------------------------------------------------------------------

    public function testDateKeepsTheRowsOnTheRightSideOfTheBound(): void
    {
        $this->seedProducts();

        self::assertSame([self::BRAVO, self::DELTA], $this->refs('createdAt[after]=2023-01-01'));
        self::assertSame([self::ALPHA, self::CHARLIE], $this->refs('createdAt[before]=2022-06-16'));
        // The bound is a date, so midnight: ALPHA was created at noon that day.
        self::assertSame([self::CHARLIE], $this->refs('createdAt[strictly_before]=2022-06-15'));
        self::assertSame([self::BRAVO, self::DELTA], $this->refs('createdAt[strictly_after]=2023-09-20'));
        self::assertSame([self::BRAVO], $this->refs('createdAt[strictly_after]=2023-09-21'));
    }

    public function testDateCombinesTwoBoundsAsAWindow(): void
    {
        $this->seedProducts();

        self::assertSame([self::ALPHA, self::DELTA], $this->refs('createdAt[after]=2022-01-01&createdAt[strictly_before]=2024-01-01'));
    }

    public function testDateRefusesABoundThatIsNotADate(): void
    {
        $this->seedProducts();

        self::assertSame(400, $this->statusOf($this->uri('createdAt[after]=notadate')));
    }

    // ------------------------------------------------------------------
    // RangeFilter
    // ------------------------------------------------------------------

    public function testRangeKeepsTheRowsBetweenTheBounds(): void
    {
        $this->seedProducts();

        self::assertSame([self::BRAVO, self::CHARLIE], $this->refs('productSaleElements.weight[gt]=1'));
        self::assertSame([self::ALPHA, self::BRAVO, self::CHARLIE], $this->refs('productSaleElements.weight[gte]=1'));
        self::assertSame([self::ALPHA, self::BRAVO], $this->refs('productSaleElements.weight[gte]=1&productSaleElements.weight[lt]=3'));
        self::assertSame([self::DELTA], $this->refs('productSaleElements.weight[lte]=0.5'));
    }

    public function testRangeAnswersTodaysStatusToAValueThatIsNotANumber(): void
    {
        $this->seedProducts();

        // The bound goes to the database as a string, which coerces it: only the status is frozen.
        self::assertSame(200, $this->statusOf($this->uri('productSaleElements.weight[gt]=abc')));
    }

    // ------------------------------------------------------------------
    // DepthProductFilter
    // ------------------------------------------------------------------

    public function testDepthWidensACategoryToItsDescendants(): void
    {
        $this->seedProducts();
        $category = 'productCategories.category.id='.$this->rootCategoryId;

        self::assertSame([self::ALPHA], $this->refs($category));
        self::assertSame([self::ALPHA, self::BRAVO], $this->refs($category.'&depth=1'));
        self::assertSame([self::ALPHA, self::BRAVO, self::DELTA], $this->refs($category.'&depth=2'));
    }

    public function testDepthWithoutACategoryOrWithAValueThatIsNotANumberChangesNothing(): void
    {
        $this->seedProducts();
        $category = 'productCategories.category.id='.$this->rootCategoryId;

        // DepthProductFilter::filterProperty returns on a depth that is not numeric or has no category beside it.
        self::assertSame([self::ALPHA], $this->refs($category.'&depth=deep'));
        self::assertSame([self::ALPHA, self::BRAVO, self::CHARLIE, self::DELTA], $this->refs('depth=2'));
    }

    // ------------------------------------------------------------------
    // TheliaFilter
    // ------------------------------------------------------------------

    public function testTheliaFilterKeepsTheProductsOfTheCategoryAsked(): void
    {
        $this->seedProducts();

        self::assertSame([self::ALPHA], $this->refs('tfilters[category][0][eq]='.$this->rootCategoryId));
    }

    // ------------------------------------------------------------------
    // Fixtures and requests
    // ------------------------------------------------------------------

    private function seedProducts(): void
    {
        $this->token = $this->authenticateAsAdmin();
        $factory = $this->createFixtureFactory();
        $taxRule = $factory->taxRule();
        $currency = $factory->currency();

        $root = $factory->category();
        $child = $factory->category(['parent' => $root->getId()]);
        $grandchild = $factory->category(['parent' => $child->getId()]);
        $other = $factory->category();
        $this->rootCategoryId = (int) $root->getId();

        $rows = [
            self::ALPHA => [$root, 'Blue Shirt', 1, 30.0, 1.0, '2022-06-15 12:00:00'],
            self::BRAVO => [$child, 'Red Shirt', 1, 10.0, 2.0, '2024-02-01 10:00:00'],
            self::CHARLIE => [$other, 'Shoe Blue', 0, 20.0, 3.0, '2021-01-10 08:00:00'],
            self::DELTA => [$grandchild, 'Green Cap', 1, 40.0, 0.5, '2023-09-20 09:30:00'],
        ];

        foreach ($rows as $ref => [$category, $title, $visible, $price, $weight, $createdAt]) {
            $this->products[$ref] = $factory->product($category, $taxRule, $currency, [
                'ref' => $ref,
                'title' => $title,
                'visible' => $visible,
                'basePrice' => $price,
                'baseWeight' => $weight,
                'createdAt' => new \DateTime($createdAt),
            ]);
        }

        $this->products[self::BRAVO]->getDefaultSaleElements()->setPromo(1)->save($this->getPropelConnection());
    }

    private function seedTags(): void
    {
        $this->token = $this->authenticateAsAdmin();
        $factory = $this->createFixtureFactory();

        $this->tags = [
            'alpha-red' => $factory->tag(['label' => 'MXTAG Alpha Red']),
            'beta-red' => $factory->tag(['label' => 'MXTAG Beta Red']),
            'gamma-blue' => $factory->tag(['label' => 'MXTAG Gamma Blue']),
        ];
    }

    /**
     * The refs of the products the query keeps among the four of the test. Without an order of its own, the
     * answer is sorted by ref so that a set is read in a fixed order.
     *
     * @return list<string>
     */
    private function refs(string $query, bool $sortedByRef = true): array
    {
        $uri = $this->uri($sortedByRef ? $query.'&order[ref]=asc' : $query);
        $response = $this->jsonRequest('GET', $uri, token: $this->token);

        self::assertSame(200, $response->getStatusCode(), $uri.' '.$response->getContent());

        return array_column(json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR)['hydra:member'], 'ref');
    }

    /**
     * @return list<int>
     */
    private function tagIds(string $query): array
    {
        $scope = implode('&', array_map(static fn (Tag $tag): string => 'id[]='.$tag->getId(), $this->tags));
        $uri = '/api/admin/tags?'.$scope.'&'.$query.'&order[label]=asc';
        $response = $this->jsonRequest('GET', $uri, token: $this->token);

        self::assertSame(200, $response->getStatusCode(), $uri.' '.$response->getContent());

        return array_map(intval(...), array_column(json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR)['hydra:member'], 'id'));
    }

    private function uri(string $query): string
    {
        $scope = implode('&', array_map(static fn (Product $product): string => 'id[]='.$product->getId(), $this->products));

        return '/api/admin/products?'.$scope.'&'.$query;
    }

    private function statusOf(string $uri): int
    {
        return $this->jsonRequest('GET', $uri, token: $this->token)->getStatusCode();
    }
}
