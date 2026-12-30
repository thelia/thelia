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
use ApiPlatform\Metadata\QueryParameter;
use Propel\Runtime\Map\TableMap;
use Symfony\Component\Serializer\Annotation\Groups;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\LessThanOrEqual;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\PositiveOrZero;
use Symfony\Component\Validator\Constraints\Regex;
use Thelia\Api\Bridge\Propel\Filter\BooleanFilter;
use Thelia\Api\Bridge\Propel\Filter\OrderFilter;
use Thelia\Api\Bridge\Propel\Filter\SearchFilter;
use Thelia\Api\Security\PurchasePriceVoter;
use Thelia\Api\State\Processor\SupplierProcessor;
use Thelia\Domain\Purchasing\Enum\SupplierSendingMode;
use Thelia\Domain\Purchasing\Replenishment\ReplenishmentSettings;
use Thelia\Model\Map\SupplierTableMap;

/**
 * A supplier the shop buys from. Administration only: nothing of it reaches the storefront.
 * Written through the supplier service, so the listeners of the suppliers hear every change.
 */
#[ApiResource(
    operations: [
        new Post(
            uriTemplate: '/admin/suppliers',
            processor: SupplierProcessor::class,
        ),
        new GetCollection(
            uriTemplate: '/admin/suppliers',
        ),
        new Get(
            uriTemplate: '/admin/suppliers/{id}',
            normalizationContext: ['groups' => [self::GROUP_ADMIN_READ, self::GROUP_ADMIN_READ_SINGLE]],
        ),
        new Patch(
            uriTemplate: '/admin/suppliers/{id}',
            processor: SupplierProcessor::class,
        ),
        new Delete(
            uriTemplate: '/admin/suppliers/{id}',
            processor: SupplierProcessor::class,
        ),
    ],
    normalizationContext: ['groups' => [self::GROUP_ADMIN_READ]],
    denormalizationContext: ['groups' => [self::GROUP_ADMIN_WRITE]],
)]
#[QueryParameter(key: 'id', filter: SearchFilter::class, property: 'id')]
#[QueryParameter(key: 'id[]', filter: SearchFilter::class, property: 'id')]
#[QueryParameter(key: 'name', filter: SearchFilter::class, property: 'name')]
#[QueryParameter(key: 'name[]', filter: SearchFilter::class, property: 'name')]
#[QueryParameter(key: 'active', filter: BooleanFilter::class, property: 'active')]
#[QueryParameter(key: 'order[name]', filter: OrderFilter::class, property: 'name')]
#[QueryParameter(key: 'order[id]', filter: OrderFilter::class, property: 'id')]
class Supplier implements PropelResourceInterface
{
    use PropelResourceTrait;

    public const GROUP_ADMIN_READ = 'admin:supplier:read';
    public const GROUP_ADMIN_READ_SINGLE = 'admin:supplier:read:single';
    public const GROUP_ADMIN_WRITE = 'admin:supplier:write';

