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

namespace Thelia\Api\Bridge\Propel\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use ApiPlatform\State\ProcessorInterface;
use Propel\Runtime\ActiveQuery\ModelCriteria;
use Propel\Runtime\ActiveRecord\ActiveRecordInterface;
use Propel\Runtime\Collection\Collection;
use Propel\Runtime\Propel;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactoryInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Api\Bridge\Propel\Attribute\Relation;
use Thelia\Api\Bridge\Propel\Event\ResourcePersistedEvent;
use Thelia\Api\Bridge\Propel\Service\ApiResourcePropelTransformerService;
use Thelia\Api\Controller\Admin\PostItemFileController;
use Thelia\Api\Resource\ItemFileResourceInterface;
use Thelia\Api\Resource\PropelResourceInterface;
use Thelia\Api\Resource\ResourceAddonInterface;
use Thelia\Api\Resource\TranslatableResourceInterface;
use Thelia\Api\Security\AdminApiModuleAccess;
use Thelia\Api\Security\NestedResourceReach;
use Thelia\Config\DatabaseConfiguration;
use Thelia\Core\Routing\Rewriting\Exception\RewrittenUrlNeedsTitleException;

readonly class PropelPersistProcessor implements ProcessorInterface
{
    /** String too long, number out of range, invalid date: what was sent does not fit, the server did not fail. */
    private const array VALUE_REFUSED_SQL_STATES = ['22001', '22003', '22007'];

    public function __construct(
        private ApiResourcePropelTransformerService $apiResourcePropelTransformerService,
        private RequestStack $requestStack,
        private ?EventDispatcherInterface $eventDispatcher = null,
        private ?ClassMetadataFactoryInterface $classMetadataFactory = null,
        private ?AdminApiModuleAccess $moduleAccess = null,
        private ?NestedResourceReach $nestedResourceReach = null,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        if (isset($uriVariables['id'])) {
            $data->setId($uriVariables['id']);
        }

        $this->nestedResourceReach?->check($data, $operation);

        $propelModel = $this->apiResourcePropelTransformerService->resourceToModel(data: $data, operation: $operation, context: $context);

        if (isset($uriVariables['id'])) {
            $propelModel->setId($uriVariables['id']);
        }

        $this->moduleAccess?->checkWrittenModule($propelModel, $operation);

        $resourceAddons = [];
        $created = false;

        $connection = Propel::getWriteConnection(DatabaseConfiguration::THELIA_CONNECTION_NAME);
        $connection->beginTransaction();

        try {
            $this->beforeSave($data, $operation, $propelModel);
            $this->dropBlankTranslations($data, $propelModel);
            $implementsItemFileResource =
                \in_array(ItemFileResourceInterface::class, class_implements($data), true)
                && PostItemFileController::class === $operation->getController();

            if ($implementsItemFileResource) {
                $propelModel->setNew(false);
            }

            // Read before save(), which marks the model as no longer new.
            $created = $propelModel->isNew();

            $propelModel->save();

            if (!$implementsItemFileResource) {
                $resourceAddons = $this->manageResourceAddons($propelModel, $data, $operation);
            }

            $connection->commit();

            $propelModel->reload();

            $data->setId($propelModel->getId());
        } catch (RewrittenUrlNeedsTitleException $exception) {
            $connection->rollBack();

            throw new UnprocessableEntityHttpException(\sprintf('i18ns[%s].title: a language is added with its title, which its url is built from.', $exception->locale), $exception);
        } catch (\Throwable $exception) {
            $connection->rollBack();

            throw $this->valueRefusedByItsColumn($exception) ?? $exception;
        }

        // Written and committed, addons included: whatever keeps itself in step with
        // the catalog can now hear of it, the way it hears of a back-office edit
        // through its action.
        $this->eventDispatcher?->dispatch(new ResourcePersistedEvent(
            $data::class,
            $propelModel,
            $created ? ResourcePersistedEvent::OPERATION_CREATE : ResourcePersistedEvent::OPERATION_WRITE,
        ));

        /** @var ?Post $postOperation */
        $postOperation = $context['operation'] ?? $operation;

        if (null !== $postOperation) {
            $data = $this->apiResourcePropelTransformerService->modelToResource(
                resourceClass: $data::class,
                propelModel: $propelModel,
                // The model instance is the one the provider read before the write,
                // so its joined i18n columns still hold the replaced values. Only
                // the translation getters know what was just saved.
                context: [
                    ...($postOperation->getNormalizationContext() ?? []),
                    ApiResourcePropelTransformerService::STALE_I18N_VIRTUAL_COLUMNS => true,
                ],
                withAddon: false,
            );

            foreach ($resourceAddons as $addonShortName => $addon) {
                $data->setResourceAddon($addonShortName, $addon);
            }
        }

        return $data;
    }

    private function valueRefusedByItsColumn(\Throwable $failure): ?UnprocessableEntityHttpException
    {
        for ($current = $failure; null !== $current; $current = $current->getPrevious()) {
            if ($current instanceof \PDOException && \in_array((string) ($current->errorInfo[0] ?? ''), self::VALUE_REFUSED_SQL_STATES, true)) {
                $column = 1 === preg_match("/column '([^']+)'/", $current->getMessage(), $matches) ? $matches[1] : null;

                return new UnprocessableEntityHttpException(
                    null === $column ? 'A value is too long or out of range.' : \sprintf('The value of "%s" is too long or out of range.', $column),
                    $failure,
                );
            }
        }

        return null;
    }

    private function beforeSave(mixed $data, Operation $operation, ActiveRecordInterface &$propelModel): void
    {
        if (!\in_array($operation::class, [Patch::class, Put::class], true)) {
            $propelModel->setNew(true);

            return;
        }

        $propelModel->setNew(false);

        if (is_subclass_of($data, TranslatableResourceInterface::class) && $operation instanceof Put && method_exists($data, 'getI18ns')) {
            $i18nResourceClass = $data::getI18nResourceClass();
            $array = explode('\\', $i18nResourceClass);
            $i18nGetter = 'get'.end($array).'s';
            $i18nRemove = 'remove'.end($array);

            if (method_exists($propelModel, $i18nGetter)) {
                $sentTranslations = iterator_to_array($data->getI18ns());

                foreach ($propelModel->{$i18nGetter}() as $i18n) {
                    if (!$i18n->isNew() && !isset($sentTranslations[$i18n->getLocale()]) && method_exists($propelModel, $i18nRemove)) {
                        $propelModel->{$i18nRemove}($i18n);
                    }
                }
            }
        }

        $reflector = new \ReflectionClass($data);

        foreach ($reflector->getProperties() as $property) {
            $propelGetter = 'get'.ucfirst($property->getName());

            foreach ($property->getAttributes(Relation::class) as $relationAttribute) {
                if (isset($relationAttribute->getArguments()['targetResource'])) {
                    $reflectorChild = new \ReflectionClass($relationAttribute->getArguments()['targetResource']);
                    $compositeIdentifiers = $this->apiResourcePropelTransformerService->getResourceCompositeIdentifierValues(reflector: $reflectorChild, param: 'keys');

                    if ([] === $compositeIdentifiers || !$propelModel->{$propelGetter}() instanceof Collection) {
                        continue;
                    }

                    foreach ($propelModel->{$propelGetter}()->getData() as $item) {
                        /** @var ModelCriteria $queryClass */
                        $queryClass = $item::class.'Query';

                        /** @var ModelCriteria $query */
                        $query = $queryClass::create();

                        foreach ($compositeIdentifiers as $compositeIdentifier) {
                            $filter = 'filterBy'.ucfirst((string) $compositeIdentifier).'Id';
                            $getter = 'get'.ucfirst((string) $compositeIdentifier).'Id';

                            if (!method_exists($item, $getter) || !method_exists($query, $filter)) {
                                return;
                            }

                            $id = $item->{$getter}();
                            $query->{$filter}($id);
                        }

                        if (null !== $query->findOne()) {
                            $item->setNew(false);
                        }
                    }
                }
            }
        }
    }

    /**
     * Reading a model in a language it has no text in leaves a new translation without any text
     * on it. Saved along with the model, it stores a blank row, or fails where the rewritten url
     * is built from the title.
     */
    private function dropBlankTranslations(mixed $data, ActiveRecordInterface $propelModel): void
    {
        if (!$data instanceof TranslatableResourceInterface) {
            return;
        }

        $i18nGetter = 'get'.(new \ReflectionClass($data::getI18nResourceClass()))->getShortName().'s';

        if (!method_exists($propelModel, $i18nGetter)) {
            return;
        }

        $translations = $propelModel->{$i18nGetter}();

        foreach ($translations->getArrayCopy() as $position => $translation) {
            if (!$translation->isNew()) {
                continue;
            }

            $texts = array_filter(
                $translation->getModifiedColumns(),
                static fn (string $column): bool => !str_ends_with($column, '.id') && !str_ends_with($column, '.locale'),
            );

            if ([] === $texts) {
                $translations->remove($position);
            }
        }
    }

    private function manageResourceAddons(
        ActiveRecordInterface $propelModel,
        PropelResourceInterface $data,
        Operation $operation,
    ): array {
        $resourceAddons = [];
        $jsonData = $this->requestPayload();
        $resourceAddonDefinitions = $this->apiResourcePropelTransformerService->getResourceAddonDefinitions($data::class);

        foreach ($resourceAddonDefinitions as $addonShortName => $addonClass) {
            $addonData = \is_array($jsonData[$addonShortName] ?? null)
                ? $this->writableAddonData($addonClass, $jsonData[$addonShortName], $operation)
                : [];

            if ([] === $addonData) {
                $resourceAddons[$addonShortName] = null;
                continue;
            }

            if (is_subclass_of($addonClass, ResourceAddonInterface::class)) {
                $addon = (new $addonClass())->buildFromArray($addonData, $data);
                $addon->doSave($propelModel, $data);
                $resourceAddons[$addonShortName] = $addon;
            }
        }

        return $resourceAddons;
    }

    /**
     * The part of an addon payload the operation is allowed to write.
     *
     * The addon is read from the raw request body, past the serializer, so its
     * fields have to be held to the denormalization groups of the operation the
     * way the resource's own fields are: a field reserved to the administration
     * is dropped from a front write, and so is a field the addon does not declare.
     * An operation without groups writes every declared field.
     *
     * @param array<string, mixed> $addonData
     *
     * @return array<string, mixed>
     */
    private function writableAddonData(string $addonClass, array $addonData, Operation $operation): array
    {
        if (!$this->classMetadataFactory instanceof ClassMetadataFactoryInterface) {
            return $addonData;
        }

        $attributes = $this->classMetadataFactory->getMetadataFor($addonClass)->getAttributesMetadata();
        $operationGroups = $operation->getDenormalizationContext()['groups'] ?? null;
        $operationGroups = null === $operationGroups ? null : (array) $operationGroups;

        return array_filter(
            $addonData,
            static function (string|int $field) use ($attributes, $operationGroups): bool {
                if (!isset($attributes[$field])) {
                    return false;
                }

                if (null === $operationGroups || \in_array('*', $operationGroups, true)) {
                    return true;
                }

                $fieldGroups = $attributes[$field]->getGroups();

                return \in_array('*', $fieldGroups, true) || [] !== array_intersect($fieldGroups, $operationGroups);
            },
            \ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * The JSON body of the API request being processed, or nothing.
     *
     * Addons are declared in that body, and this processor is not only reached
     * from an API request: a theme controller, a console command or a test
     * writes a resource through it with no request at all, or with a
     * form-encoded body. None of those carries addons, and none of them is an
     * error - decoding what is not JSON used to throw a JsonException and force
     * the caller to redo the Propel mapping by hand.
     *
     * @return array<string, mixed>
     */
    private function requestPayload(): array
    {
        $content = $this->requestStack->getMainRequest()?->getContent();

        if (!\is_string($content) || '' === trim($content)) {
            return [];
        }

        try {
            $decoded = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return \is_array($decoded) ? $decoded : [];
    }
}
