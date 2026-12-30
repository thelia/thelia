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
use Thelia\Api\Bridge\Propel\FrontOperation;
use Thelia\Api\Resource\BrandDocument;
use Thelia\Api\Resource\BrandImage;
use Thelia\Api\Resource\CategoryDocument;
use Thelia\Api\Resource\CategoryImage;
use Thelia\Api\Resource\ContentDocument;
use Thelia\Api\Resource\ContentImage;
use Thelia\Api\Resource\FolderDocument;
use Thelia\Api\Resource\FolderImage;
use Thelia\Api\Resource\ModuleImage;
use Thelia\Api\Resource\ProductDocument;
use Thelia\Api\Resource\ProductImage;
use Thelia\Api\Resource\ProductSaleElementsProductImage;
use Thelia\Model\Map\BrandDocumentTableMap;
use Thelia\Model\Map\BrandImageTableMap;
use Thelia\Model\Map\CategoryDocumentTableMap;
use Thelia\Model\Map\CategoryImageTableMap;
use Thelia\Model\Map\ContentDocumentTableMap;
use Thelia\Model\Map\ContentImageTableMap;
use Thelia\Model\Map\FolderDocumentTableMap;
use Thelia\Model\Map\FolderImageTableMap;
use Thelia\Model\Map\ModuleImageTableMap;
use Thelia\Model\Map\ProductDocumentTableMap;
use Thelia\Model\Map\ProductImageTableMap;
use Thelia\Model\Map\ProductSaleElementsProductImageTableMap;
use Thelia\Model\Map\ProductVideoTableMap;

/**
 * Keeps the public API to the images and the documents the shop shows.
 *
 * An image or a document the merchant hid is not served, neither its description nor its
 * file, whatever `visible` filter the caller passes. The link between a sale element and an
 * image follows the image. The videos of a product follow the same rule in
 * `ProductVideoVisibilityExtension`: an image hidden from the gallery but chosen as the poster
 * of a video the shop shows is on the page with it, so its own address still answers.
 *
 * The reads a template makes in-process (`resources()`, see FrontOperation::isPublicRead())
 * are left alone, as in `OfflineCatalogExtension`, and so are the admin endpoints.
 */
final readonly class HiddenFileExtension implements QueryCollectionExtensionInterface, QueryItemExtensionInterface
{
    private const array VISIBLE_COLUMNS = [
        BrandDocument::class => BrandDocumentTableMap::COL_VISIBLE,
        BrandImage::class => BrandImageTableMap::COL_VISIBLE,
        CategoryDocument::class => CategoryDocumentTableMap::COL_VISIBLE,
        CategoryImage::class => CategoryImageTableMap::COL_VISIBLE,
        ContentDocument::class => ContentDocumentTableMap::COL_VISIBLE,
        ContentImage::class => ContentImageTableMap::COL_VISIBLE,
        FolderDocument::class => FolderDocumentTableMap::COL_VISIBLE,
        FolderImage::class => FolderImageTableMap::COL_VISIBLE,
        ModuleImage::class => ModuleImageTableMap::COL_VISIBLE,
        ProductDocument::class => ProductDocumentTableMap::COL_VISIBLE,
        ProductImage::class => ProductImageTableMap::COL_VISIBLE,
    ];

    public function applyToCollection(ModelCriteria $query, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        if (FrontOperation::isPublicRead($operation, $context)) {
            $this->keepWhatIsShown($query, $resourceClass);
        }
    }

    public function applyToItem(ModelCriteria $query, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        // An address named in the body of a write is resolved, not served.
        if (true === ($context['fetch_data'] ?? false) || !FrontOperation::isPublicRead($operation, $context)) {
            return;
        }

        if (ProductImage::class === $resourceClass) {
            $query->where(\sprintf(
                '(%s = 1 OR %s IN (SELECT %s FROM %s WHERE %s = 1))',
                ProductImageTableMap::COL_VISIBLE,
                ProductImageTableMap::COL_ID,
                ProductVideoTableMap::COL_THUMBNAIL_IMAGE_ID,
                ProductVideoTableMap::TABLE_NAME,
                ProductVideoTableMap::COL_VISIBLE,
            ));

            return;
        }

        $this->keepWhatIsShown($query, $resourceClass);
    }

    private function keepWhatIsShown(ModelCriteria $query, string $resourceClass): void
    {
        if (isset(self::VISIBLE_COLUMNS[$resourceClass])) {
            $query->where(\sprintf('%s = 1', self::VISIBLE_COLUMNS[$resourceClass]));
        }

        if (ProductSaleElementsProductImage::class === $resourceClass) {
            $query->where(\sprintf(
                '%s IN (SELECT %s FROM %s WHERE %s = 1)',
                ProductSaleElementsProductImageTableMap::COL_PRODUCT_IMAGE_ID,
                ProductImageTableMap::COL_ID,
                ProductImageTableMap::TABLE_NAME,
                ProductImageTableMap::COL_VISIBLE,
            ));
        }
    }
}
