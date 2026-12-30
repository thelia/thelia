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

namespace Thelia\Api\Bridge\Propel\Extension;

use ApiPlatform\Metadata\Operation;
use Propel\Runtime\ActiveQuery\ModelCriteria;
use Thelia\Api\Bridge\Propel\Filter\CustomFilters\Filters\SelectedValuesTrait;
use Thelia\Api\Bridge\Propel\FrontOperation;
use Thelia\Api\Resource\AttributeCombination;
use Thelia\Api\Resource\Brand;
use Thelia\Api\Resource\BrandDocument;
use Thelia\Api\Resource\BrandImage;
use Thelia\Api\Resource\Category;
use Thelia\Api\Resource\CategoryDocument;
use Thelia\Api\Resource\CategoryImage;
use Thelia\Api\Resource\FeatureProduct;
use Thelia\Api\Resource\Product;
use Thelia\Api\Resource\ProductAssociatedContent;
use Thelia\Api\Resource\ProductCategory;
use Thelia\Api\Resource\ProductDocument;
use Thelia\Api\Resource\ProductImage;
use Thelia\Api\Resource\ProductPrice;
use Thelia\Api\Resource\ProductSaleElements;
use Thelia\Api\Resource\ProductSaleElementsProductImage;
use Thelia\Model\Map\AttributeCombinationTableMap;
use Thelia\Model\Map\BrandDocumentTableMap;
use Thelia\Model\Map\BrandImageTableMap;
use Thelia\Model\Map\BrandTableMap;
use Thelia\Model\Map\CategoryDocumentTableMap;
use Thelia\Model\Map\CategoryImageTableMap;
use Thelia\Model\Map\CategoryTableMap;
use Thelia\Model\Map\FeatureProductTableMap;
use Thelia\Model\Map\ProductAssociatedContentTableMap;
use Thelia\Model\Map\ProductCategoryTableMap;
use Thelia\Model\Map\ProductDocumentTableMap;
use Thelia\Model\Map\ProductImageTableMap;
use Thelia\Model\Map\ProductPriceTableMap;
use Thelia\Model\Map\ProductSaleElementsProductImageTableMap;
use Thelia\Model\Map\ProductSaleElementsTableMap;
use Thelia\Model\Map\ProductTableMap;

/**
 * Keeps the public API to the products, the categories and the brands that are online.
 *
 * A row taken offline is hidden, whatever `visible` filter the caller passes: the filter is
 * the caller's, this rule is the shop's. The rule is the one of the pages of the shop: only
 * the row's own `visible` counts, so an online category under an offline parent stays
 * reachable, as its page does. What hangs from a row follows it (sale elements, prices,
 * combinations, images, documents, feature values, links), and so does a filter that
 * names it. The relations a resource embeds are pruned by `OfflineCatalogLinksListener`.
 *
 * The reads a template makes in-process (`resources()`, see FrontOperation::isPublicRead())
 * are left alone: the order history and the cart of a customer show the image of a product
 * the shop no longer sells, through these very paths. So are the admin endpoints.
 */
