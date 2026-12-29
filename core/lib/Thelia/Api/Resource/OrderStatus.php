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
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use ApiPlatform\Metadata\QueryParameter;
use Propel\Runtime\Map\TableMap;
use Symfony\Component\Serializer\Annotation\Groups;
use Thelia\Api\Bridge\Propel\Filter\OrderFilter;
use Thelia\Api\Bridge\Propel\Filter\SearchFilter;
use Thelia\Api\State\Processor\OrderStatusProcessor;
use Thelia\Model\Map\OrderStatusTableMap;

#[ApiResource(
    operations: [
        new Post(
            uriTemplate: '/admin/order_statutes',
            processor: OrderStatusProcessor::class,
        ),
        new GetCollection(
            uriTemplate: '/admin/order_statutes',
        ),
        new Get(
            uriTemplate: '/admin/order_statutes/{id}',
            uriVariables: ['id'],
            normalizationContext: ['groups' => [self::GROUP_ADMIN_READ, self::GROUP_ADMIN_READ_SINGLE]],
        ),
        new Get(
            uriTemplate: '/admin/order_statutes/code/{code}',
            uriVariables: ['code'],
            normalizationContext: ['groups' => [self::GROUP_ADMIN_READ, self::GROUP_ADMIN_READ_SINGLE]],
        ),
        new Put(
            uriTemplate: '/admin/order_statutes/{id}',
            uriVariables: ['id'],
            processor: OrderStatusProcessor::class,
        ),
        new Patch(
            uriTemplate: '/admin/order_statutes/{id}',
            uriVariables: ['id'],
            processor: OrderStatusProcessor::class,
        ),
        new Delete(
            uriTemplate: '/admin/order_statutes/{id}',
            uriVariables: ['id'],
            processor: OrderStatusProcessor::class,
        ),
    ],
    normalizationContext: ['groups' => [self::GROUP_ADMIN_READ]],
    denormalizationContext: ['groups' => [self::GROUP_ADMIN_WRITE]],
)]
#[ApiResource(
    operations: [
        new Get(
            uriTemplate: '/front/order_statutes/{id}',
            uriVariables: ['id'],
        ),
        new Get(
            uriTemplate: '/front/order_statutes/code/{code}',
            uriVariables: ['code'],
        ),
        new GetCollection(
            uriTemplate: '/front/order_statutes',
        ),
    ],
    normalizationContext: ['groups' => [self::GROUP_FRONT_READ]],
)]
#[QueryParameter(key: 'id', filter: SearchFilter::class, property: 'id', filterContext: 'exact')]
#[QueryParameter(key: 'id[]', filter: SearchFilter::class, property: 'id', filterContext: 'exact')]
#[QueryParameter(key: 'code', filter: SearchFilter::class, property: 'code', filterContext: 'exact')]
#[QueryParameter(key: 'code[]', filter: SearchFilter::class, property: 'code', filterContext: 'exact')]
#[QueryParameter(key: 'order[position]', filter: OrderFilter::class, property: 'position')]
class OrderStatus extends AbstractTranslatableResource
{
    public const GROUP_ADMIN_READ = 'admin:order_status:read';
    public const GROUP_ADMIN_READ_SINGLE = 'admin:order_status:read:single';
    public const GROUP_ADMIN_WRITE = 'admin:order_status:write';
    public const GROUP_FRONT_READ = 'front:order_status:read';

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_FRONT_READ,
        Order::GROUP_ADMIN_READ,
        Order::GROUP_ADMIN_WRITE,
    ])]
    public ?int $id = null;

    #[ApiProperty(identifier: true)]
    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_ADMIN_WRITE,
        Order::GROUP_ADMIN_READ,
        Order::GROUP_FRONT_READ,
        self::GROUP_FRONT_READ,
    ])]
    public string $code;

    /**
     * The canonical code this status stands for, one of \Thelia\Model\OrderStatus::CANONICAL_CODES,
     * or null when the status stands for itself.
     */
    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_ADMIN_WRITE,
        Order::GROUP_FRONT_READ,
        self::GROUP_FRONT_READ,
    ])]
    public ?string $equivalentCode = null;

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_ADMIN_WRITE,
        Order::GROUP_ADMIN_READ,
        Order::GROUP_FRONT_READ,
        self::GROUP_FRONT_READ,
    ])]
    public ?string $color = '#c3c3c3';

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_ADMIN_WRITE,
        self::GROUP_FRONT_READ,
    ])]
    public ?int $position = null;

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_ADMIN_WRITE,
        self::GROUP_FRONT_READ,
    ])]
    public ?bool $protectedStatus = false;

    #[Groups([self::GROUP_ADMIN_READ])]
    public ?\DateTime $createdAt = null;

    #[Groups([self::GROUP_ADMIN_READ])]
    public ?\DateTime $updatedAt = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE, Order::GROUP_FRONT_READ])]
    public I18nCollection $i18ns;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(?int $id): self
    {
        $this->id = $id;

        return $this;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function setCode(string $code): self
    {
        $this->code = $code;

        return $this;
    }

    public function getEquivalentCode(): ?string
    {
        return $this->equivalentCode;
    }

    public function setEquivalentCode(?string $equivalentCode): self
    {
        $this->equivalentCode = $equivalentCode;

        return $this;
    }

    public function getColor(): ?string
    {
        return $this->color;
    }

    public function setColor(?string $color): self
    {
        $this->color = $color;

        return $this;
    }

    public function getPosition(): ?int
    {
        return $this->position;
    }

    public function setPosition(?int $position): self
    {
        $this->position = $position;

        return $this;
    }

    public function getProtectedStatus(): ?bool
    {
        return $this->protectedStatus;
    }

    public function setProtectedStatus(?bool $protectedStatus): self
    {
        $this->protectedStatus = $protectedStatus;

        return $this;
    }

    public function getCreatedAt(): ?\DateTime
    {
        return $this->createdAt;
    }

    public function setCreatedAt(?\DateTime $createdAt): self
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    public function getUpdatedAt(): ?\DateTime
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(?\DateTime $updatedAt): self
    {
        $this->updatedAt = $updatedAt;

        return $this;
    }

    public static function getPropelRelatedTableMap(): ?TableMap
    {
        return new OrderStatusTableMap();
    }

    public static function getI18nResourceClass(): string
    {
        return OrderStatusI18n::class;
    }
}
