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
use ApiPlatform\Metadata\Link;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use ApiPlatform\Metadata\QueryParameter;
use Propel\Runtime\Map\TableMap;
use Symfony\Component\Serializer\Annotation\Groups;
use Symfony\Component\Validator\Constraints\NotNull;
use Thelia\Api\Bridge\Propel\Filter\BooleanFilter;
use Thelia\Model\Map\CountryTableMap;

#[ApiResource(
    operations: [
        new Post(
            uriTemplate: '/admin/countries',
            // Same as the collection: nothing exists yet to identify.
            uriVariables: [],
            validationContext: ['groups' => ['Default', self::VALIDATION_CREATE]],
        ),
        new GetCollection(
            uriTemplate: '/admin/countries',
            // The resource-level `id` link names the identifier of an item IRI; a collection has none.
            uriVariables: [],
        ),
        new Get(
            uriTemplate: '/admin/countries/{id}',
            normalizationContext: ['groups' => [self::GROUP_ADMIN_READ, self::GROUP_ADMIN_READ_SINGLE]],
        ),
        new Get(
            uriTemplate: '/admin/countries/iso/{isoalpha3}',
            uriVariables: ['isoalpha3'],
            normalizationContext: ['groups' => [self::GROUP_ADMIN_READ, self::GROUP_ADMIN_READ_SINGLE]],
        ),
        new Put(
            uriTemplate: '/admin/countries/{id}',
        ),
        new Patch(
            uriTemplate: '/admin/countries/{id}',
        ),
        new Delete(
            uriTemplate: '/admin/countries/{id}',
        ),
    ],
    uriVariables: [
        'id' => new Link(
            fromClass: Country::class,
            identifiers: ['id'],
        ),
    ],
    normalizationContext: ['groups' => [self::GROUP_ADMIN_READ]],
    denormalizationContext: ['groups' => [self::GROUP_ADMIN_WRITE]],
)]
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/front/countries',
            // The resource-level `id` link names the identifier of an item IRI; a collection has none.
            uriVariables: [],
        ),
        new Get(
            uriTemplate: '/front/countries/{id}',
            normalizationContext: ['groups' => [self::GROUP_FRONT_READ, self::GROUP_FRONT_READ_SINGLE]],
        ),
        new Get(
            uriTemplate: '/front/countries/iso/{isoalpha3}',
            uriVariables: ['isoalpha3'],
            normalizationContext: ['groups' => [self::GROUP_FRONT_READ, self::GROUP_FRONT_READ_SINGLE]],
        ),
    ],
    uriVariables: [
        'id' => new Link(
            fromClass: Country::class,
            identifiers: ['id'],
        ),
    ],
    normalizationContext: ['groups' => [self::GROUP_FRONT_READ]],
)]
#[QueryParameter(key: 'visible', filter: BooleanFilter::class, property: 'visible')]
class Country extends AbstractTranslatableResource
{
    public const GROUP_ADMIN_READ = 'admin:country:read';
    public const GROUP_ADMIN_READ_SINGLE = 'admin:country:read:single';
    public const GROUP_ADMIN_WRITE = 'admin:country:write';
    public const GROUP_FRONT_READ = 'front:country:read';
    public const GROUP_FRONT_READ_SINGLE = 'front:country:read:single';

    /** A change that leaves out what a creation asks for keeps what is stored. */
    public const string VALIDATION_CREATE = 'country:create';

