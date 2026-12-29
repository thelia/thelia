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

namespace Thelia\Api\Bridge\Propel\Service;

use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Put;
use ApiPlatform\Validator\Exception\ValidationException;
use ApiPlatform\Validator\ValidatorInterface;
use Propel\Runtime\ActiveQuery\ModelCriteria;
use Propel\Runtime\ActiveRecord\ActiveRecordInterface;
use Propel\Runtime\Collection\Collection;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Api\Bridge\Propel\Attribute\Column;
use Thelia\Api\Bridge\Propel\Attribute\CompositeIdentifiers;
use Thelia\Api\Bridge\Propel\Attribute\Relation;
use Thelia\Api\Bridge\Propel\Event\ModelToResourceEvent;
use Thelia\Api\Resource\HidesSecretTranslations;
use Thelia\Api\Resource\KeepsUnsentPropertiesInterface;
use Thelia\Api\Resource\PropelResourceInterface;
use Thelia\Api\Resource\ResourceAddonInterface;
use Thelia\Api\Resource\TranslatableResourceInterface;
use Thelia\Model\Lang;

readonly class ApiResourcePropelTransformerService
{
    /**
     * Context flag telling the transformer that the model instance it reads
     * carries i18n columns joined before a write, so they hold the values that
     * write replaced. Set it on a write response, never on a read.
     */
    public const STALE_I18N_VIRTUAL_COLUMNS = 'thelia_stale_i18n_virtual_columns';

    public function __construct(
        private array $apiResourceAddons,
        private ValidatorInterface $validator,
        private EventDispatcherInterface $eventDispatcher,
        private TypeCasterService $typeCasterService,
    ) {
    }

    public function getResourceAddonDefinitions($resourceClass): array
    {
        return $this->apiResourceAddons[$resourceClass] ?? [];
    }

    /**
     * @throws \ReflectionException
     */
    public function modelToResource(
        string $resourceClass,
        ActiveRecordInterface $propelModel,
        array $context,
        ?Collection $langs = null,
        ?\ReflectionClass $parentReflector = null,
        ?ActiveRecordInterface $parentModel = null,
        bool $withRelation = true,
        ?ActiveRecordInterface $baseModel = null,
        bool $withAddon = true,
        ?string $reachedThroughProperty = null,
    ): PropelResourceInterface {
        if (!$langs instanceof Collection) {
            $langs = Lang::getActiveLangs();
        }

        // Init internal recursion-control context
        $context['__visited'] ??= [];
        $context['__path'] ??= [];
        $context['__depth'] ??= 0;
        $context['enable_max_depth'] ??= true;
        $context['max_depth'] ??= 10;

        $baseModel ??= $propelModel;

        $modelToResourceEvent = new ModelToResourceEvent($baseModel, $parentModel, $context);
        $this->eventDispatcher->dispatch($modelToResourceEvent, ModelToResourceEvent::BEFORE_TRANSFORM);
        $baseModel = $modelToResourceEvent->getModel();

        /** @var PropelResourceInterface $apiResource */
        $apiResource = new $resourceClass();
        $reflector = new \ReflectionClass($resourceClass);

        $visitKey = $this->makeVisitKey($resourceClass, $propelModel, $context);
        $alreadyVisited = isset($context['__visited'][$visitKey]);
        $shouldDescend = $withRelation && !$alreadyVisited;

        if ($context['enable_max_depth'] && $context['__depth'] >= $context['max_depth']) {
            $shouldDescend = false;
        }

        $context['__visited'][$visitKey] = true;
        $context['__path'][] = $resourceClass;
        ++$context['__depth'];

        $this->processPropertiesRessource(
            apiResource: $apiResource,
            reflector: $reflector,
            parentReflector: $parentReflector,
            propelModel: $propelModel,
            parentModel: $parentModel,
            baseModel: $baseModel,
            context: $context,
            withRelation: $shouldDescend,
            withAddon: $withAddon,
            langs: $langs,
        );

        if (is_subclass_of($resourceClass, TranslatableResourceInterface::class)) {
            $this->manageTranslatableResource(
                resourceClass: $resourceClass,
                propelModel: $propelModel,
                baseModel: $baseModel,
                apiResource: $apiResource,
                parentReflector: $parentReflector,
                reflector: $reflector,
                context: $context,
                langs: $langs,
                reachedThroughProperty: $reachedThroughProperty,
            );
        }

        $apiResource->setPropelModel($propelModel);

        if ($withAddon) {
            foreach ($this->getResourceAddonDefinitions($resourceClass) as $addonShortName => $addonClass) {
                if (!is_subclass_of($addonClass, ResourceAddonInterface::class)) {
                    continue;
                }

                /** @var ResourceAddonInterface $addon */
                $addon = (new $addonClass())->setContext($context);

                // An addon resolves its own rows, and the serializer returns it only
                // when one of its properties belongs to the current groups. Building
                // it out of them bought a query per row for a payload that never
                // mentions the addon. It is still attached, so nothing reading it
                // through the resource finds a hole where the addon used to be.
                if ($this->hasPropertyInGroups($addonClass, $context)) {
                    $addon = $addon->buildFromModel($propelModel, $apiResource);
                }

                $apiResource->setResourceAddon($addonShortName, $addon);
            }
        }

        $apiResource->afterModelToResource($context);

        $modelToResourceEvent->setResource($apiResource);
        $this->eventDispatcher->dispatch($modelToResourceEvent, ModelToResourceEvent::AFTER_TRANSFORM);

        return $modelToResourceEvent->getResource();
    }

    public function resourceToModel(
        PropelResourceInterface $data,
        Operation $operation,
        array $context = [],
        ?ActiveRecordInterface $previousPropelModel = null,
    ): ActiveRecordInterface {
        $this->validator->validate($data, $operation->getDenormalizationContext());
        $propelModel = $this->initializePropelModel(
            data: $data,
            previousPropelModel: $previousPropelModel,
            operation: $operation,
            context: $context,
        );

        if (method_exists($data, 'getId') && $data->getId()) {
            $propelModel->setNew(false);
        }

        $this->processPropertiesModel(
            data: $data,
            propelModel: $propelModel,
            context: $context,
            operation: $operation,
            previousPropelModel: $previousPropelModel,
        );

        $this->processTranslations(
            data: $data,
            propelModel: $propelModel,
            operation: $operation,
        );

        if ($this->hasCompositeIdentifiersAlready($data, $previousPropelModel)) {
            $propelModel->setNew(false);
        }

        return $propelModel;
    }

    public function getResourceCompositeIdentifierValues(\ReflectionClass $reflector, string $param): array
    {
        $compositeIdentifiersAttribute = $reflector->getAttributes(CompositeIdentifiers::class);

        if ([] === $compositeIdentifiersAttribute) {
            return [];
        }

        if (isset($compositeIdentifiersAttribute[0], $compositeIdentifiersAttribute[0]->getArguments()[0])) {
            return $compositeIdentifiersAttribute[0]->getArguments()[0];
        }

        if (isset($compositeIdentifiersAttribute[0], $compositeIdentifiersAttribute[0]->getArguments()[$param])) {
            return $compositeIdentifiersAttribute[0]->getArguments()[$param];
        }

        return [];
    }

    /**
     * @throws \ReflectionException
     */
    /**
     * The Propel getter a resource property reads its value from. A property
     * may rename it, either as a column or as a relation alias.
     */
    public function resolvePropelGetterName(\ReflectionProperty $property): string
    {
        $propelGetter = $this->determinePropelGetterName($property, Column::class, 'propelFieldName', 'get'.ucfirst($property->getName()));

        return $this->determinePropelGetterName($property, Relation::class, 'relationAlias', $propelGetter);
    }

    public function getColumnValues(\ReflectionClass $reflector, array $columns): array
    {
        $columnValues = [];

        foreach ($columns as $column) {
            if (isset($reflector->getProperty($column)->getAttributes(Column::class)[0])) {
                $columnValues[$column] = $reflector->getProperty($column)->getAttributes(Column::class)[0]->getArguments();
            }
        }

        return $columnValues;
    }

    private function initializePropelModel(
        PropelResourceInterface $data,
        ?ActiveRecordInterface $previousPropelModel,
        Operation $operation,
        array $context,
    ): ActiveRecordInterface {
        $propelModel = $data->getPropelModel();

        if (!$propelModel instanceof ActiveRecordInterface) {
            $propelTableMap = $data::getPropelRelatedTableMap();
            $modelClassName = $propelTableMap?->getClassName();
            $propelModel = new $modelClassName();
        }

        if (\in_array($operation::class, [Patch::class, Put::class], true)) {
            $request = $context['request'];
            $reflector = new \ReflectionClass($data::class);
            /** @var ModelCriteria $queryClass */
            $queryClass = $data::getPropelRelatedTableMap()->getClassName().'Query';
            /** @var ModelCriteria $query */
            $query = $queryClass::create();
            $compositeIdentifiers = $this->getResourceCompositeIdentifierValues(reflector: $reflector, param: 'keys');
            $columnValues = $this->getColumnValues(reflector: $reflector, columns: $compositeIdentifiers);
            $uriVariables = [];
            $id = null;

            if (!$previousPropelModel && $request->attributes->get('id')) {
                $id = $request->attributes->get('id');
            }

            if (method_exists($data, 'getId') && $data->getId()) {
                $id = $data->getId();
            }

            if ($id) {
                $uriVariables['id'] = $id;
            }

            foreach ($compositeIdentifiers as $compositeIdentifier) {
                if ($previousPropelModel instanceof ActiveRecordInterface) {
                    $reflectorPreviousPropelModel = new \ReflectionClass($previousPropelModel::class);

                    if (ucfirst((string) $compositeIdentifier) === $reflectorPreviousPropelModel->getShortName()) {
                        $id = $previousPropelModel->getId();
                        $setter = 'set'.ucfirst((string) $compositeIdentifier).'Id';
                        $propelModel->{$setter}($id);

                        // This is a fix related to Propel. It enables database persistence of my entity in its child collections.
                        // It's not very clean, but it's the only workaround I found.
                        $previousPropelId = $previousPropelModel->getId();
                        $previousPropelModel->setId(null);
                        $previousPropelModel->setId($previousPropelId);

                        return $propelModel;
                    }
                }
            }

            if ([] !== $compositeIdentifiers) {
                return $propelModel;
            }

            if (null === $id) {
                $matchedByReference = $this->matchNestedModelByReference($data, $propelModel, $previousPropelModel);

                if ($matchedByReference instanceof ActiveRecordInterface) {
                    return $matchedByReference;
                }
            }

            $this->queryFilterById(uriVariables: $uriVariables, query: $query, columnValues: $columnValues);

            if (null !== $query->findOne() && \count($query->getMap()) > 0) {
                $propelModel = $query->findOne();
            }
        }

        return $propelModel;
    }

    /**
     * The existing row a nested element refers to when it carries no id, found
     * by the reference it holds under its parent.
     *
     * A collection sent inside its parent is rebuilt element by element, so an
     * element with no id becomes a new row and the previous one is deleted with
     * everything hanging off it: its attribute combinations, and the customer
     * family prices a shop had set on it. Clients that hold their own
     * references, an ERP above all, send the same reference on every
     * synchronisation and expect to address the same row.
     *
     * Matching stays deliberately narrow. The element must sit under a
     * persisted parent, carry a non-empty reference, and its table must have
     * both a ref column and a foreign key to that parent. The reference has no
     * unique index, so an ambiguous match resolves to nothing rather than to a
     * guess, and the caller falls back to creating a row.
     */
    private function matchNestedModelByReference(
        PropelResourceInterface $data,
        ActiveRecordInterface $propelModel,
        ?ActiveRecordInterface $previousPropelModel,
    ): ?ActiveRecordInterface {
        if (!$previousPropelModel instanceof ActiveRecordInterface || !method_exists($previousPropelModel, 'getId')) {
            return null;
        }

        $parentId = $previousPropelModel->getId();

        if (null === $parentId || !method_exists($data, 'getRef')) {
            return null;
        }

        $reference = $data->getRef();

        if (!\is_string($reference) || '' === $reference) {
            return null;
        }

        $tableMapClass = $propelModel::TABLE_MAP;
        $tableMap = $tableMapClass::getTableMap();

        if (!$tableMap->hasColumnByPhpName('Ref')) {
            return null;
        }

        $parentName = (new \ReflectionClass($previousPropelModel::class))->getShortName();

        if (!$tableMap->hasRelation($parentName)) {
            return null;
        }

        $foreignKeys = $tableMap->getRelation($parentName)->getLocalColumns();

        if (1 !== \count($foreignKeys)) {
            return null;
        }

        /** @var ModelCriteria $queryClass */
        $queryClass = $tableMap->getClassName().'Query';
        $matches = $queryClass::create()
            ->filterBy($foreignKeys[0]->getPhpName(), $parentId)
            ->filterBy('Ref', $reference)
            ->find();

        return 1 === $matches->count() ? $matches->getFirst() : null;
    }

    private function processPropertiesModel(
        PropelResourceInterface $data,
        ActiveRecordInterface $propelModel,
        array $context,
        Operation $operation,
        ?ActiveRecordInterface $previousPropelModel,
    ): void {
        $resourceReflection = new \ReflectionClass($data);

        foreach ($resourceReflection->getProperties() as $property) {
            if ('id' === $property->name && !$previousPropelModel) {
                continue;
            }

            if ($data instanceof KeepsUnsentPropertiesInterface && $data->keepsStoredValueOf($property->name)) {
                continue;
            }

            $setterForced = false;
            $propelSetter = $this->determinePropelSetterName($property, $setterForced);

            if ($operation instanceof Put && !$property->isInitialized($data)) {
                foreach ($property->getAttributes(Groups::class, \ReflectionAttribute::IS_INSTANCEOF) as $groupAttribute) {
                    $arguments = $groupAttribute->getArguments();
                    $propertyGroups = (array) ($arguments['groups'] ?? $arguments[0] ?? []);
                    $contextGroups = (array) ($operation->getDenormalizationContext()['groups'] ?? []);
                    // An operation that names no write group lets the client write every property.
                    $isInContext = [] === $contextGroups || [] !== array_intersect($contextGroups, $propertyGroups);

                    foreach ($property->getAttributes(Relation::class) as $relationAttribute) {
                        if ($isInContext && 'array' !== $property->getType()?->getName()) {
                            if (!$this->mapsToRequiredColumn($propelModel, $propelSetter)) {
                                $propelModel->{$propelSetter}(null);
                            }
                            continue 3;
                        }
                    }

                    if ($isInContext && $property->getType()?->isBuiltin() && !$this->mapsToRequiredColumn($propelModel, $propelSetter)) {
                        $propelModel->{$propelSetter}(null);
                    }
                }

                continue;
            }

            if (!$property->isInitialized($data)) {
                continue;
            }

            if ($operation instanceof Put && $this->isReadOnlyFor($property, $operation)) {
                continue;
            }

            if (method_exists($propelModel, $propelSetter)) {
                $value = $this->getPropertyValue($data, $property);
                $value = $this->getRelationValue($value, $propelSetter, $setterForced, $operation);
                $value = $this->getArrayValue($value, $context, $property, $propelModel, $operation);
                $method = new \ReflectionMethod($propelModel::class, $propelSetter);
                $paramNames = array_map(
                    static fn (\ReflectionParameter $param): string => $param->getName(),
                    $method->getParameters(),
                );

                // Propel models use strict types (int for booleans, string
                // for decimals). API Resources use PHP-native types for a
                // clean JSON contract. Bridge the gap automatically.
                $firstParam = $method->getParameters()[0] ?? null;
                if (null !== $firstParam) {
                    $paramType = $firstParam->getType();
                    if ($paramType instanceof \ReflectionNamedType) {
                        $expectedType = $paramType->getName();
                        if (\is_bool($value) && 'int' === $expectedType) {
                            $value = (int) $value;
                        } elseif ((\is_float($value) || \is_int($value)) && 'string' === $expectedType) {
                            $value = (string) $value;
                        }
                    }
                }

                // Skip null values when the Propel setter's parameter is
                // non-nullable — prevents TypeError on PATCH operations
                // that don't send all relation fields.
                if (null === $value && null !== $firstParam) {
                    $paramType = $firstParam->getType();
                    if ($paramType instanceof \ReflectionNamedType && !$paramType->allowsNull()) {
                        continue;
                    }
                }

                // A resource property declared optional still reaches us as an
                // explicit null when the payload omits it. Writing that null
                // into a NOT NULL column can only end as an SQL error, and it
                // overwrites the column default Propel would have applied.
                if (null === $value && $this->mapsToRequiredColumn($propelModel, $propelSetter)) {
                    continue;
                }

                if (\in_array('force', $paramNames, true)) {
                    $propelModel->{$propelSetter}($value, true);
                }

                $propelModel->{$propelSetter}($value);
            }
        }
    }

    /**
     * A PUT builds a fresh resource from the payload: a property the operation does not
     * let the client write still reaches the transformer, at its default. Copying it would
     * blank what the payload never carried.
     */
    private function isReadOnlyFor(\ReflectionProperty $property, Operation $operation): bool
    {
        $writeGroups = $operation->getDenormalizationContext()['groups'] ?? [];
        $declared = $property->getAttributes(Groups::class, \ReflectionAttribute::IS_INSTANCEOF);

        if ([] === $writeGroups || [] === $declared) {
            return false;
        }

        foreach ($declared as $groupAttribute) {
            $arguments = $groupAttribute->getArguments();
            $propertyGroups = (array) ($arguments['groups'] ?? $arguments[0] ?? []);

            if ([] !== array_intersect((array) $writeGroups, $propertyGroups)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the Propel setter writes a column the schema declares NOT NULL.
     * A setter that targets a virtual field maps to no column and is left
     * alone. A setter that targets a relation writes the foreign key behind
     * it - setProduct() fills product_id - so the foreign key's own
     * nullability is what decides.
     */
    private function mapsToRequiredColumn(ActiveRecordInterface $propelModel, string $propelSetter): bool
    {
        if (!str_starts_with($propelSetter, 'set')) {
            return false;
        }

        $tableMapClass = $propelModel::TABLE_MAP;
        $tableMap = $tableMapClass::getTableMap();
        $phpName = substr($propelSetter, 3);

        if ($tableMap->hasColumnByPhpName($phpName)) {
            return $tableMap->getColumnByPhpName($phpName)->isNotNull();
        }

        if (!$tableMap->hasRelation($phpName)) {
            return false;
        }

        foreach ($tableMap->getRelation($phpName)->getLocalColumns() as $localColumn) {
            if ($localColumn->isNotNull()) {
                return true;
            }
        }

        return false;
    }

    private function determinePropelSetterName(
        \ReflectionProperty $property,
        bool &$setterForced = false,
    ): string {
        $propelSetter = 'set'.ucfirst($property->getName());

        foreach ($property->getAttributes(Column::class) as $columnAttribute) {
            if (isset($columnAttribute->getArguments()['propelFieldName'])) {
                $propelSetter = 'set'.ucfirst($columnAttribute->getArguments()['propelFieldName']);
            }

            if (isset($columnAttribute->getArguments()['propelSetter'])) {
                $setterForced = true;
                $propelSetter = $columnAttribute->getArguments()['propelSetter'];
            }
        }

        return $propelSetter;
    }

    private function determinePropelGetterName(
        \ReflectionProperty $property,
        string $attributeClass,
        string $argumentKey,
        string $defaultGetter,
    ): string {
        foreach ($property->getAttributes($attributeClass) as $attribute) {
            if (isset($attribute->getArguments()[$argumentKey])) {
                return 'get'.ucfirst($attribute->getArguments()[$argumentKey]);
            }
        }

        return $defaultGetter;
    }

    private function getPropertyValue(PropelResourceInterface $data, \ReflectionProperty $property): mixed
    {
        $possibleGetters = [
            'get'.ucfirst($property->getName()),
            'is'.ucfirst($property->getName()),
        ];

        // A boolean named after its question ($isOffered, $hasStates) is read
        // by a getter of the same name: isOffered(), not getIsOffered().
        if (1 === preg_match('/^(is|has)[A-Z]/', $property->getName())) {
            $possibleGetters[] = $property->getName();
        }

        $availableMethods = array_filter(array_intersect($possibleGetters, get_class_methods($data)));

        $value = null;

        while ([] !== $availableMethods && null === $value) {
            $method = array_pop($availableMethods);
            $value = $data->{$method}();
        }

        return $value;
    }

    private function getRelationValue(
        mixed $value,
        string &$propelSetter,
        bool $setterForced,
        Operation $operation,
    ): mixed {
        if (\is_object($value) && method_exists($value, 'getPropelModel')) {
            if (!$setterForced) {
                $propelSetter .= 'Id';
            }

            $valuePropelModel = $value->getPropelModel();

            if (null !== $valuePropelModel && !$operation instanceof Patch && method_exists($valuePropelModel, 'getId')) {
                $value = $valuePropelModel->getId();
            }

            // If value is still not transformed
            if (\is_object($value) && method_exists($value, 'getId')) {
                $value = $value->getId();
            }
        }

        return $value;
    }

    private function getArrayValue(
        mixed $value,
        array $context,
        \ReflectionProperty $property,
        ActiveRecordInterface $propelModel,
        Operation $operation,
    ): mixed {
        if (\is_array($value)) {
            $value = new Collection(
                array_map(
                    function ($value, $index) use ($context, $property, $propelModel, $operation): ActiveRecordInterface {
                        try {
                            return $this->resourceToModel(data: $value, operation: $operation, context: $context, previousPropelModel: $propelModel);
                        } catch (ValidationException $validationException) {
                            $constrainViolationList = new ConstraintViolationList(
                                array_map(
                                    static function (ConstraintViolation $violation) use ($property, $index): ConstraintViolation {
                                        $newViolation = new \ReflectionClass($violation);
                                        $newViolation->getProperty('propertyPath')->setValue(
                                            $violation,
                                            $property->getName().'['.$index.'].'.$violation->getPropertyPath(),
                                        );

                                        return $violation;
                                    },
                                    iterator_to_array($validationException->getConstraintViolationList()),
                                ),
                            );

                            throw new ValidationException($constrainViolationList);
                        }
                    },
                    $value,
                    array_keys($value),
                ),
            );
        }

        return $value;
    }

    private function processPropertiesRessource(
        PropelResourceInterface $apiResource,
        \ReflectionClass $reflector,
        ?\ReflectionClass $parentReflector,
        ActiveRecordInterface $propelModel,
        ?ActiveRecordInterface $parentModel,
        ActiveRecordInterface $baseModel,
        array $context,
        bool $withRelation,
        bool $withAddon,
        Collection $langs,
    ): void {
        foreach ($reflector->getProperties() as $property) {
            if (!$this->shouldHydrateRelation(property: $property, reflector: $reflector, context: $context)) {
                continue;
            }
            $propelGetter = $this->resolvePropelGetterName($property);

            if (!method_exists($propelModel, $propelGetter)) {
                continue;
            }

            $resourceSetter = 'set'.ucfirst($property->getName());

            if (!method_exists($apiResource, $resourceSetter)) {
                continue;
            }

            $relationAttributes = $property->getAttributes(Relation::class);

            // The recursion guard prunes this branch, so nothing reads what the
            // getter would return. Asking for it first fetched the relation rows
            // to throw them away, once per back reference of every nested
            // resource of a collection.
            if ([] !== $relationAttributes && !$withRelation) {
                continue;
            }

            $value = $propelModel->{$propelGetter}();

            foreach ($relationAttributes as $relationAttribute) {
                if (null === $value) {
                    continue 2;
                }

                $targetClass = $relationAttribute->getArguments()['targetResource'];

                if ($targetClass === $parentReflector?->getName() && 'array' !== $property->getType()?->getName()) {
                    $apiResource->{$resourceSetter}(
                        $this->modelToResource(
                            resourceClass: $parentReflector?->getName(),
                            propelModel: $parentModel,
                            context: $context,
                            langs: $langs,
                            withRelation: false,
                            // This is the way back up to the parent, which the
                            // caller is already holding, addons built and all.
                            // Building them again bought every row an addon
                            // resolves a second time, once per child of every
                            // resource identified by its relations.
                            withAddon: false,
                        ),
                    );
                    continue 2;
                }

                $this->manageCollectionAttribute(
                    value: $value,
                    targetClass: $targetClass,
                    reflector: $reflector,
                    propelModel: $propelModel,
                    baseModel: $baseModel,
                    context: $context,
                    withAddon: $withAddon,
                    langs: $langs,
                    propertyName: $property->getName(),
                );
            }

            $castedValue = $this->typeCasterService->castValueForSetter($apiResource, $resourceSetter, $value);
            $apiResource->{$resourceSetter}($castedValue);
        }
    }

    private function processTranslations(PropelResourceInterface $data, ActiveRecordInterface $propelModel, Operation $operation): void
    {
        if (is_subclass_of($data, TranslatableResourceInterface::class)) {
            foreach ($data->getI18ns() as $locale => $i18n) {
                $i18nGetters = array_filter(
                    array_map(
                        static fn (\ReflectionProperty $reflectionProperty): ?string => $reflectionProperty->isInitialized($i18n) ? 'get'.ucfirst($reflectionProperty->getName()) : null,
                        (new \ReflectionClass($i18n))->getProperties(),
                    ),
                );

                $propelModel->setLocale($locale);

                foreach ($i18nGetters as $i18nGetter) {
                    if ('getId' === $i18nGetter) {
                        continue;
                    }

                    // A PATCH only changes the texts it sends, a PUT replaces the whole translation.
                    if ($operation instanceof Patch && $i18n->leavesOut(substr($i18nGetter, 3))) {
                        continue;
                    }

                    $propelSetter = substr_replace($i18nGetter, 's', 0, 1);

                    if (method_exists($propelModel, $propelSetter)) {
                        $propelModel->{$propelSetter}($i18n->{$i18nGetter}());
                    }
                }
            }
        }
    }

    private function manageCollectionAttribute(
        mixed &$value,
        string $targetClass,
        \ReflectionClass $reflector,
        ActiveRecordInterface $propelModel,
        ActiveRecordInterface $baseModel,
        array $context,
        bool $withAddon,
        Collection $langs,
        ?string $propertyName = null,
    ): void {
        if ($value instanceof Collection) {
            $collection = new Collection();

            foreach ($value as $childPropelModel) {
                $collection->append(
                    $this->modelToResource(
                        resourceClass: $targetClass,
                        propelModel: $childPropelModel,
                        context: $context,
                        langs: $langs,
                        parentReflector: $reflector,
                        parentModel: $propelModel,
                        baseModel: $baseModel,
                        withAddon: $withAddon,
                        reachedThroughProperty: $propertyName,
                    ),
                );
            }

            $value = iterator_to_array($collection);

            return;
        }

        $value = $this->modelToResource(
            resourceClass: $targetClass,
            propelModel: $value,
            context: $context,
            langs: $langs,
            parentReflector: $reflector,
            parentModel: $propelModel,
            baseModel: $baseModel,
            withAddon: $withAddon,
            reachedThroughProperty: $propertyName,
        );
    }

    private function manageTranslatableResource(
        string $resourceClass,
        ActiveRecordInterface $propelModel,
        ActiveRecordInterface $baseModel,
        PropelResourceInterface $apiResource,
        ?\ReflectionClass $parentReflector,
        \ReflectionClass $reflector,
        array $context,
        Collection $langs,
        ?string $reachedThroughProperty = null,
    ): void {
        $staleVirtualColumns = (bool) ($context[self::STALE_I18N_VIRTUAL_COLUMNS] ?? false);

        // {@see \Thelia\Api\Bridge\Propel\Extension\EagerLoadingExtension::joinI18ns()}
        // names its join after the property the relation is read through, not
        // after the resource behind it. Both agree as long as a resource is
        // reached through a property bearing its own name; two relations towards
        // the same translatable resource do not, and reading the resource name
        // handed the second one the translations of the first.
        $joinName = $reachedThroughProperty ?? $reflector->getShortName();

        foreach ($langs as $lang) {
            $i18nResource = new ($resourceClass::getI18nResourceClass());

            $i18nFields = array_map(
                static fn (\ReflectionProperty $reflectionProperty): \ReflectionProperty => $reflectionProperty,
                (new \ReflectionClass($i18nResource))->getProperties(),
            );

            $langHasI18nValue = false;

            /** @var \ReflectionProperty $i18nField */
            foreach ($i18nFields as $i18nField) {
                $i18nFieldName = $i18nField->getName();

                if (!$this->checkGroupsSerialization(property: $i18nField, context: $context)) {
                    continue;
                }

                if (is_a($resourceClass, HidesSecretTranslations::class, true) && $resourceClass::hidesTranslatedField($propelModel, $i18nFieldName)) {
                    continue;
                }

                $fieldValue = null;

                $virtualColumn = ltrim(strtolower($parentReflector?->getShortName().'_'.$joinName).'_lang_'.$lang->getLocale().'_'.$i18nFieldName, '_');

                if (!$staleVirtualColumns && $baseModel->hasVirtualColumn($virtualColumn)) {
                    // The query left-joined every active language, so an empty column
                    // is an answer: that language has no translation. Reading it as
                    // "not loaded yet" sent one query per row and per language after a
                    // row that is not there.
                    $fieldValue = $baseModel->getVirtualColumn($virtualColumn);
                } else {
                    $propelModel->setlocale($lang->getLocale());
                    $getter = 'get'.ucfirst($i18nFieldName);

                    $fieldValue = $propelModel->{$getter}();
                }

                if (null === $fieldValue) {
                    continue;
                }

                $setter = 'set'.ucfirst($i18nFieldName);
                $i18nResource->{$setter}($fieldValue);

                if ('id' !== $i18nFieldName && !empty($fieldValue)) {
                    $langHasI18nValue = true;
                }
            }

            if ($langHasI18nValue) {
                $apiResource->addI18n($i18nResource, $lang->getLocale());
            }
        }

        $propelModel->setLocale($this->serializationLocale($context, $langs));
    }

    /**
     * The locale the read is answering in.
     *
     * The payload carries a translation per active language, so most of it needs
     * no single locale. A rewritten url does: it belongs to one language, and
     * `getPublicUrl()` asks the model which one it is holding. The loop above is
     * the last thing to touch that, and what it leaves behind is an accident of
     * the languages it walked, so the locale has to be set on purpose. A read
     * naming one gets it; the others get the shop's default language, which is
     * the only locale this layer knows about. Both come from values already in
     * hand, at no query.
     *
     * @param Collection<int, Lang> $langs
     */
    public function serializationLocale(array $context, Collection $langs): string
    {
        $requested = $context['filters']['locale'] ?? null;
        $default = null;

        foreach ($langs as $lang) {
            if ($requested === $lang->getLocale()) {
                return $lang->getLocale();
            }

            if ($lang->getByDefault()) {
                $default = $lang->getLocale();
            }
        }

        // An installation always has a default language, and a shop left without
        // one has nothing to answer here.
        return $default ?? Lang::getDefaultLanguage()->getLocale();
    }

    private function hasCompositeIdentifiersAlready(
        PropelResourceInterface $data,
        ?ActiveRecordInterface $previousPropelModel,
    ): bool {
        $reflector = new \ReflectionClass($data::class);
        $compositeIdentifiers = $this->getResourceCompositeIdentifierValues(reflector: $reflector, param: 'keys');

        if ([] !== $compositeIdentifiers) {
            /** @var ModelCriteria $queryClass */
            $queryClass = $data::getPropelRelatedTableMap()->getClassName().'Query';
            /** @var ModelCriteria $query */
            $query = $queryClass::create();
            $columnValues = $this->getColumnValues(reflector: $reflector, columns: $compositeIdentifiers);
            $uriVariables = [];

            foreach ($compositeIdentifiers as $compositeIdentifier) {
                if ($reflector->hasProperty($compositeIdentifier) && $reflector->getProperty($compositeIdentifier)->isInitialized($data)) {
                    $getter = 'get'.ucfirst((string) $compositeIdentifier);

                    if (method_exists($data, $getter)) {
                        $getterId = 'getId';
                        $uriVariables[$compositeIdentifier] = $data->{$getter}()->{$getterId}();
                    }
                }

                if ($previousPropelModel instanceof ActiveRecordInterface) {
                    $previousPropelModelRefector = new \ReflectionClass($previousPropelModel::class);

                    if (ucfirst((string) $compositeIdentifier) === $previousPropelModelRefector->getShortName() && method_exists($previousPropelModel, 'getId')) {
                        $uriVariables[$compositeIdentifier] = $previousPropelModel->getId();
                    }
                }
            }

            $this->queryFilterById(uriVariables: $uriVariables, query: $query, columnValues: $columnValues);

            if (\count($query->getMap()) < 2) {
                return false;
            }

            return null !== $query->findOne();
        }

        return false;
    }

    public function queryFilterById(array $uriVariables, $query, array $columnValues): void
    {
        foreach ($uriVariables as $field => $value) {
            $filterMethod = null;
            $filterName = $columnValues[$field]['propelQueryFilter'] ?? null;

            if ($filterName && method_exists($query, $filterName)) {
                $filterMethod = $columnValues[$field]['propelQueryFilter'];
                $value = $uriVariables[$field];
            }

            $filterName = 'filterBy'.ucfirst((string) $field).'Id';

            if (null === $filterMethod && method_exists($query, $filterName)) {
                $filterMethod = $filterName;
            }

            $filterName = 'filterBy'.ucfirst((string) $field);

            if (null === $filterMethod && method_exists($query, $filterName)) {
                $filterMethod = $filterName;
            }

            if (null !== $filterMethod) {
                $query->{$filterMethod}($value);
            }
        }
    }

    /**
     * Reading a relation costs a query, and the serializer only ever returns the
     * properties of the current groups: walking the others buys rows nobody
     * looks at. A front product collection paid one read of attribute_combination
     * per sale element for a payload that names none.
     *
     * `excludedGroups` still cuts a relation the groups do select, which is how a
     * circular reference between two resources is broken. `hydrateOutOfGroups`
     * does the opposite for the rare relation a resource computes one of its own
     * fields from.
     *
     * Properties that are not relations are left alone: they cost nothing to read
     * and some of them are set for reasons the groups do not describe.
     */
    /**
     * Whether the current context reads a relation at all. Public because the
     * preloader has to select exactly the relations this transformer will walk:
     * reading one it then skips would put back the queries #3812 removed.
     */
    public function shouldHydrateRelation(\ReflectionProperty $property, \ReflectionClass $reflector, array $context): bool
    {
        $relationAttribute = $property->getAttributes(Relation::class, \ReflectionAttribute::IS_INSTANCEOF)[0] ?? null;

        if (null === $relationAttribute || !isset($context['groups'])) {
            return true;
        }

        if (true === ($relationAttribute->getArguments()['hydrateOutOfGroups'] ?? false)) {
            return true;
        }

        // A write reads the resource to validate it, and its validation groups are
        // not the groups of the response it answers with: the state provider has to
        // hand over the whole resource. Only a read can be trimmed to what it returns.
        $operation = $context['operation'] ?? null;

        if ($operation instanceof Operation && !$operation instanceof Get && !$operation instanceof GetCollection) {
            return true;
        }

        // A resource identified by its relations builds its own IRI out of them,
        // so they are read whatever the groups return.
        if (\in_array(
            $property->getName(),
            $this->getResourceCompositeIdentifierValues(reflector: $reflector, param: 'keys'),
            true,
        )) {
            return true;
        }

        return $this->checkGroupsSerialization(property: $property, context: $context)
            && !$this->isGroupsExcluded(property: $property, context: $context);
    }

    /**
     * Mirrors what the serializer keeps of an addon: its attribute carries the
     * groups of all of its own properties (see ClassMetaDataFactory), so it is
     * returned as soon as one of them is in the context.
     *
     * @param class-string $class
     */
    private function hasPropertyInGroups(string $class, array $context): bool
    {
        if (!isset($context['groups'])) {
            return true;
        }

        foreach ((new \ReflectionClass($class))->getProperties() as $property) {
            if ($this->checkGroupsSerialization(property: $property, context: $context)) {
                return true;
            }
        }

        return false;
    }

    private function checkGroupsSerialization(\ReflectionProperty $property, array $context): bool
    {
        // @TODO : wait an official fix or rebuild full context array https://github.com/api-platform/api-platform/issues/2594
        return $this->matchGroupsFromAttribute($property, Groups::class, 'groups', $context);
    }

    private function isGroupsExcluded(\ReflectionProperty $property, array $context): bool
    {
        return $this->matchGroupsFromAttribute($property, Relation::class, 'excludedGroups', $context);
    }

    private function matchGroupsFromAttribute(
        \ReflectionProperty $property,
        string $attributeClass,
        string $groupKey,
        array $context,
    ): bool {
        $attribute = $property->getAttributes($attributeClass, \ReflectionAttribute::IS_INSTANCEOF)[0] ?? null;

        if (null === $attribute || !isset($context['groups'])) {
            return false;
        }

        $arguments = $attribute->getArguments();

        $propertyGroups = $arguments[$groupKey] ?? $arguments[0][$groupKey] ?? $arguments[0] ?? [];

        return !empty(array_intersect($propertyGroups, $context['groups']));
    }

    /**
     * @throws \JsonException
     */
    private function makeVisitKey(string $resourceClass, ActiveRecordInterface $model, array $context): string
    {
        if (method_exists($model, 'getId')) {
            $id = $model->getId();
        } elseif (method_exists($model, 'getPrimaryKey')) {
            $pk = $model->getPrimaryKey();
            $id = \is_array($pk) ? json_encode($pk) : (string) $pk;
        } else {
            $id = 'obj#'.spl_object_id($model);
        }

        $groups = $context['groups'] ?? [];
        $groupsHash = md5(\is_array($groups) ? json_encode($groups, \JSON_THROW_ON_ERROR) : (string) $groups);

        return $resourceClass.'#'.$id.'@'.$groupsHash;
    }
}
