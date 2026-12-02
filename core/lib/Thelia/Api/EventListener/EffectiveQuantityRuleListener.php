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

use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Thelia\Api\Bridge\Propel\Event\ModelToResourceEvent;
use Thelia\Api\Resource\ProductSaleElements as ProductSaleElementsResource;
use Thelia\Domain\Catalog\Quantity\InvalidQuantityRuleException;
use Thelia\Domain\Catalog\Quantity\QuantityRuleResolver;
use Thelia\Domain\Sale\CurrentCustomerProvider;
use Thelia\Model\ProductSaleElements;

class EffectiveQuantityRuleListener implements EventSubscriberInterface
{
    public function __construct(
        private readonly QuantityRuleResolver $quantityRuleResolver,
        private readonly CurrentCustomerProvider $currentCustomerProvider,
        private readonly ?LoggerInterface $logger = null,
    ) {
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
            ModelToResourceEvent::AFTER_TRANSFORM => [
                ['applyEffectiveQuantityRule', -10],
            ],
        ];
    }
}
