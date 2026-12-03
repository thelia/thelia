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

use Propel\Runtime\ActiveQuery\Criteria;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Thelia\Api\Bridge\Propel\Event\CollectionModelsLoadedEvent;
use Thelia\Api\Bridge\Propel\Event\ModelToResourceEvent;
use Thelia\Api\Resource\Product as ProductResource;
use Thelia\Api\Resource\ProductSaleElements as ProductSaleElementsResource;
use Thelia\Domain\Catalog\Quantity\InvalidQuantityRuleException;
use Thelia\Domain\Catalog\Quantity\QuantityRuleResolver;
use Thelia\Domain\Sale\CurrentCustomerProvider;
use Thelia\Model\Product;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsQuery;

class EffectiveQuantityRuleListener implements EventSubscriberInterface
{
    public function __construct(
        private readonly QuantityRuleResolver $quantityRuleResolver,
        private readonly CurrentCustomerProvider $currentCustomerProvider,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Reads the rules of the customer for a whole page before its members are transformed:
     * a page of combinations as is, a page of products through the combinations it shows.
     */
    public function warm(CollectionModelsLoadedEvent $event): void
    {
        if (!EffectivePriceListener::isFrontRead($event->getContext())) {
            return;
        }

        $productIdBySaleElementsId = [];
        $productIds = [];
        $showsSaleElements = [] !== array_intersect([ProductResource::GROUP_FRONT_READ, ProductResource::GROUP_FRONT_READ_SINGLE], (array) ($event->getContext()['groups'] ?? []));

        foreach ($event->getModels() as $model) {
            if ($model instanceof ProductSaleElements) {
                $productIdBySaleElementsId[(int) $model->getId()] = (int) $model->getProductId();
            } elseif ($showsSaleElements && $model instanceof Product) {
                $productIds[] = (int) $model->getId();
            }
        }

        if ([] === $productIdBySaleElementsId && [] === $productIds) {
            return;
        }

        $customer = $this->currentCustomerProvider->getCurrentCustomer();

        if (!$this->quantityRuleResolver->hasRulesFor($customer)) {
            return;
        }

        if ([] !== $productIds) {
            /** @var list<array{Id: int|string, ProductId: int|string}> $rows */
            $rows = ProductSaleElementsQuery::create()
                ->filterByProductId($productIds, Criteria::IN)
                ->select(['Id', 'ProductId'])
                ->find()
                ->getData();

            foreach ($rows as $row) {
                $productIdBySaleElementsId[(int) $row['Id']] = (int) $row['ProductId'];
            }
        }

        $this->quantityRuleResolver->preload($productIdBySaleElementsId, $customer);
    }

    public function applyEffectiveQuantityRule(ModelToResourceEvent $modelToResourceEvent): void
    {
        $resource = $modelToResourceEvent->getResource();

        if (!$resource instanceof ProductSaleElementsResource || !EffectivePriceListener::isFrontRead($modelToResourceEvent->getContext())) {
            return;
        }

        $model = $resource->getPropelModel();

        if (!$model instanceof ProductSaleElements) {
            return;
        }

        try {
            $resource->applyQuantityRule($this->quantityRuleResolver->ruleFor($model, $this->currentCustomerProvider->getCurrentCustomer()));
        } catch (InvalidQuantityRuleException $exception) {
            $this->logger?->warning('The quantity rule of a combination cannot be read.', [
                'product_sale_elements_id' => $model->getId(),
                'reason' => $exception->getMessage(),
            ]);
        }
    }

    public static function getSubscribedEvents(): array
    {
        return [
            CollectionModelsLoadedEvent::class => 'warm',
            ModelToResourceEvent::AFTER_TRANSFORM => [
                ['applyEffectiveQuantityRule', -10],
            ],
        ];
    }
}
