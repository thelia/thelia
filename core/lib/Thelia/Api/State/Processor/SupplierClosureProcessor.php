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
use ApiPlatform\State\ProcessorInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Thelia\Api\Bridge\Propel\Service\ApiResourcePropelTransformerService;
use Thelia\Api\Resource\SupplierClosure as SupplierClosureResource;
use Thelia\Domain\Purchasing\Exception\InvalidSupplierDataException;
use Thelia\Domain\Purchasing\Exception\SupplierNotFoundException;
use Thelia\Domain\Purchasing\Supplier\SupplierService;

/**
 * Adds or removes a closure of a supplier through the supplier service.
 */
final readonly class SupplierClosureProcessor implements ProcessorInterface
{
    public function __construct(
        private SupplierService $supplierService,
        private ApiResourcePropelTransformerService $transformer,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ?SupplierClosureResource
    {
        try {
            if ($operation instanceof Delete) {
                $this->supplierService->removeClosure((int) ($uriVariables['id'] ?? 0));

                return null;
            }

            if (!$data instanceof SupplierClosureResource || null === $data->getSupplier()?->getId() || null === $data->getStartsOn() || null === $data->getEndsOn()) {
                throw new UnprocessableEntityHttpException('A closure of a supplier, with its first and last day, is expected.');
            }

            self::assertDaysOfTheCalendar($context['request'] ?? null);
            $closure = $this->supplierService->addClosure(
                (int) $data->getSupplier()->getId(),
                \DateTimeImmutable::createFromMutable($data->getStartsOn()),
                \DateTimeImmutable::createFromMutable($data->getEndsOn()),
                $data->getLabel(),
            );
        } catch (SupplierNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        } catch (InvalidSupplierDataException $exception) {
            throw new UnprocessableEntityHttpException($exception->getField().': '.$exception->getMessage(), $exception);
        }

        /** @var SupplierClosureResource $resource */
        $resource = $this->transformer->modelToResource(SupplierClosureResource::class, $closure, $context);

        return $resource;
    }

    /**
     * Read from the body: a 31st of February is a 3rd of March once it is a date.
     *
     * @throws InvalidSupplierDataException
     */
    private static function assertDaysOfTheCalendar(mixed $request): void
    {
        $body = $request instanceof Request ? json_decode($request->getContent(), true) : null;

        foreach (\is_array($body) ? ['startsOn', 'endsOn'] : [] as $field) {
            $value = (string) ($body[$field] ?? '');
            $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

            if (false === $day || $day->format('Y-m-d') !== $value) {
                throw new InvalidSupplierDataException('A day such as 2027-01-31 is expected.', $field);
            }
        }
    }
}
