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
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Thelia\Api\Bridge\Propel\Service\ApiResourcePropelTransformerService;
use Thelia\Api\Resource\Supplier as SupplierResource;
use Thelia\Domain\Purchasing\Enum\SupplierSendingMode;
use Thelia\Domain\Purchasing\Exception\InvalidSupplierDataException;
use Thelia\Domain\Purchasing\Exception\SupplierHasOrdersException;
use Thelia\Domain\Purchasing\Exception\SupplierNotFoundException;
use Thelia\Domain\Purchasing\Supplier\SupplierData;
use Thelia\Domain\Purchasing\Supplier\SupplierService;
use Thelia\Model\SupplierQuery;

/**
 * Writes a supplier through the supplier service.
 */
final readonly class SupplierProcessor implements ProcessorInterface
{
    public function __construct(
        private SupplierService $supplierService,
        private ApiResourcePropelTransformerService $transformer,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ?SupplierResource
    {
        $id = (int) ($uriVariables['id'] ?? 0);

        try {
            if ($operation instanceof Delete) {
                $this->supplierService->delete($id);

                return null;
            }

            if (!$data instanceof SupplierResource) {
                throw new UnprocessableEntityHttpException('A supplier is expected.');
            }

            $supplierData = self::supplierData($data);
            $supplier = $operation instanceof Post
                ? $this->supplierService->create($supplierData)
                : $this->supplierService->update($id, $supplierData);
        } catch (SupplierNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        } catch (SupplierHasOrdersException $exception) {
            throw new ConflictHttpException($exception->getMessage(), $exception);
        } catch (InvalidSupplierDataException $exception) {
            throw new UnprocessableEntityHttpException($exception->getField().': '.$exception->getMessage(), $exception);
        }

        /** @var SupplierResource $resource */
        $resource = $this->transformer->modelToResource(SupplierResource::class, SupplierQuery::create()->findPk($supplier->getId()) ?? $supplier, $context);

        return $resource;
    }

    private static function supplierData(SupplierResource $data): SupplierData
    {
        return new SupplierData(
            name: (string) $data->getName(),
            active: false !== $data->getActive(),
            orderEmail: $data->getOrderEmail(),
            address1: $data->getAddress1(),
            address2: $data->getAddress2(),
            zipcode: $data->getZipcode(),
            city: $data->getCity(),
            countryId: $data->getCountryId(),
            phone: $data->getPhone(),
            currencyId: $data->getCurrencyId(),
            leadTimeDays: $data->getLeadTimeDays(),
            minimumOrderAmount: $data->getMinimumOrderAmount(),
            freeShippingAmount: $data->getFreeShippingAmount(),
            paymentTerms: $data->getPaymentTerms(),
            note: $data->getNote(),
            sendingMode: SupplierSendingMode::fromStored($data->getSendingMode()),
        );
    }
}
