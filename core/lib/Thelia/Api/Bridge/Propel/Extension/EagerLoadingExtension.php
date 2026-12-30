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

use ApiPlatform\Metadata\Exception\RuntimeException;
use ApiPlatform\Metadata\Operation;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\ActiveQuery\ModelCriteria;
use Symfony\Component\Serializer\Annotation\Groups;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Thelia\Api\Bridge\Propel\Attribute\Relation;
use Thelia\Api\Resource\I18n;
use Thelia\Api\Resource\TranslatableResourceInterface;
use Thelia\Model\Lang;

final readonly class EagerLoadingExtension implements QueryCollectionExtensionInterface, QueryItemExtensionInterface
{
    /** MySQL and MariaDB refuse a query joining more tables than this, the base table included. */
    private const int MAX_JOINED_TABLES = 61;

    public function __construct(
        private int $maxJoins = 30,
    ) {
    }

    public function applyToCollection(ModelCriteria $query, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        $this->apply($query, $resourceClass, $operation, $context);
    }

    public function applyToItem(ModelCriteria $query, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        $this->apply($query, $resourceClass, $operation, $context);
    }

    public function apply(ModelCriteria $query, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        $options = [];

        if (!isset($context['groups']) && !isset($context['attributes'])) {
            $contextType = isset($context['api_denormalize']) ? 'denormalization_context' : 'normalization_context';

            if ($operation instanceof Operation) {
                $context += 'denormalization_context' === $contextType ? ($operation->getDenormalizationContext() ?? []) : ($operation->getNormalizationContext() ?? []);
            }
        }

        if (empty($context[AbstractNormalizer::GROUPS]) && !isset($context[AbstractNormalizer::ATTRIBUTES])) {
            return;
        }

        if (!empty($context[AbstractNormalizer::GROUPS])) {
            $options['serializer_groups'] = (array) $context[AbstractNormalizer::GROUPS];
        }

        if ($operation && $normalizationGroups = $operation->getNormalizationContext()['groups'] ?? null) {
            $options['normalization_groups'] = $normalizationGroups;
        }

        if ($operation && $denormalizationGroups = $operation->getDenormalizationContext()['groups'] ?? null) {
            $options['denormalization_groups'] = $denormalizationGroups;
        }

        // Every translatable relation joins its translation table once per active
        // language, so a resource reaching many of them passes the limit of the
        // database as languages are added. The joins are tried on a copy first; past
        // the limit, the relations reached last are joined without their
        // translations, which the transformer then reads from the models.
        $probe = clone $query;
        $probeJoinCount = 0;
        $probeTranslationTablesLeft = \PHP_INT_MAX;
        $this->joinRelations(
            query: $probe,
            resourceClass: $resourceClass,
            operation: $operation,
            context: $context,
            options: $options,
            joinCount: $probeJoinCount,
            translationTablesLeft: $probeTranslationTablesLeft,
        );

        $joinedTables = 1 + \count($probe->getJoins());
        $translationTables = \PHP_INT_MAX - $probeTranslationTablesLeft;
        $translationTablesLeft = $joinedTables > self::MAX_JOINED_TABLES
            ? self::MAX_JOINED_TABLES - ($joinedTables - $translationTables)
            : \PHP_INT_MAX;

        $joinCount = 0;
        $this->joinRelations(
            query : $query,
            resourceClass: $resourceClass,
            operation: $operation,
            context: $context,
            options: $options,
            joinCount: $joinCount,
            translationTablesLeft: $translationTablesLeft,
        );
    }

    /**
     * The properties a request filters or orders on: `order` holds its own under its key. A
     * parameter without a name (`?0=a`) comes with an integer key.
     *
     * @param array<array-key, mixed> $filters
     *
     * @return list<string>
     */
    private function filterKeys(array $filters): array
    {
        $orders = \is_array($filters['order'] ?? null) ? $filters['order'] : [];

        return array_map(strval(...), [...array_keys($filters), ...array_keys($orders)]);
    }

    private function joinRelations(
        ModelCriteria $query,
        string $resourceClass,
        ?Operation $operation = null,
        array $context = [],
        array $options = [],
        bool $wasLeftJoin = false,
        int &$joinCount = 0,
        ?int $currentDepth = null,
        ?string $parentClass = null,
        ?\ReflectionClass $parentReflector = null,
        ?string $parentAlias = null,
        int &$translationTablesLeft = \PHP_INT_MAX,
    ): void {
        if ($joinCount > $this->maxJoins) {
            throw new RuntimeException('The total number of joined relations has exceeded the specified maximum. Raise the limit if necessary with the "api_platform.eager_loading.max_joins" configuration key (https://api-platform.com/docs/core/performance/#eager-loading), or limit the maximum serialization depth using the "enable_max_depth" option of the Symfony serializer (https://symfony.com/doc/current/components/serializer.html#handling-serialization-depth).');
        }

        $filterKeys = $this->filterKeys($context['filters'] ?? []);
        $reflector = new \ReflectionClass($resourceClass);
        $baseJoinAlias = ltrim($parentAlias ?: $parentReflector?->getShortName().'_'.$reflector->getShortName(), '_');
        $baseJoinAlias = strtolower($baseJoinAlias).'_';

        if (is_subclass_of($resourceClass, TranslatableResourceInterface::class) && $operation instanceof Operation) {
            $this->joinI18ns($query, $resourceClass, $operation, $reflector, $baseJoinAlias, $translationTablesLeft);
        }

        foreach ($reflector->getProperties() as $property) {
            $isInFilters = array_reduce(
                $filterKeys,
                static function (bool $carry, string $filter) use ($property): bool {
                    if ($carry) {
                        return true;
                    }

                    return str_contains($filter, $property->getName());
                },
                false,
            );

            $groupAttributes = $property->getAttributes(Groups::class, \ReflectionAttribute::IS_INSTANCEOF)[0] ?? null;

            if (!$isInFilters && null === $groupAttributes) {
                continue;
            }

            if (isset($context['groups'])) {
                $propertyGroups = $groupAttributes?->getArguments()['groups'] ?? $groupAttributes?->getArguments()[0] ?? null;

                if (!$isInFilters && [] === array_intersect($propertyGroups, $context['groups'])) {
                    continue;
                }
            }

            foreach ($property->getAttributes(Relation::class) as $relationAttribute) {
                $targetClass = $relationAttribute->getArguments()['targetResource'];

                if ($parentClass === $targetClass) {
                    continue;
                }

                // Join only for non collection relation (Many to One or One to One) or if filter is applied to it
                $forcedJoin = (isset($relationAttribute->getArguments()['forceJoin']) && $relationAttribute->getArguments()['forceJoin']);
                if (!$isInFilters && !$forcedJoin && ($property->getType()->getName() === 'array')) {
                    continue;
                }

                $targetReflector = new \ReflectionClass($targetClass);

                $isNullable = $property->getType()->allowsNull() || 'array' === $property->getType()->getName();
                $isLeftJoin = $wasLeftJoin || $isNullable;
                $joinFunctionName = 'use'.ucfirst($targetReflector->getShortName()).'Query';

                if (!method_exists($query, $joinFunctionName) && isset($relationAttribute->getArguments()['relationAlias'])) {
                    $joinFunctionName = 'use'.$relationAttribute->getArguments()['relationAlias'].'Query';
                }

                if (!method_exists($query, $joinFunctionName)) {
                    continue;
                }

                $joinAlias = trim($baseJoinAlias.strtolower($property->getName()), '_');

                ++$joinCount;
                /** @var ModelCriteria $relationQuery */
                $relationQuery = $query->{$joinFunctionName}($joinAlias, $isLeftJoin ? Criteria::LEFT_JOIN : Criteria::INNER_JOIN);

                foreach ($targetReflector->getProperties() as $targetProperty) {
                    if ('i18ns' === $targetProperty->getName()) {
                        continue;
                    }

                    if (!$relationQuery->getTableMap()->hasColumn($targetProperty->getName())) {
                        continue;
                    }

                    $groupAttributes = $targetProperty->getAttributes(Groups::class, \ReflectionAttribute::IS_INSTANCEOF)[0] ?? null;

                    if (null === $groupAttributes) {
                        continue;
                    }

                    if (isset($context['groups'])) {
                        $propertyGroups = $groupAttributes->getArguments()['groups'] ?? $groupAttributes->getArguments()[0] ?? null;

                        if ([] === array_intersect($propertyGroups, $context['groups'])) {
                            continue;
                        }
                    }

                    if (!empty($targetProperty->getAttributes(Relation::class))) {
                        continue;
                    }

                    $relationQuery->withColumn($relationQuery->getTableNameInQuery().'.'.$targetProperty->getName(), $relationQuery->getTableNameInQuery().'_'.$targetProperty->getName());
                }

                // Avoid recursive joins for self-referencing relations
                if ($targetClass === $resourceClass) {
                    $relationQuery->endUse();
                    continue;
                }

                // Join relations of relation
                $this->joinRelations(
                    query: $relationQuery,
                    resourceClass: $targetClass,
                    operation: $operation,
                    context: $context,
                    options: $options,
                    wasLeftJoin: $isLeftJoin,
                    joinCount: $joinCount,
                    currentDepth: $currentDepth,
                    parentClass: $resourceClass,
                    parentReflector: $reflector,
                    parentAlias: $joinAlias,
                    translationTablesLeft: $translationTablesLeft,
                );
                $relationQuery->endUse();
            }
        }
    }

    /**
     * @param TranslatableResourceInterface $resourceClass
     */
    private function joinI18ns(
        ModelCriteria $query,
        string $resourceClass,
        Operation $operation,
        \ReflectionClass $reflector,
        string $baseJoinAlias,
        int &$translationTablesLeft,
    ): void {
        $normalizationContextGroups = $operation->getNormalizationContext()['groups'] ?? [];
        $i18nAttributeGroups = $reflector->getProperty('i18ns')->getAttributes(Groups::class, \ReflectionAttribute::IS_INSTANCEOF);

        if (empty($i18nAttributeGroups)) {
            return;
        }

        $i18nGroups = $i18nAttributeGroups[0]->getArguments()['groups'] ?? $i18nAttributeGroups[0]->getArguments()[0] ?? null;

        // Don't join i18n table if i18ns property is not in current groups
        if ([] === array_intersect($normalizationContextGroups, $i18nGroups)) {
            return;
        }

        $langs = Lang::getActiveLangs();

        // All the languages of a relation or none: a relation left out is read
        // from its model, one with half of its languages joined would be read twice.
        if (\count($langs) > $translationTablesLeft) {
            return;
        }

        $translationTablesLeft -= \count($langs);
        $i18nResource = new ($resourceClass::getI18nResourceClass());

        if (!$i18nResource instanceof I18n) {
            throw new RuntimeException($i18nResource::class.' should extend '.I18n::class.' to be used as i18n resource');
        }

        $i18nFields = array_map(
            static fn (\ReflectionProperty $reflectionProperty): string => $reflectionProperty->getName(),
            (new \ReflectionClass($i18nResource))->getProperties(),
        );

        $tableName = $resourceClass::getPropelRelatedTableMap()->getPhpName();
        $joinMethodName = 'join'.$tableName.'I18n';

        foreach ($langs as $lang) {
            $joinAlias = trim($baseJoinAlias.'lang_'.$lang->getLocale(), '_');
            $query->{$joinMethodName}($joinAlias);
            $query->addJoinCondition($joinAlias, $joinAlias.'.locale = ?', $lang->getLocale(), null, \PDO::PARAM_STR);

            foreach ($i18nFields as $i18nField) {
                $query->withColumn($joinAlias.'.'.$i18nField, $joinAlias.'_'.$i18nField);
            }
        }
    }
}
