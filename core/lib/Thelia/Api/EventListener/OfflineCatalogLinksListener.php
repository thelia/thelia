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

namespace Thelia\Api\EventListener;

use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Thelia\Api\Bridge\Propel\Event\ModelToResourceEvent;
use Thelia\Api\Bridge\Propel\FrontOperation;
use Thelia\Api\Resource\Product;
use Thelia\Api\Resource\ProductCategory;
use Thelia\Api\Resource\ProductSaleElements;
use Thelia\Api\Resource\PropelResourceInterface;
use Thelia\Api\Resource\Sale;

/**
 * Keeps the relations a public read embeds to the catalog that is online: the categories
 * and the brand of a product, the maker of a sale element, the products of a
 * sale.
 *
 * `OfflineCatalogExtension` closes the endpoints; the relations are read from the model,
 * outside any query it could narrow. Reads only: the resource a write is built from must
 * keep what is stored.
 */
final readonly class OfflineCatalogLinksListener implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [
            ModelToResourceEvent::AFTER_TRANSFORM => [['keepWhatIsOnline', 0]],
        ];
    }

    public function keepWhatIsOnline(ModelToResourceEvent $event): void
    {
        $context = $event->getContext();
        $operation = $context['operation'] ?? null;

        if (!($operation instanceof Get || $operation instanceof GetCollection) || !FrontOperation::isPublicRead($operation, $context)) {
            return;
        }

        $resource = $event->getResource();

        if ($resource instanceof Product) {
            $resource->setProductCategories(array_values(array_filter(
                $resource->getProductCategories(),
                static fn (mixed $link): bool => !$link instanceof ProductCategory || !isset($link->category) || self::isOnline($link->category),
            )));

            if (!self::isOnline($resource->brand)) {
                $resource->brand = null;
            }

            return;
        }

        if ($resource instanceof ProductSaleElements && !self::isOnline($resource->manufacturerBrand)) {
            $resource->manufacturerBrand = null;

            return;
        }

        if ($resource instanceof Sale) {
            $resource->keepOnlineProducts();
        }
    }

    private static function isOnline(?PropelResourceInterface $resource): bool
    {
        $model = $resource?->getPropelModel();

        return null === $model || !method_exists($model, 'getVisible') || 1 === (int) $model->getVisible();
    }
}