    #[Groups([
        self::GROUP_ADMIN_READ,
        self::GROUP_FRONT_READ,
        Order::GROUP_ADMIN_READ_SINGLE,
        Cart::GROUP_ADMIN_READ_SINGLE,
        Cart::GROUP_FRONT_READ_SINGLE,
        Customer::GROUP_ADMIN_READ_SINGLE,
        Address::GROUP_ADMIN_READ,
        Address::GROUP_FRONT_READ,
        State::GROUP_ADMIN_READ_SINGLE,
        State::GROUP_ADMIN_READ,
        TaxRuleCountry::GROUP_ADMIN_READ,
        OrderAddress::GROUP_ADMIN_WRITE,
        Order::GROUP_FRONT_READ_SINGLE,
    ])]
    public ?int $id = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_FRONT_READ, self::GROUP_ADMIN_WRITE])]
    public bool $visible;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_FRONT_READ, self::GROUP_ADMIN_WRITE, Order::GROUP_ADMIN_READ_SINGLE, Order::GROUP_FRONT_READ_SINGLE, Address::GROUP_FRONT_READ])]
    #[NotNull(groups: [self::VALIDATION_CREATE])]
    public string $isocode;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_FRONT_READ, self::GROUP_ADMIN_WRITE, Order::GROUP_ADMIN_READ_SINGLE, Order::GROUP_FRONT_READ_SINGLE, Address::GROUP_FRONT_READ])]
    public ?string $isoalpha2 = null;

    #[ApiProperty(identifier: true)]
    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_FRONT_READ,  self::GROUP_ADMIN_WRITE, Order::GROUP_ADMIN_READ_SINGLE, Order::GROUP_FRONT_READ_SINGLE, Address::GROUP_FRONT_READ])]
    public ?string $isoalpha3 = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_FRONT_READ, self::GROUP_ADMIN_WRITE])]
    public ?bool $hasStates = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_FRONT_READ, self::GROUP_ADMIN_WRITE])]
    public ?bool $needZipCode = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_FRONT_READ, self::GROUP_ADMIN_WRITE])]
    public ?string $zipCodeFormat = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_FRONT_READ, self::GROUP_ADMIN_WRITE])]
    public ?bool $byDefault = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_FRONT_READ, self::GROUP_ADMIN_WRITE])]
    public ?bool $shopCountry = null;

    #[Groups([self::GROUP_ADMIN_READ])]
    public ?\DateTime $createdAt = null;

    #[Groups([self::GROUP_ADMIN_READ])]
    public ?\DateTime $updatedAt = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_FRONT_READ, self::GROUP_ADMIN_WRITE, Order::GROUP_FRONT_READ_SINGLE, Address::GROUP_FRONT_READ])]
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

    public function isVisible(): bool
    {
        return $this->visible;
    }

    public function setVisible(bool $visible): self
    {
        $this->visible = $visible;

        return $this;
    }

    public function getIsocode(): string
    {
        return $this->isocode;
    }

    public function setIsocode(string $isocode): self
    {
        $this->isocode = $isocode;

        return $this;
    }

    public function getIsoalpha2(): ?string
    {
        return $this->isoalpha2;
    }

    public function setIsoalpha2(?string $isoalpha2): self
    {
        $this->isoalpha2 = $isoalpha2;

        return $this;
    }

    public function getIsoalpha3(): ?string
    {
        return $this->isoalpha3;
    }

    public function setIsoalpha3(?string $isoalpha3): self
    {
        $this->isoalpha3 = $isoalpha3;

        return $this;
    }

    public function getHasStates(): ?bool
    {
        return $this->hasStates;
    }

    public function setHasStates(?bool $hasStates): self
    {
        $this->hasStates = $hasStates;

        return $this;
    }

    public function getNeedZipCode(): ?bool
    {
        return $this->needZipCode;
    }

    public function setNeedZipCode(?bool $needZipCode): self
    {
        $this->needZipCode = $needZipCode;

        return $this;
    }

    public function getZipCodeFormat(): ?string
    {
        return $this->zipCodeFormat;
    }

    public function setZipCodeFormat(?string $zipCodeFormat): self
    {
        $this->zipCodeFormat = $zipCodeFormat;

        return $this;
    }

    public function getByDefault(): ?bool
    {
        return $this->byDefault;
    }

    public function setByDefault(?bool $byDefault): self
    {
        $this->byDefault = $byDefault;

        return $this;
    }

    public function getShopCountry(): ?bool
    {
        return $this->shopCountry;
    }

    public function setShopCountry(?bool $shopCountry): self
    {
        $this->shopCountry = $shopCountry;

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
        return new CountryTableMap();
    }

    public static function getI18nResourceClass(): string
    {
        return CountryI18n::class;
    }
}
