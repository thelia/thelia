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
use Propel\Runtime\ActiveQuery\ModelCriteria;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Serializer\NameConverter\NameConverterInterface;
use Thelia\Api\Bridge\Propel\Attribute\Relation;
use Thelia\Api\Resource\TranslatableResourceInterface;
use Thelia\Model\Lang;

abstract class AbstractFilter implements FilterInterface
{
    protected LoggerInterface $logger;

    public function __construct(
        ?LoggerInterface $logger = null,
        protected ?array $properties = null,
        protected ?NameConverterInterface $nameConverter = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * The same filter, narrowed to the given properties: what a query parameter declaring it on one
     * property applies and describes.
     *
     * @param array<string, mixed>|null $properties
     */
    public function withProperties(?array $properties): static
    {
        $filter = clone $this;
        $filter->properties = $properties;

        return $filter;
    }

    public function apply(ModelCriteria $query, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        foreach ($context['filters'] as $property => $value) {
            $this->filterProperty($this->denormalizePropertyName($property), $value, $query, $resourceClass, $operation, $context);
        }
    }

    /**
     * Passes a property through the filter.
     */
    abstract protected function filterProperty(string $property, $value, ModelCriteria $query, string $resourceClass, ?Operation $operation = null, array $context = []): void;

    protected function getProperties(): ?array
    {
        return $this->properties;
    }

    protected function getLogger(): LoggerInterface
    {
        return $this->logger;
    }

    /**
     * Determines whether the given property is enabled.
     */
    protected function isPropertyEnabled(string $property, string $resourceClass): bool
    {
        if (null === $this->properties) {
            return false;
        }

        return \array_key_exists($property, $this->properties);
    }

    protected function denormalizePropertyName(string|int $property): string
    {
        if (!$this->nameConverter instanceof NameConverterInterface) {
            return (string) $property;
        }

        return implode('.', array_map($this->nameConverter->denormalize(...), explode('.', (string) $property)));
    }

    protected function normalizePropertyName(string $property): string
    {
        if (!$this->nameConverter instanceof NameConverterInterface) {
            return $property;
        }

        return implode('.', array_map($this->nameConverter->normalize(...), explode('.', $property)));
    }

    protected function getReflectionProperty(string $propertyName, string $class): ?\ReflectionProperty
    {
        $propertyParts = explode('.', $propertyName);

        $classProperties = array_reduce(
            (new \ReflectionClass($class))->getProperties(),
            static function (array $carry, \ReflectionProperty $property): array {
                $carry[$property->getName()] = $property;

                return $carry;
            },
            [],
        );

        if (\count($propertyParts) > 1) {
            /** @var \ReflectionProperty $relationProperty */
            $relationProperty = $classProperties[$propertyParts[0]] ?? null;

            if (null === $relationProperty) {
                return null;
            }

            foreach ($relationProperty->getAttributes(Relation::class) as $relationAttribute) {
                $targetClass = $relationAttribute->getArguments()['targetResource'];

                if (null === $targetClass) {
                    continue;
                }

                $subPropertyName = substr($propertyName, strpos($propertyName, '.') + 1);
                $reflectionProperty = $this->getReflectionProperty($subPropertyName, $targetClass);

                if ($reflectionProperty instanceof \ReflectionProperty) {
                    return $reflectionProperty;
                }
            }
        }

        return $classProperties[$propertyName] ?? null;
    }

    /**
     * A value the database cannot read as a date is the client's mistake: API Platform's
     * own exception makes it a 400, where Propel's would surface as a server error.
     */
    protected function dateValue(string $parameter, mixed $value): string
    {
        if (\is_string($value) && '' !== trim($value)) {
            try {
                new \DateTimeImmutable($value);

                return $value;
            } catch (\Exception) {
            }
        }

        throw new InvalidArgumentException(\sprintf('The "%s" filter expects a date.', $parameter));
    }

    protected function getPropertyQueryPath(
        ModelCriteria $query,
        string $property,
        array $context,
    ): string {
        $resourceClass = $context['resource_class'];

        // Check if we are on a localized field
        if (!str_contains($property, '.') && !property_exists($resourceClass, $property) && is_subclass_of($resourceClass, TranslatableResourceInterface::class)) {
            return $this->getLocalizedPropertyQueryPath($query, $property, $context);
        }

        // For non-relation properties, use table name directly
        if (!str_contains($property, '.')) {
            $tableName = $query->getTableMap()->getName();
            $column = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $property));

            return strtolower($tableName.'.'.$column);
        }

        // For relation properties (e.g., 'attribute.id' or 'contentFolders.folder.id'),
        $resourceReflector = new \ReflectionClass($resourceClass);
        $baseAlias = strtolower($resourceReflector->getShortName()).'_';

        $propertyParts = explode('.', $property);

        // The last part is the field name, all previous parts are relation names
        $field = array_pop($propertyParts);

        // Build the join alias by concatenating all relation parts
        $joinAlias = trim($baseAlias.strtolower(implode('_', $propertyParts)), '_');

        // Transform php field to DB column name
        $column = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $field));

        return strtolower($joinAlias.'.'.$column);
    }

    protected function getLocalizedPropertyQueryPath(
        ModelCriteria $query,
        string $property,
        array $context,
    ) {
        $locale = $context['filters']['locale'] ?? Lang::getDefaultLanguage()->getLocale();

        // The locale names the i18n join alias, so only a locale the eager loading
        // extension actually joined (an active language) can be filtered or sorted on.
        $activeLocales = array_map(static fn (Lang $lang): string => $lang->getLocale(), Lang::getActiveLangs()->getData());

        if (!\is_string($locale) || !\in_array($locale, $activeLocales, true)) {
            throw new InvalidArgumentException(\sprintf('Unknown locale "%s" for filtering "%s". Active locales: %s', \is_scalar($locale) ? (string) $locale : \gettype($locale), $property, implode(', ', $activeLocales)));
        }

        return str_replace('_', '', $query->getTableMap()->getName()).'_lang_'.$locale.'.'.$property;
    }
}