    #[Groups([self::GROUP_ADMIN_READ, SupplierContact::GROUP_ADMIN_READ, SupplierClosure::GROUP_ADMIN_READ, ProductSaleElementsSupplier::GROUP_ADMIN_READ])]
    public ?int $id = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE, ProductSaleElementsSupplier::GROUP_ADMIN_READ])]
    #[NotBlank(groups: [self::GROUP_ADMIN_WRITE])]
    #[Length(max: 255, groups: [self::GROUP_ADMIN_WRITE])]
    public ?string $name = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE])]
    #[ApiProperty(description: 'An inactive supplier keeps its links but is offered nowhere: the next linked supplier is ordered from.')]
    public ?bool $active = true;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE])]
    #[Email(groups: [self::GROUP_ADMIN_WRITE])]
    public ?string $orderEmail = null;

    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_ADMIN_WRITE])]
    public ?string $address1 = null;

    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_ADMIN_WRITE])]
    public ?string $address2 = null;

    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_ADMIN_WRITE])]
    public ?string $zipcode = null;

    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_ADMIN_WRITE])]
    public ?string $city = null;

    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_ADMIN_WRITE])]
    public ?int $countryId = null;

    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_ADMIN_WRITE])]
    public ?string $phone = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE])]
    #[ApiProperty(description: 'The currency of the prices of the supplier; the default currency of the shop when left empty at creation. Changing it keeps the prices as they are.')]
    public ?int $currencyId = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE])]
    #[ApiProperty(description: 'Calendar days from sending an order to its delivery, closures not counted. Null: unknown.')]
    #[PositiveOrZero(groups: [self::GROUP_ADMIN_WRITE])]
    #[LessThanOrEqual(value: ReplenishmentSettings::MAXIMUM_DAYS, groups: [self::GROUP_ADMIN_WRITE])]
    public ?int $leadTimeDays = null;

    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_ADMIN_WRITE])]
    #[ApiProperty(
        description: 'Minimum amount of an order excluding taxes, in the currency of the supplier. Null: none. Needs the right on the purchase prices, to read it and to write it.',
        security: 'is_granted("'.PurchasePriceVoter::VIEW.'")',
        securityPostDenormalize: 'is_granted("'.PurchasePriceVoter::UPDATE.'")',
    )]
    public ?string $minimumOrderAmount = null;

    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_ADMIN_WRITE])]
    #[ApiProperty(
        description: 'Amount excluding taxes from which delivery is free, in the currency of the supplier. Null: none. Needs the right on the purchase prices, to read it and to write it.',
        security: 'is_granted("'.PurchasePriceVoter::VIEW.'")',
        securityPostDenormalize: 'is_granted("'.PurchasePriceVoter::UPDATE.'")',
    )]
    public ?string $freeShippingAmount = null;

    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_ADMIN_WRITE])]
    public ?string $paymentTerms = null;

    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_ADMIN_WRITE])]
    #[ApiProperty(description: 'A note for the shop administrators, never sent to the supplier.')]
    public ?string $note = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE])]
    #[Choice(callback: [self::class, 'sendingModes'], groups: [self::GROUP_ADMIN_WRITE])]
    public ?string $sendingMode = null;

    #[Groups([self::GROUP_ADMIN_READ_SINGLE, self::GROUP_ADMIN_WRITE])]
    #[Regex(pattern: '/^([01]\d|2[0-3]):[0-5]\d$/', message: 'A sending time is written as hours and minutes, such as 17:00.', groups: [self::GROUP_ADMIN_WRITE])]
    #[ApiProperty(description: 'In the automatic sending mode, the hour the draft of the sales leaves, once a day (17:00 by default).')]
    public ?string $sendingTime = null;

    #[Groups([self::GROUP_ADMIN_READ])]
    public ?\DateTime $createdAt = null;

    #[Groups([self::GROUP_ADMIN_READ])]
    public ?\DateTime $updatedAt = null;

    /**
     * @return list<string>
     */
    public static function sendingModes(): array
    {
        return array_map(static fn (SupplierSendingMode $mode): string => $mode->value, SupplierSendingMode::cases());
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(?int $id): self
    {
        $this->id = $id;

        return $this;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(?string $name): self
    {
        $this->name = $name;

        return $this;
    }

    public function getActive(): ?bool
    {
        return $this->active;
    }

    public function setActive(?bool $active): self
    {
        $this->active = $active;

        return $this;
    }

    public function getOrderEmail(): ?string
    {
        return $this->orderEmail;
    }

    public function setOrderEmail(?string $orderEmail): self
    {
        $this->orderEmail = $orderEmail;

        return $this;
    }

    public function getAddress1(): ?string
    {
        return $this->address1;
    }

    public function setAddress1(?string $address1): self
    {
        $this->address1 = $address1;

        return $this;
    }

    public function getAddress2(): ?string
    {
        return $this->address2;
    }

    public function setAddress2(?string $address2): self
    {
        $this->address2 = $address2;

        return $this;
    }

    public function getZipcode(): ?string
    {
        return $this->zipcode;
    }

    public function setZipcode(?string $zipcode): self
    {
        $this->zipcode = $zipcode;

        return $this;
    }

    public function getCity(): ?string
    {
        return $this->city;
    }

    public function setCity(?string $city): self
    {
        $this->city = $city;

        return $this;
    }

    public function getCountryId(): ?int
    {
        return $this->countryId;
    }

    public function setCountryId(?int $countryId): self
    {
        $this->countryId = $countryId;

        return $this;
    }

    public function getPhone(): ?string
    {
        return $this->phone;
    }

    public function setPhone(?string $phone): self
    {
        $this->phone = $phone;

        return $this;
    }

    public function getCurrencyId(): ?int
    {
        return $this->currencyId;
    }

    public function setCurrencyId(?int $currencyId): self
    {
        $this->currencyId = $currencyId;

        return $this;
    }

    public function getLeadTimeDays(): ?int
    {
        return $this->leadTimeDays;
    }

    public function setLeadTimeDays(?int $leadTimeDays): self
    {
        $this->leadTimeDays = $leadTimeDays;

        return $this;
    }

    public function getMinimumOrderAmount(): ?string
    {
        return $this->minimumOrderAmount;
    }

    public function setMinimumOrderAmount(?string $minimumOrderAmount): self
    {
        $this->minimumOrderAmount = $minimumOrderAmount;

        return $this;
    }

    public function getFreeShippingAmount(): ?string
    {
        return $this->freeShippingAmount;
    }

    public function setFreeShippingAmount(?string $freeShippingAmount): self
    {
        $this->freeShippingAmount = $freeShippingAmount;

        return $this;
    }

    public function getPaymentTerms(): ?string
    {
        return $this->paymentTerms;
    }

    public function setPaymentTerms(?string $paymentTerms): self
    {
        $this->paymentTerms = $paymentTerms;

        return $this;
    }

    public function getNote(): ?string
    {
        return $this->note;
    }

    public function setNote(?string $note): self
    {
        $this->note = $note;

        return $this;
    }

    public function getSendingMode(): ?string
    {
        return $this->sendingMode;
    }

    public function setSendingMode(?string $sendingMode): self
    {
        $this->sendingMode = $sendingMode;

        return $this;
    }

    public function getSendingTime(): ?string
    {
        return $this->sendingTime;
    }

    /**
     * The model gives a time of the day; the resource keeps its hours and minutes.
     */
    public function setSendingTime(\DateTimeInterface|string|null $sendingTime): self
    {
        $this->sendingTime = $sendingTime instanceof \DateTimeInterface ? $sendingTime->format('H:i') : $sendingTime;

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
        return new SupplierTableMap();
    }
}
