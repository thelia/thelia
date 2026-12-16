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

namespace Thelia\Api\Bridge\Propel\MetaData;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Exception\InvalidArgumentException;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Parameter;
use ApiPlatform\Metadata\Parameters;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use ApiPlatform\OpenApi\Model\Parameter as OpenApiParameter;
use Psr\Container\ContainerInterface;
use Thelia\Api\Bridge\Propel\Filter\AbstractFilter;
use Thelia\Api\Bridge\Propel\Filter\FilterInterface;

/**
 * Lets a resource declare a filter of the bridge as a query parameter of its collections:
 *
 *     #[QueryParameter(key: 'title', filter: SearchFilter::class, property: 'title', filterContext: 'word_start')]
 *
 * One parameter stands for one public key the filter describes (`title`, `id[]`, `order[ref]`,
 * `createdAt[before]`...), for the property it filters (null for a filter that takes none) and the
 * strategy that `#[ApiFilter(properties: [...])]` gave it.
 *
 * The filters of the bridge read the query themselves, so the bridge applies them (FilterExtension)
 * and API Platform is only told what to publish: the OpenAPI parameter and the `hydra:search`
 * mapping the filter describes for that key, exactly as an `#[ApiFilter]` published it. The filter
 * moves to the extra properties of the parameter: left on it, API Platform would publish the whole
 * description of the filter once per parameter, and turn its schema into validation an
 * `#[ApiFilter]` never had.
 *
 * Runs before API Platform's own parameter factory, which then finds parameters without a filter.
 */
// openApiParameter() copies a rule of API Platform kept private (OpenApiFactory::getFilterParameter()); ApiContractSnapshotTest catches a divergence when API Platform is upgraded.
final readonly class FilterParameterResourceMetadataCollectionFactory implements ResourceMetadataCollectionFactoryInterface
{
    public const EXTRA_PROPERTY = 'thelia_filter';

    private const BUILTIN_SCHEMA_TYPES = [
        'int' => 'integer',
        'bool' => 'boolean',
        'float' => 'number',
        'string' => 'string',
        'array' => 'array',
        'object' => 'object',
    ];

    public function __construct(
        private ResourceMetadataCollectionFactoryInterface $decorated,
        private ContainerInterface $filterLocator,
    ) {
    }

    public function create(string $resourceClass): ResourceMetadataCollection
    {
        $resourceMetadataCollection = $this->decorated->create($resourceClass);

        foreach ($resourceMetadataCollection as $i => $resource) {
            $operations = $resource->getOperations();

            if (null === $operations) {
                continue;
            }

            foreach ($operations as $operationName => $operation) {
                $parameters = $operation->getParameters();

                if (!$parameters instanceof Parameters || 0 === \count($parameters)) {
                    continue;
                }

                $changed = false;
                $described = new Parameters();

                foreach ($parameters as $key => $parameter) {
                    $filter = $this->bridgeFilter($parameter);

                    if (!$filter instanceof FilterInterface) {
                        $described->add((string) $key, $parameter);
                        continue;
                    }

                    $changed = true;

                    // A filter narrows a collection: on any other operation, as with #[ApiFilter], it is neither read nor published.
                    if ($operation instanceof CollectionOperationInterface) {
                        $described->add((string) $key, $this->describe((string) $key, $parameter, $filter, $resourceClass, $operation));
                    }
                }

                if ($changed) {
                    $operations->add($operationName, $operation->withParameters($described));
                }
            }

            $resourceMetadataCollection[$i] = $resource->withOperations($operations);
        }

        return $resourceMetadataCollection;
    }

    private function bridgeFilter(Parameter $parameter): ?FilterInterface
    {
        $filterId = $parameter->getFilter();

        if (!\is_string($filterId) || !$this->filterLocator->has($filterId)) {
            return null;
        }

        $filter = $this->filterLocator->get($filterId);

        return $filter instanceof FilterInterface ? $filter : null;
    }

    private function describe(string $key, Parameter $parameter, FilterInterface $filter, string $resourceClass, Operation $operation): Parameter
    {
        $filterProperty = $parameter->getProperty();
        $filterProperties = null === $filterProperty ? null : [$filterProperty => $parameter->getFilterContext()];

        $parameter = $parameter
            ->withFilter(null)
            ->withExtraProperties([
                ...$parameter->getExtraProperties(),
                self::EXTRA_PROPERTY => ['id' => $parameter->getFilter(), 'properties' => $filterProperties],
            ]);

        // A parameter that only carries a filter reading the query on its own (no published key).
        if (false === $parameter->getOpenApi() && false === $parameter->getHydra()) {
            return $parameter;
        }

        if ($filter instanceof AbstractFilter && null !== $filterProperties) {
            $filter = $filter->withProperties($filterProperties);
        }

        $description = $filter->getDescription($resourceClass)[$key] ?? throw new InvalidArgumentException(\sprintf('The query parameter "%s" of the "%s" operation is no key the filter %s describes for the property "%s".', $key, $operation->getName() ?? $operation->getShortName(), $parameter->getExtraProperties()[self::EXTRA_PROPERTY]['id'], $filterProperty ?? ''));

        if (null !== ($publicProperty = $description['property'] ?? $filterProperty)) {
            $parameter = $parameter->withProperty((string) $publicProperty);
        }

        return $parameter
            ->withRequired((bool) ($description['required'] ?? false))
            ->withDescription((string) ($description['description'] ?? ''))
            ->withOpenApi($parameter->getOpenApi() ?? $this->openApiParameter($key, $description));
    }

    /**
     * The OpenAPI parameter an `#[ApiFilter]` publishes for one key of its description.
     *
     * @param array<string, mixed> $description
     */
    private function openApiParameter(string $name, array $description): OpenApiParameter
    {
        $schema = $description['schema'] ?? [];
        $type = $description['type'] ?? null;

        if (\is_string($type) && isset(self::BUILTIN_SCHEMA_TYPES[$type]) && !isset($schema['type'])) {
            $schema += ($description['is_collection'] ?? false)
                ? ['type' => 'array', 'items' => ['type' => self::BUILTIN_SCHEMA_TYPES[$type]]]
                : ['type' => self::BUILTIN_SCHEMA_TYPES[$type]];
        }

        $schema['type'] ??= 'string';

        $isArraySchema = 'array' === $schema['type'];
        $style = $isArraySchema && \in_array($type, ['array', 'object'], true) ? 'deepObject' : 'form';

        $parameter = new OpenApiParameter(
            name: $name,
            in: 'query',
            style: $style,
            explode: $isArraySchema ? (bool) ($description['is_collection'] ?? false) : false,
        );

        if ('' !== ($text = (string) ($description['description'] ?? ''))) {
            $parameter = $parameter->withDescription($text);
        }

        if (true === ($description['required'] ?? false)) {
            $parameter = $parameter->withRequired(true);
        }

        return $parameter->withSchema($schema);
    }
}
