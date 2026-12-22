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
use Thelia\Core\Template\Loop\LoopExecutor;
use Thelia\Model\Category;
use Thelia\Model\Currency;
use Thelia\Model\Product;
use Thelia\Model\ProductCategoryQuery;
use Thelia\Model\TaxRule;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;
use Thelia\Tests\Support\Database\KeepsOnlyFullGroupBy;

/**
 * The product loop on a session keeping ONLY_FULL_GROUP_BY: one row per product, whatever
 * the number of categories, sale elements and operations joined to it.
 */
final class ProductLoopStrictGroupByTest extends IntegrationTestCase
{
    use KeepsOnlyFullGroupBy;

    private FixtureFactory $factory;

    private Category $first;

    private Category $second;

    private Currency $currency;

    private TaxRule $taxRule;

    protected function setUp(): void
    {
        parent::setUp();

        $this->keepOnlyFullGroupBy();
        $this->factory = $this->createFixtureFactory();
        $this->first = $this->factory->category();
        $this->second = $this->factory->category();
        $this->currency = Currency::getDefaultCurrency();
        $this->taxRule = $this->factory->taxRule();
    }

    public function testAProductOfSeveralAskedCategoriesIsReadInTheOneWithTheLowestId(): void
    {
        $product = $this->product($this->second);
        $this->placeIn($product, $this->first, 42);
        $this->placeIn($product, $this->second, 7);

        $rows = $this->rows(['id' => $product->getId(), 'category' => $this->first->getId().','.$this->second->getId()]);

        self::assertCount(1, $rows);
        self::assertSame(42, (int) $rows[0]['POSITION']);
        self::assertSame((int) $this->second->getId(), (int) $rows[0]['DEFAULT_CATEGORY']);
        self::assertSame(1, $this->getService(LoopExecutor::class)->count('product', ['id' => $product->getId()]));
    }

    #[TestWith([false, 'position', [2, 0, 1]])]
    #[TestWith([false, 'position_reverse', [1, 0, 2]])]
    #[TestWith([false, 'min_price', [1, 2, 0]])]
    #[TestWith([false, 'max_price', [0, 2, 1]])]
    #[TestWith([false, 'promo,id', [2, 0, 1]])]
    #[TestWith([false, 'new,id', [1, 0, 2]])]
    #[TestWith([true, 'position', [2, 0, 1]])]
    #[TestWith([true, 'min_price', [1, 2, 0]])]
    #[TestWith([true, 'promo,id', [2, 0, 1]])]
    #[TestWith([true, 'new,id', [1, 0, 2]])]
    public function testTheOrdersReadTheJoinedColumns(bool $complex, string $order, array $expected): void
    {
        $products = [];

        // Each product sits in both categories; the second one ranks them the other way round.
        foreach ([[30.0, 2], [10.0, 3], [20.0, 1]] as $index => [$price, $position]) {
            $products[$index] = $this->product($this->second, ['basePrice' => $price]);
            $this->placeIn($products[$index], $this->first, $position);
            $this->placeIn($products[$index], $this->second, 10 - $position);
        }

        $products[2]->getDefaultSaleElements()->setPromo(1)->save($this->getPropelConnection());
        $products[1]->getDefaultSaleElements()->setNewness(1)->save($this->getPropelConnection());
        $this->getPropelConnection()->exec('UPDATE product_price SET promo_price = price WHERE product_sale_elements_id = '.(int) $products[2]->getDefaultSaleElements()->getId());

        $rows = $this->rows([
            'category' => $this->first->getId().','.$this->second->getId(),
            'order' => $order,
            'complex' => $complex,
        ]);

        self::assertSame(
            array_map(static fn (int $index): int => (int) $products[$index]->getId(), $expected),
            array_map(static fn (array $row): int => (int) $row['ID'], $rows),
        );
    }

    public function testThePriceOfASecondCurrencyIsConverted(): void
    {
        $product = $this->product($this->first, ['basePrice' => 10.0]);
        $currency = $this->factory->currency(['rate' => 2.0]);

        $rows = $this->rows(['id' => $product->getId(), 'currency' => $currency->getId(), 'order' => 'min_price']);

        self::assertCount(1, $rows);
        self::assertEqualsWithDelta(10.0 * $currency->getRate() / $this->currency->getRate(), (float) $rows[0]['PRICE'], 0.001);
        self::assertSame((int) $product->getDefaultSaleElements()->getId(), (int) $rows[0]['PRODUCT_SALE_ELEMENT']);
    }

    public function testTheComplexLoopTellsAProductNewOrInPromotionWhenOneSaleElementIs(): void
    {
        $product = $this->product($this->first);
        $this->factory->productSaleElement($product);
        $last = $this->factory->productSaleElement($product);
        $last->setPromo(1)->setNewness(1)->save($this->getPropelConnection());

        $rows = $this->rows(['id' => $product->getId(), 'complex' => true]);

        self::assertCount(1, $rows);
        self::assertSame(1, (int) $rows[0]['IS_PROMO']);
        self::assertSame(1, (int) $rows[0]['IS_NEW']);
    }

    public function testTheInitialPriceIsHiddenWhenOneActiveOperationHidesIt(): void
    {
        $shown = $this->product($this->first);
        $hidden = $this->product($this->first);
        $showing = $this->factory->sale(['active' => true]);
        $hiding = $this->factory->sale(['active' => true, 'displayInitialPrice' => false]);
        $over = $this->factory->sale(['displayInitialPrice' => false]);

        foreach ([[$over, $shown], [$showing, $shown], [$showing, $hidden], [$hiding, $hidden]] as [$sale, $product]) {
            $this->factory->saleProduct($sale, $product);
        }

        $rows = $this->rows(['id' => $shown->getId().','.$hidden->getId(), 'sale' => $showing->getId(), 'order' => 'id']);

        self::assertSame([1, 0], array_map(static fn (array $row): int => (int) $row['SHOW_ORIGINAL_PRICE'], $rows));
    }

    private function product(Category $category, array $overrides = []): Product
    {
        return $this->factory->product($category, $this->taxRule, $this->currency, $overrides + ['title' => 'Strict group by']);
    }

    private function placeIn(Product $product, Category $category, int $position): void
    {
        $link = ProductCategoryQuery::create()->filterByProductId($product->getId())->filterByCategoryId($category->getId())->findOne()
            ?? $this->factory->productCategory($product, $category);
        ProductCategoryQuery::create()
            ->filterByProductId($link->getProductId())
            ->filterByCategoryId($link->getCategoryId())
            ->update(['Position' => $position], $this->getPropelConnection());
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return list<array<string, mixed>>
     */
    private function rows(array $arguments): array
    {
        $rows = [];

        foreach ($this->getService(LoopExecutor::class)->execute('product', $arguments) as $row) {
            $rows[] = $row->getVarVal();
        }

        return $rows;
    }
}
