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
use Thelia\Api\Resource\SupplierContact as SupplierContactResource;
use Thelia\Domain\Purchasing\Exception\InvalidSupplierDataException;
use Thelia\Domain\Purchasing\Exception\SupplierNotFoundException;
use Thelia\Domain\Purchasing\Supplier\SupplierContactData;
use Thelia\Domain\Purchasing\Supplier\SupplierService;
use Thelia\Model\SupplierContactQuery;

/**
 * Writes a contact of a supplier through the supplier service. A contact stays with the
 * supplier it was created for.
 */
final readonly class SupplierContactProcessor implements ProcessorInterface
{
    public function __construct(
        private SupplierService $supplierService,
        private ApiResourcePropelTransformerService $transformer,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ?SupplierContactResource
    {
        $id = isset($uriVariables['id']) ? (int) $uriVariables['id'] : null;

        try {
            if ($operation instanceof Delete) {
                $this->supplierService->removeContact((int) $id);

                return null;
            }

            if (!$data instanceof SupplierContactResource || null === $data->getSupplier()?->getId()) {
                throw new UnprocessableEntityHttpException('A contact of a supplier is expected.');
            }

            $supplierId = (int) $data->getSupplier()->getId();

            if (!$operation instanceof Post) {
                $existing = SupplierContactQuery::create()->findPk((int) $id) ?? throw new NotFoundHttpException('Contact not found.');
                $supplierId = (int) $existing->getSupplierId();
            }

            $contact = $this->supplierService->saveContact(
                $supplierId,
                $operation instanceof Post ? null : $id,
                new SupplierContactData((string) $data->getName(), $data->getRole(), $data->getEmail(), $data->getPhone(), $data->getPosition()),
            );
        } catch (SupplierNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        } catch (InvalidSupplierDataException $exception) {
            throw new UnprocessableEntityHttpException($exception->getField().': '.$exception->getMessage(), $exception);
        }

        /** @var SupplierContactResource $resource */
        $resource = $this->transformer->modelToResource(SupplierContactResource::class, $contact, $context);

        return $resource;
    }
}