final readonly class OfflineCatalogExtension implements QueryCollectionExtensionInterface, QueryItemExtensionInterface
{
    use SelectedValuesTrait;

    /** The columns that name a product, a category or a brand, by resource. */
    private const array PRODUCT_COLUMNS = [
        Product::class => ProductTableMap::COL_ID,
        ProductSaleElements::class => ProductSaleElementsTableMap::COL_PRODUCT_ID,
        ProductCategory::class => ProductCategoryTableMap::COL_PRODUCT_ID,
        ProductImage::class => ProductImageTableMap::COL_PRODUCT_ID,
        ProductDocument::class => ProductDocumentTableMap::COL_PRODUCT_ID,
        FeatureProduct::class => FeatureProductTableMap::COL_PRODUCT_ID,
        ProductAssociatedContent::class => ProductAssociatedContentTableMap::COL_PRODUCT_ID,
    ];

    private const array CATEGORY_COLUMNS = [
        Category::class => CategoryTableMap::COL_ID,
        ProductCategory::class => ProductCategoryTableMap::COL_CATEGORY_ID,
        CategoryImage::class => CategoryImageTableMap::COL_CATEGORY_ID,
        CategoryDocument::class => CategoryDocumentTableMap::COL_CATEGORY_ID,
    ];

    private const array BRAND_COLUMNS = [
        Brand::class => BrandTableMap::COL_ID,
        BrandImage::class => BrandImageTableMap::COL_BRAND_ID,
        BrandDocument::class => BrandDocumentTableMap::COL_BRAND_ID,
    ];

    /** The resources that reach their product through its sale element. */
    private const array SALE_ELEMENT_COLUMNS = [
        ProductPrice::class => ProductPriceTableMap::COL_PRODUCT_SALE_ELEMENTS_ID,
        AttributeCombination::class => AttributeCombinationTableMap::COL_PRODUCT_SALE_ELEMENTS_ID,
        ProductSaleElementsProductImage::class => ProductSaleElementsProductImageTableMap::COL_PRODUCT_SALE_ELEMENTS_ID,
    ];

    public function applyToCollection(ModelCriteria $query, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        if (!FrontOperation::isPublicRead($operation, $context)) {
            return;
        }

        $this->scopeToWhatIsOnline($query, $resourceClass);
        $this->scopeTheFilteredLinksToWhatIsOnline($query, $resourceClass, $context['filters'] ?? []);
    }

    public function applyToItem(ModelCriteria $query, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        // An address named in the body of a write is resolved, not served: the cart answers for
        // the product a line names, and a line sent back whole keeps the one it holds.
        if (true === ($context['fetch_data'] ?? false)) {
            return;
        }

        if (FrontOperation::isPublicRead($operation, $context)) {
            $this->scopeToWhatIsOnline($query, $resourceClass);
        }
    }

    private function scopeToWhatIsOnline(ModelCriteria $query, string $resourceClass): void
    {
        if (isset(self::PRODUCT_COLUMNS[$resourceClass])) {
            $query->where(self::onlineProductClause(self::PRODUCT_COLUMNS[$resourceClass]));
        }

        if (isset(self::CATEGORY_COLUMNS[$resourceClass])) {
            $query->where(self::onlineCategoryClause(self::CATEGORY_COLUMNS[$resourceClass]));
        }

        if (isset(self::BRAND_COLUMNS[$resourceClass])) {
            $query->where(self::onlineBrandClause(self::BRAND_COLUMNS[$resourceClass]));
        }

        if (isset(self::SALE_ELEMENT_COLUMNS[$resourceClass])) {
            $query->where(\sprintf(
                '%s IN (SELECT %s FROM %s WHERE %s)',
                self::SALE_ELEMENT_COLUMNS[$resourceClass],
                ProductSaleElementsTableMap::COL_ID,
                ProductSaleElementsTableMap::TABLE_NAME,
                self::onlineProductClause(ProductSaleElementsTableMap::COL_PRODUCT_ID),
            ));
        }
    }

    /**
     * A filter through a link names a row too: the joined link is held to the online rows,
     * under the alias the search filter gives it. An empty filter names nothing.
     *
     * @param array<string, mixed> $filters
     */
    private function scopeTheFilteredLinksToWhatIsOnline(ModelCriteria $query, string $resourceClass, array $filters): void
    {
        if (Brand::class === $resourceClass && self::namesARow($filters['products.id'] ?? null)) {
            $query->where(self::onlineProductClause('brand_products.id'));
        }

        if (Product::class !== $resourceClass) {
            return;
        }

        if (self::namesARow($filters['productCategories.category.id'] ?? null)) {
            $query->where(self::onlineCategoryClause('product_productcategories.category_id'));
        }

        if (self::namesARow($filters['brand.id'] ?? null)) {
            $query->where(self::onlineBrandClause(ProductTableMap::COL_BRAND_ID));
        }

        self::scopeTheSelectedFacetsToWhatIsOnline($query, $filters['tfilters'] ?? null);
    }

    /**
     * The same for the category and the brand a facet selects, for the products and for the
     * facets that describe them. The category filter joins its link once a category is selected.
     */
    public static function scopeTheSelectedFacetsToWhatIsOnline(ModelCriteria $query, mixed $selection): void
    {
        if (!\is_array($selection)) {
            return;
        }

        if (self::namesARow($selection['category'] ?? null)) {
            $query->where(self::onlineCategoryClause(ProductCategoryTableMap::COL_CATEGORY_ID));
        }

        if (self::namesARow($selection['brand'] ?? null)) {
            $query->where(self::onlineBrandClause(ProductTableMap::COL_BRAND_ID));
        }
    }

    private static function namesARow(mixed $value): bool
    {
        // A facet may select several values in one string.
        return [] !== (new self())->flattenSelectedValues(\is_string($value) ? explode(',', $value) : $value);
    }

    private static function onlineProductClause(string $column): string
    {
        return self::onlineClause($column, ProductTableMap::COL_ID, ProductTableMap::TABLE_NAME, ProductTableMap::COL_VISIBLE);
    }

    private static function onlineCategoryClause(string $column): string
    {
        return self::onlineClause($column, CategoryTableMap::COL_ID, CategoryTableMap::TABLE_NAME, CategoryTableMap::COL_VISIBLE);
    }

    private static function onlineBrandClause(string $column): string
    {
        return self::onlineClause($column, BrandTableMap::COL_ID, BrandTableMap::TABLE_NAME, BrandTableMap::COL_VISIBLE);
    }

    private static function onlineClause(string $column, string $idColumn, string $table, string $visibleColumn): string
    {
        // The row itself is read on its own column, a row that names it through a subquery:
        // the eager loading extension may already join the table.
        return $column === $idColumn
            ? \sprintf('%s = 1', $visibleColumn)
            : \sprintf('%s IN (SELECT %s FROM %s WHERE %s = 1)', $column, $idColumn, $table, $visibleColumn);
    }
}
