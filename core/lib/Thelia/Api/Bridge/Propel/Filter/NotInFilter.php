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

namespace Thelia\Api\Bridge\Propel\Filter;

use ApiPlatform\Metadata\Exception\InvalidArgumentException;
use ApiPlatform\Metadata\Operation;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\ActiveQuery\ModelCriteria;
use Thelia\Api\Bridge\Propel\Attribute\Relation;
use Thelia\Api\Bridge\Propel\FrontOperation;
use Thelia\Model\BrandQuery;
use Thelia\Model\CategoryQuery;
use Thelia\Model\ProductQuery;

class NotInFilter extends AbstractFilter
{
    public function apply(ModelCriteria $query, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        if (!isset($context['filters']['not_in']) || !\is_array($context['filters']['not_in'])) {
            parent::apply($query, $resourceClass, $operation, $context);

            return;
        }

        foreach ($context['filters']['not_in'] as $property => $value) {
            $this->filterProperty($this->denormalizePropertyName($property), $value, $query, $resourceClass, $operation, $context);
        }
    }

    protected function filterProperty(
        string $property,
        $value,
        ModelCriteria $query,
        string $resourceClass,
        ?Operation $operation = null,
        array $context = [],
    ): void {
        if (!isset($context['filters']['not_in']) || !$this->isPropertyEnabled($property, $resourceClass)) {
            return;
        }

        // A malformed value is the client's mistake: API Platform's own exception
        // makes it a 400, where a native one would surface as a server error.
        if (\is_string($value)) {
            try {
                $value = json_decode($value, true, 512, \JSON_THROW_ON_ERROR);
            } catch (\JsonException $exception) {
                throw new InvalidArgumentException(\sprintf('The "NotIn" filter expects a JSON array for the property "%s".', $property), 0, $exception);
            }
        }

        if (!\is_array($value)) {
            throw new InvalidArgumentException(\sprintf('The "NotIn" filter expects an array for the property "%s".', $property));
        }

        if (str_contains($property, '.')) {
            $this->excludeByRelation($query, $property, array_values($value), $resourceClass, FrontOperation::isPublicRead($operation, $context));

            return;
        }

        $fieldPath = $this->getPropertyQueryPath($query, $property, $context);
        $asColumns = array_map(
            static fn ($column) => str_replace('`', '', $column), $query->getAsColumns()
        );
        if (\in_array($fieldPath, $asColumns, true)) {
            $query->addUsingOperator(
                $fieldPath,
                1 === \count($value) ? $value[0] : $value,
                1 === \count($value) ? Criteria::NOT_EQUAL : Criteria::NOT_IN
            );

            return;
        }
        if (!property_exists($resourceClass, $property)) {
            throw new \RuntimeException(\sprintf('Property "%s" does not exist in class "%s".', $property, $resourceClass));
        }

        // addUsingOperator() ANDs the condition with the ones already set on the column
        // (price, stock...), where filterBy() would replace them.
        $query->addUsingOperator($fieldPath, $value, Criteria::NOT_IN);
    }

    /**
     * Leaves out the rows with at least one related row holding a value: a product of the
     * categories 1 and 2 is out when 1 is excluded, whatever the other filters join. On a
     * public read only an online category, brand or product counts, as in OfflineCatalogExtension.
     *
     * @param list<mixed> $values
     */
    private function excludeByRelation(ModelCriteria $query, string $property, array $values, string $resourceClass, bool $onlineOnly): void
    {
        $relations = explode('.', $property);
        $field = ucfirst(array_pop($relations));
        $related = $query;
        $joined = [];

        foreach ($relations as $index => $relation) {
            $attribute = (new \ReflectionProperty($resourceClass, $relation))->getAttributes(Relation::class)[0]->getArguments();
            $resourceClass = $attribute['targetResource'];
            $relationName = (new \ReflectionClass($resourceClass))->getShortName();

            if (!$related->getTableMap()->hasRelation($relationName)) {
                $relationName = $attribute['relationAlias'];
            }

            $related = 0 === $index ? $related->useNotExistsQuery($relationName) : $related->{'use'.$relationName.'Query'}();
            $joined[] = $related;
        }

        $related->filterBy($field, $values, Criteria::IN);

        if ($onlineOnly && ($related instanceof CategoryQuery || $related instanceof BrandQuery || $related instanceof ProductQuery)) {
            $related->filterByVisible(1);
        }

        foreach (array_reverse($joined) as $relatedQuery) {
            $relatedQuery->endUse();
        }
    }

    public function getDescription(string $resourceClass): array
    {
        $description = [];

        $filterProperties = $this->getProperties();

        if (null === $filterProperties) {
            return [];
        }

        foreach (array_keys($filterProperties) as $property) {
            $propertyName = $this->normalizePropertyName($property);
            $description[\sprintf('%s[%s]', 'not_in', $propertyName)] = [
                'property' => $propertyName,
                'type' => 'array',
                'required' => false,
                'description' => \sprintf('Exclude specified values for property "%s".', $propertyName),
                'schema' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'array',
                    ],
                ],
            ];
        }

        return $description;
    }
}
