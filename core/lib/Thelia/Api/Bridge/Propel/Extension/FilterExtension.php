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
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Thelia\Api\Bridge\Propel\Filter\AbstractFilter;
use Thelia\Api\Bridge\Propel\Filter\FilterInterface;
use Thelia\Api\Bridge\Propel\Filter\OrderFilter;
use Thelia\Api\Bridge\Propel\MetaData\FilterParameterResourceMetadataCollectionFactory;

class FilterExtension implements QueryCollectionExtensionInterface
{
    private $filterLocator;

    public function __construct(
        #[AutowireLocator('thelia.api.propel.filter')]
        ServiceLocator $filterLocator,
    ) {
        $this->filterLocator = $filterLocator;
    }

    public function applyToCollection(ModelCriteria $query, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        $parameterFilters = $this->parameterFilters($operation);

        if ([] === ($operation?->getFilters() ?? []) && [] === $parameterFilters) {
            return;
        }

        $filters = [...$this->declaredFilters($operation), ...$parameterFilters];

        $context['filters'] ??= [];
        $orderFilters = [];

        foreach ($filters as $filter) {
            // Apply the OrderFilter after every other filter to avoid an edge case where OrderFilter would do a LEFT JOIN instead of an INNER JOIN
            if ($filter instanceof OrderFilter) {
                $orderFilters[] = $filter;
                continue;
            }

            $filter->apply($query, $resourceClass, $operation, $context);
        }

        foreach ($orderFilters as $orderFilter) {
            $orderFilter->apply($query, $resourceClass, $operation, $context);
        }

        if (\is_callable([$query, 'groupById'])) {
            $query->groupById();
        }
    }

    /**
     * The filters declared with `#[ApiFilter]`, the way modules still do.
     *
     * @return list<FilterInterface>
     */
    private function declaredFilters(?Operation $operation): array
    {
        $filters = [];

        foreach ($operation?->getFilters() ?? [] as $filterId) {
            $filter = $this->filterLocator->has($filterId) ? $this->filterLocator->get($filterId) : null;

            if ($filter instanceof FilterInterface) {
                $filters[] = $filter;
            }
        }

        return $filters;
    }

    /**
     * The filters declared as query parameters: one instance per filter, narrowed to the properties
     * its parameters name, as `#[ApiFilter(properties: [...])]` built it. A filter reads the whole
     * query and applies its keys in the order the query gives them, so `order[createdAt]` then
     * `order[ref]` sorts on the date first, whatever order the resource declares them in; and the
     * keys of one property (`id` and `id[]`, `createdAt[before]` and `createdAt[after]`) apply
     * their filter once.
     *
     * @return list<FilterInterface>
     */
    private function parameterFilters(?Operation $operation): array
    {
        /** @var array<string, array<string, mixed>|null> $properties */
        $properties = [];

        foreach ($operation?->getParameters() ?? [] as $parameter) {
            $declaration = $parameter->getExtraProperties()[FilterParameterResourceMetadataCollectionFactory::EXTRA_PROPERTY] ?? null;

            if (!\is_array($declaration) || !$this->filterLocator->has($declaration['id'])) {
                continue;
            }

            $id = $declaration['id'];

            if (null === $declaration['properties']) {
                $properties[$id] ??= null;
                continue;
            }

            $properties[$id] = ($properties[$id] ?? []) + $declaration['properties'];
        }

        $filters = [];

        foreach ($properties as $id => $filterProperties) {
            $filter = $this->filterLocator->get($id);

            if (!$filter instanceof FilterInterface) {
                continue;
            }

            if ($filter instanceof AbstractFilter && null !== $filterProperties) {
                $filter = $filter->withProperties($filterProperties);
            }

            $filters[] = $filter;
        }

        return $filters;
    }
}
