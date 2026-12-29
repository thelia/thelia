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

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use Propel\Runtime\Map\TableMap;
use Symfony\Component\Serializer\Annotation\Groups;
use Thelia\Api\Bridge\Propel\Filter\BooleanFilter;
use Thelia\Api\Bridge\Propel\Filter\OrderFilter;
use Thelia\Api\Bridge\Propel\Filter\SearchFilter;
use Thelia\Model\Map\OrderReturnReasonTableMap;

#[ApiResource(
    operations: [
        new Post(
            uriTemplate: '/admin/order_return_reasons',
        ),
        new GetCollection(
            uriTemplate: '/admin/order_return_reasons',
        ),
        new Get(
            uriTemplate: '/admin/order_return_reasons/{id}',
            normalizationContext: ['groups' => [self::GROUP_ADMIN_READ, self::GROUP_ADMIN_READ_SINGLE]],
        ),
        new Patch(
            uriTemplate: '/admin/order_return_reasons/{id}',
        ),
        new Delete(
            uriTemplate: '/admin/order_return_reasons/{id}',
        ),
    ],
    normalizationContext: ['groups' => [self::GROUP_ADMIN_READ]],
    denormalizationContext: ['groups' => [self::GROUP_ADMIN_WRITE]],
)]
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/front/account/order_return_reasons',
        ),
        new Get(
            uriTemplate: '/front/account/order_return_reasons/{id}',
        ),
    ],
    normalizationContext: ['groups' => [self::GROUP_FRONT_READ]],
)]
#[QueryParameter(key: 'id', filter: SearchFilter::class, property: 'id', filterContext: 'exact')]
#[QueryParameter(key: 'id[]', filter: SearchFilter::class, property: 'id', filterContext: 'exact')]
#[QueryParameter(key: 'code', filter: SearchFilter::class, property: 'code', filterContext: 'exact')]
#[QueryParameter(key: 'code[]', filter: SearchFilter::class, property: 'code', filterContext: 'exact')]
#[QueryParameter(key: 'visible', filter: BooleanFilter::class, property: 'visible')]
#[QueryParameter(key: 'visible[]', filter: BooleanFilter::class, property: 'visible', filterContext: BooleanFilter::COLLECTION)]
#[QueryParameter(key: 'order[position]', filter: OrderFilter::class, property: 'position')]
class OrderReturnReason extends AbstractTranslatableResource
{
    public const GROUP_ADMIN_READ = 'admin:order_return_reason:read';
    public const GROUP_ADMIN_READ_SINGLE = 'admin:order_return_reason:read:single';
    public const GROUP_ADMIN_WRITE = 'admin:order_return_reason:write';
    public const GROUP_FRONT_READ = 'front:order_return_reason:read';

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_FRONT_READ,
        OrderReturn::GROUP_ADMIN_READ,
        OrderReturn::GROUP_FRONT_READ,
    ])]
    public ?int $id = null;

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_ADMIN_WRITE,
        self::GROUP_FRONT_READ,
    ])]
    public ?string $code = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE, self::GROUP_FRONT_READ])]
    public ?int $position = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE, self::GROUP_FRONT_READ])]
    public ?bool $visible = true;

    #[Groups([self::GROUP_ADMIN_READ])]
    public ?\DateTime $createdAt = null;

    #[Groups([self::GROUP_ADMIN_READ])]
    public ?\DateTime $updatedAt = null;

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_ADMIN_WRITE,
        self::GROUP_FRONT_READ,
        OrderReturn::GROUP_ADMIN_READ,
        OrderReturn::GROUP_FRONT_READ,
    ])]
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

    public function getCode(): ?string
    {
        return $this->code;
    }

    public function setCode(?string $code): self
    {
        $this->code = $code;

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

    public function getVisible(): ?bool
    {
        return $this->visible;
    }

    public function setVisible(?bool $visible): self
    {
        $this->visible = $visible;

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
        return new OrderReturnReasonTableMap();
    }

    public static function getI18nResourceClass(): string
    {
        return OrderReturnReasonI18n::class;
    }
}
