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
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\LessThanOrEqual;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Constraints\Positive;
use Symfony\Component\Validator\Constraints\PositiveOrZero;
use Thelia\Api\Bridge\Propel\Attribute\Relation;
use Thelia\Api\Bridge\Propel\Filter\SearchFilter;
use Thelia\Api\Security\PurchasePriceVoter;
use Thelia\Api\State\Processor\ProductSaleElementsSupplierProcessor;
use Thelia\Domain\Purchasing\Replenishment\ReplenishmentSettings;
use Thelia\Model\Map\ProductSaleElementsSupplierTableMap;

/**
 * How a product sale element is bought from a supplier: reference, price, pack, minimum,
 * own lead time. The first supplier linked to a sale element becomes its main one, and a
 * sale element never has two. Administration only; the price needs the right on the
 * purchase prices on top of the one on the suppliers, to be read as to be written.
 */
#[ApiResource(
    operations: [
        new Post(uriTemplate: '/admin/product_sale_elements_suppliers', processor: ProductSaleElementsSupplierProcessor::class),
        new GetCollection(uriTemplate: '/admin/product_sale_elements_suppliers'),
        new Get(uriTemplate: '/admin/product_sale_elements_suppliers/{id}'),
        new Patch(uriTemplate: '/admin/product_sale_elements_suppliers/{id}', processor: ProductSaleElementsSupplierProcessor::class),
        new Delete(uriTemplate: '/admin/product_sale_elements_suppliers/{id}', processor: ProductSaleElementsSupplierProcessor::class),
    ],
    normalizationContext: ['groups' => [self::GROUP_ADMIN_READ]],
    denormalizationContext: ['groups' => [self::GROUP_ADMIN_WRITE]],
)]
#[QueryParameter(key: 'id', filter: SearchFilter::class, property: 'id')]
#[QueryParameter(key: 'id[]', filter: SearchFilter::class, property: 'id')]
#[QueryParameter(key: 'supplier.id', filter: SearchFilter::class, property: 'supplier.id', filterContext: ['strategy' => 'exact', 'fieldPath' => 'product_sale_elements_supplier.supplier_id'])]
#[QueryParameter(key: 'productSaleElements.id', filter: SearchFilter::class, property: 'productSaleElements.id', filterContext: ['strategy' => 'exact', 'fieldPath' => 'product_sale_elements_supplier.product_sale_elements_id'])]
class ProductSaleElementsSupplier implements PropelResourceInterface
{
    use PropelResourceTrait;

    public const GROUP_ADMIN_READ = 'admin:product_sale_elements_supplier:read';
    public const GROUP_ADMIN_WRITE = 'admin:product_sale_elements_supplier:write';

    #[Groups([self::GROUP_ADMIN_READ])]
    public ?int $id = null;

    #[Relation(targetResource: Supplier::class)]
    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE])]
    #[NotNull(groups: [self::GROUP_ADMIN_WRITE])]
    public ?Supplier $supplier = null;

    #[Relation(targetResource: ProductSaleElements::class)]
    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE])]
    #[NotNull(groups: [self::GROUP_ADMIN_WRITE])]
    public ?ProductSaleElements $productSaleElements = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE])]
    #[Length(max: 255, groups: [self::GROUP_ADMIN_WRITE])]
    public ?string $supplierRef = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE])]
    #[ApiProperty(
        description: 'Unit price excluding taxes, in the currency of the supplier. Null: not entered. Needs the right on the purchase prices.',
        security: 'is_granted("'.PurchasePriceVoter::VIEW.'")',
        securityPostDenormalize: 'is_granted("'.PurchasePriceVoter::UPDATE.'")',
    )]
    public ?string $price = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE])]
    #[ApiProperty(description: 'The supplier sells by this many units (6, 12). Null: by the unit.')]
    #[Positive(groups: [self::GROUP_ADMIN_WRITE])]
    public ?float $packQuantity = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE])]
    #[PositiveOrZero(groups: [self::GROUP_ADMIN_WRITE])]
    public ?float $minimumQuantity = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE])]
    #[ApiProperty(description: 'Own lead time in days, before the one of the supplier. Null: the one of the supplier.')]
    #[PositiveOrZero(groups: [self::GROUP_ADMIN_WRITE])]
    #[LessThanOrEqual(value: ReplenishmentSettings::MAXIMUM_DAYS, groups: [self::GROUP_ADMIN_WRITE])]
    public ?int $leadTimeDays = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE])]
    #[ApiProperty(description: 'True to make this supplier the main one of the sale element; the previous main one is no longer. Setting it to false changes nothing: another link has to be made main.')]
    public ?bool $isMain = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE])]
    public ?bool $doNotReorder = null;

    #[Groups([self::GROUP_ADMIN_READ])]
    public ?int $position = null;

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

    public function getProductSaleElements(): ?ProductSaleElements
    {
        return $this->productSaleElements;
    }

    public function setProductSaleElements(?ProductSaleElements $productSaleElements): self
    {
        $this->productSaleElements = $productSaleElements;

        return $this;
    }

    public function getSupplierRef(): ?string
    {
        return $this->supplierRef;
    }

    public function setSupplierRef(?string $supplierRef): self
    {
        $this->supplierRef = $supplierRef;

        return $this;
    }

    public function getPrice(): ?string
    {
        return $this->price;
    }

    public function setPrice(?string $price): self
    {
        $this->price = $price;

        return $this;
    }

    public function getPackQuantity(): ?float
    {
        return $this->packQuantity;
    }

    public function setPackQuantity(?float $packQuantity): self
    {
        $this->packQuantity = $packQuantity;

        return $this;
    }

    public function getMinimumQuantity(): ?float
    {
        return $this->minimumQuantity;
    }

    public function setMinimumQuantity(?float $minimumQuantity): self
    {
        $this->minimumQuantity = $minimumQuantity;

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

    public function getIsMain(): ?bool
    {
        return $this->isMain;
    }

    public function setIsMain(?bool $isMain): self
    {
        $this->isMain = $isMain;

        return $this;
    }

    public function getDoNotReorder(): ?bool
    {
        return $this->doNotReorder;
    }

    public function setDoNotReorder(?bool $doNotReorder): self
    {
        $this->doNotReorder = $doNotReorder;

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

    public static function getPropelRelatedTableMap(): ?TableMap
    {
        return new ProductSaleElementsSupplierTableMap();
    }
}
