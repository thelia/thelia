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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Thelia\Api\Bridge\Propel\Service\ApiResourcePropelTransformerService;
use Thelia\Api\Resource\Supplier as SupplierResource;
use Thelia\Api\Security\PurchasePriceVoter;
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
        private AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ?SupplierResource
    {
        $id = (int) ($uriVariables['id'] ?? 0);

        // The minimum and the free shipping amounts are commercial terms, under the right on the
        // purchase prices: the serializer drops them, and saying so beats a 200 that kept them.
        $request = $context['request'] ?? null;

        if ($request instanceof Request && self::sendsCommercialTerms($request) && !$this->authorizationChecker->isGranted(PurchasePriceVoter::UPDATE)) {
            throw new AccessDeniedHttpException('Writing the minimum or the free shipping amount needs the update right on the purchase prices.');
        }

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

    private static function sendsCommercialTerms(Request $request): bool
    {
        try {
            $body = json_decode($request->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return false;
        }

        return \is_array($body) && (\array_key_exists('minimumOrderAmount', $body) || \array_key_exists('freeShippingAmount', $body));
    }

    private static function sendingMode(?string $asked): SupplierSendingMode
    {
        if (null === $asked) {
            return SupplierSendingMode::Manual;
        }

        return SupplierSendingMode::tryFrom($asked)
            ?? throw new InvalidSupplierDataException(\sprintf('"%s" is not a sending mode: %s.', $asked, implode(', ', SupplierResource::sendingModes())), 'sendingMode');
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
            sendingMode: self::sendingMode($data->getSendingMode()),
            sendingTime: $data->getSendingTime(),
        );
    }
}
