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

namespace Thelia\Api\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use Propel\Runtime\Map\TableMap;
use Symfony\Component\Serializer\Annotation\Groups;
use Symfony\Component\Serializer\Attribute\Context;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotNull;
use Thelia\Api\Bridge\Propel\Attribute\Relation;
use Thelia\Api\Bridge\Propel\Filter\SearchFilter;
use Thelia\Api\State\Processor\SupplierClosureProcessor;
use Thelia\Model\Map\SupplierClosureTableMap;

/**
 * A period a supplier ships nothing, first and last day included: the lead time does not
 * run during it. Administration only; a closure is added or removed, never edited.
 */
#[ApiResource(
    operations: [
        new Post(uriTemplate: '/admin/supplier_closures', processor: SupplierClosureProcessor::class),
        new GetCollection(uriTemplate: '/admin/supplier_closures'),
        new Get(uriTemplate: '/admin/supplier_closures/{id}'),
        new Delete(uriTemplate: '/admin/supplier_closures/{id}', processor: SupplierClosureProcessor::class),
    ],
    normalizationContext: ['groups' => [self::GROUP_ADMIN_READ]],
    denormalizationContext: ['groups' => [self::GROUP_ADMIN_WRITE]],
)]
#[QueryParameter(key: 'id', filter: SearchFilter::class, property: 'id')]
#[QueryParameter(key: 'id[]', filter: SearchFilter::class, property: 'id')]
#[QueryParameter(key: 'supplier.id', filter: SearchFilter::class, property: 'supplier.id', filterContext: ['strategy' => 'exact', 'fieldPath' => 'supplier_closure.supplier_id'])]
class SupplierClosure implements PropelResourceInterface
{
    use PropelResourceTrait;

    public const GROUP_ADMIN_READ = 'admin:supplier_closure:read';
    public const GROUP_ADMIN_WRITE = 'admin:supplier_closure:write';

    #[Groups([self::GROUP_ADMIN_READ])]
    public ?int $id = null;

    #[Relation(targetResource: Supplier::class)]
    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE])]
    #[NotNull(groups: [self::GROUP_ADMIN_WRITE])]
    public ?Supplier $supplier = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE])]
    #[NotNull(groups: [self::GROUP_ADMIN_WRITE])]
    #[Context(normalizationContext: [DateTimeNormalizer::FORMAT_KEY => 'Y-m-d'])]
    #[ApiProperty(schema: ['type' => ['string', 'null'], 'format' => 'date'])]
    public ?\DateTime $startsOn = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE])]
    #[NotNull(groups: [self::GROUP_ADMIN_WRITE])]
    #[Context(normalizationContext: [DateTimeNormalizer::FORMAT_KEY => 'Y-m-d'])]
    #[ApiProperty(schema: ['type' => ['string', 'null'], 'format' => 'date'])]
    public ?\DateTime $endsOn = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE])]
    #[Length(max: 255, groups: [self::GROUP_ADMIN_WRITE])]
    public ?string $label = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(?int $id): self
    {
        $this->id = $id;

        return $this;
    }

    public function getSupplier(): ?Supplier
    {
        return $this->supplier;
    }

    public function setSupplier(?Supplier $supplier): self
    {
        $this->supplier = $supplier;

        return $this;
    }

    public function getStartsOn(): ?\DateTime
    {
        return $this->startsOn;
    }

    public function setStartsOn(?\DateTime $startsOn): self
    {
        $this->startsOn = $startsOn;

        return $this;
    }

    public function getEndsOn(): ?\DateTime
    {
        return $this->endsOn;
    }

    public function setEndsOn(?\DateTime $endsOn): self
    {
        $this->endsOn = $endsOn;

        return $this;
    }

    public function getLabel(): ?string
    {
        return $this->label;
    }

    public function setLabel(?string $label): self
    {
        $this->label = $label;

        return $this;
    }

    public static function getPropelRelatedTableMap(): ?TableMap
    {
        return new SupplierClosureTableMap();
    }
}
