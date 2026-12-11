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

namespace Thelia\Api\State\Processor;

use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Post;
use ApiPlatform\State\ProcessorInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Thelia\Api\Bridge\Propel\Service\ApiResourcePropelTransformerService;
use Thelia\Api\Resource\ProductSaleElementsSupplier as LinkResource;
use Thelia\Domain\Purchasing\Exception\InvalidSupplierDataException;
use Thelia\Domain\Purchasing\Exception\SupplierAlreadyLinkedException;
use Thelia\Domain\Purchasing\Exception\SupplierLinkNotFoundException;
use Thelia\Domain\Purchasing\Exception\SupplierNotFoundException;
use Thelia\Domain\Purchasing\Supplier\SupplierLinkData;
use Thelia\Domain\Purchasing\Supplier\SupplierLinkService;
use Thelia\Model\ProductSaleElementsSupplierQuery;

/**
 * Writes a link between a product sale element and a supplier through the link service, which
 * makes the first supplier of a sale element its main one and never leaves two. The supplier
 * and the sale element of a link are chosen at its creation and never changed.
 */
final readonly class ProductSaleElementsSupplierProcessor implements ProcessorInterface
{
    public function __construct(
        private SupplierLinkService $linkService,
        private ApiResourcePropelTransformerService $transformer,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ?LinkResource
    {
        $id = (int) ($uriVariables['id'] ?? 0);

        try {
            if ($operation instanceof Delete) {
                $this->linkService->detach($id);

                return null;
            }

            if (!$data instanceof LinkResource) {
                throw new UnprocessableEntityHttpException('A supplier link is expected.');
            }

            $linkData = new SupplierLinkData(
                supplierRef: $data->getSupplierRef(),
                price: $data->getPrice(),
                packQuantity: $data->getPackQuantity(),
                minimumQuantity: $data->getMinimumQuantity(),
                leadTimeDays: $data->getLeadTimeDays(),
                doNotReorder: true === $data->getDoNotReorder(),
            );

            if ($operation instanceof Post) {
                $supplierId = $data->getSupplier()?->getId();
                $saleElementsId = $data->getProductSaleElements()?->getId();

                if (null === $supplierId || null === $saleElementsId) {
                    throw new UnprocessableEntityHttpException('A supplier and a product sale element are expected.');
                }

                $link = $this->linkService->attach((int) $supplierId, (int) $saleElementsId, $linkData);
            } else {
                $existing = ProductSaleElementsSupplierQuery::create()->findPk($id) ?? throw new NotFoundHttpException('Supplier link not found.');

                if ((null !== $data->getSupplier()?->getId() && (int) $data->getSupplier()->getId() !== (int) $existing->getSupplierId())
                    || (null !== $data->getProductSaleElements()?->getId() && (int) $data->getProductSaleElements()->getId() !== (int) $existing->getProductSaleElementsId())) {
                    throw new UnprocessableEntityHttpException('The supplier and the product sale element of a link cannot be changed.');
                }

                $link = $this->linkService->update($id, $linkData);
            }

            if (true === $data->getIsMain()) {
                $this->linkService->makeMain((int) $link->getId());
            }
        } catch (SupplierNotFoundException|SupplierLinkNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        } catch (SupplierAlreadyLinkedException $exception) {
            throw new UnprocessableEntityHttpException($exception->getMessage(), $exception);
        } catch (InvalidSupplierDataException $exception) {
            throw new UnprocessableEntityHttpException($exception->getField().': '.$exception->getMessage(), $exception);
        }

        /** @var LinkResource $resource */
        $resource = $this->transformer->modelToResource(LinkResource::class, ProductSaleElementsSupplierQuery::create()->findPk($link->getId()) ?? $link, $context);

        return $resource;
    }
}
