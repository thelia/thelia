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

use Thelia\Api\Bridge\Propel\Filter\CustomFilters\FilterService;
use Thelia\Api\Resource\Filter;
use Thelia\Api\Resource\FilterValue;
use Thelia\Model\Category;
use Thelia\Model\Product;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Model\Template;
use Thelia\Test\IntegrationTestCase;
use Thelia\Test\Trait\RecordsSqlQueries;

/**
 * The promo and newness facets of a listing count the products holding a visible combination
 * with the flag, each product once.
 *
 *   TWO-FLAGGED     default combination and a second one flagged          counted once
 *   SECOND-FLAGGED  a second visible combination flagged                  counted
 *   HIDDEN-FLAGGED  a second combination flagged, but hidden              not counted
 *   PLAIN           no combination flagged                                not counted
 *
 * The count comes from the database: the facet never loads the ids of the flagged products.
 */
final class SaleElementFlagFacetTest extends IntegrationTestCase
{
    use RecordsSqlQueries;

    private FilterService $filterService;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->filterService = static::getContainer()->get(FilterService::class);
        $this->createCatalogue();
    }

    public function testThePromoFacetCountsEachProductWithAVisiblePromoCombinationOnce(): void
    {
        self::assertSame(2, $this->facetCount('promo'));
    }

    public function testTheNewnessFacetCountsEachProductWithAVisibleNewCombinationOnce(): void
    {
        self::assertSame(2, $this->facetCount('new'));
    }

    public function testTheFlagFacetsCountTheirProductsInTheDatabaseInsteadOfLoadingTheirIds(): void
    {
        $statements = $this->recordSqlQueries(fn (): ?int => $this->facetCount('promo'));

        foreach (['promo', 'newness'] as $flagColumn) {
            $flagReads = array_values(array_filter(
                $statements,
                static fn (string $statement): bool => str_contains($statement, '`product_sale_elements`.`'.$flagColumn.'`=1'),
            ));

            self::assertCount(1, $flagReads, \sprintf('The %s facet reads the flagged combinations once.', $flagColumn));
            self::assertStringStartsWith('SELECT COUNT(', $flagReads[0], \sprintf('The %s facet loads the ids of the flagged products instead of counting them.', $flagColumn));
        }
    }

    private function facetCount(string $facetType): ?int
    {
        $facets = $this->filterService->getFilters(
            [
                'path_info' => '/api/front/products',
                'filters' => [
                    'tfilters' => ['category' => [['eq' => $this->category->getId()]]],
                    'locale' => 'en_US',
                ],
            ],
            'products',
        );

        /** @var Filter $facet */
        foreach ($facets as $facet) {
            if ($facet->getType() !== $facetType) {
                continue;
            }

            /** @var FilterValue $value */
            foreach ($facet->getValues() as $value) {
                return $value->getCount();
            }
        }

        self::fail(\sprintf('No %s facet among %s.', $facetType, implode(', ', array_map(static fn (Filter $facet): string => (string) $facet->getType(), $facets))));
    }

    private function createCatalogue(): void
    {
        $connection = $this->getPropelConnection();
        $factory = $this->createFixtureFactory();
        // A category shows its facets through the template of its products.
        $template = new Template();
        $template->setLocale('en_US');
        $template->setName('Flag facets template');
        $template->save($connection);

        $this->category = $factory->category();
        $this->category->setDefaultTemplateId($template->getId())->save($connection);
        $taxRule = $factory->taxRule();
        $currency = $factory->currency();

        $product = fn (string $ref): Product => $factory->product($this->category, $taxRule, $currency, ['ref' => $ref, 'baseQuantity' => 5]);
        $flag = static function (ProductSaleElements $saleElement, bool $visible = true) use ($connection): void {
            $saleElement->setPromo(1)->setNewness(1)->setVisible($visible ? 1 : 0)->save($connection);
        };

        $twoFlagged = $product('TWO-FLAGGED');
        $flag($this->defaultSaleElementOf($twoFlagged));
        $flag($factory->productSaleElement($twoFlagged, ['quantity' => 5]));

        $flag($factory->productSaleElement($product('SECOND-FLAGGED'), ['quantity' => 5]));

        $flag($factory->productSaleElement($product('HIDDEN-FLAGGED'), ['quantity' => 5]), visible: false);

        $product('PLAIN');
    }

    private function defaultSaleElementOf(Product $product): ProductSaleElements
    {
        $saleElement = ProductSaleElementsQuery::create()->filterByProductId($product->getId())->filterByIsDefault(true)->findOne();
        self::assertNotNull($saleElement);

        return $saleElement;
    }
}
