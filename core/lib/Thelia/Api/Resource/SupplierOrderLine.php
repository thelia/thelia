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
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use ApiPlatform\OpenApi\Model\RequestBody as OpenApiRequestBody;
use Propel\Runtime\Map\TableMap;
use Symfony\Component\Serializer\Annotation\Groups;
use Symfony\Component\Serializer\Attribute\Context;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Thelia\Api\Security\PurchasePriceVoter;
use Thelia\Api\State\Processor\SupplierOrderProcessor;
use Thelia\Model\Map\SupplierOrderLineTableMap;

/**
 * A line of a supplier order. Added, changed and removed through SupplierOrderProcessor: the
 * reference and the price of the supplier come from its link, the quantity is rounded to its pack.
 */
#[ApiResource(
    operations: [
        new Get(
            uriTemplate: '/admin/supplier_order_lines/{id}',
            requirements: ['id' => '\d+'],
        ),
        new Post(
            name: self::OPERATION_ADD,
            uriTemplate: '/admin/supplier_order_lines',
            status: 201,
            openapi: new OpenApiOperation(
                summary: 'Add an article to an open supplier order, or more of it',
                description: 'The quantity is raised to the minimum of the supplier and rounded up to its pack; without a quantity, the minimum, a pack or one unit.',
                requestBody: new OpenApiRequestBody(content: new \ArrayObject(['application/json' => ['schema' => ['type' => 'object', 'required' => ['supplierOrderId', 'productSaleElementsId'], 'properties' => [
                    'supplierOrderId' => ['type' => 'integer'],
                    'productSaleElementsId' => ['type' => 'integer'],
                    'quantity' => ['type' => 'number'],
                    'locale' => ['type' => 'string'],
                ]]]])),
            ),
            input: false,
            read: false,
            deserialize: false,
            processor: SupplierOrderProcessor::class,
        ),
        new Patch(
            name: self::OPERATION_UPDATE,
            uriTemplate: '/admin/supplier_order_lines/{id}',
            requirements: ['id' => '\d+'],
            openapi: new OpenApiOperation(
                summary: 'Change the quantity and the price of a line',
                description: 'Writing unitPrice needs the update right on the purchase prices: without it, the request is refused.',
                requestBody: new OpenApiRequestBody(content: new \ArrayObject(['application/merge-patch+json' => ['schema' => ['type' => 'object', 'required' => ['quantity'], 'properties' => [
                    'quantity' => ['type' => 'number'],
                    'unitPrice' => ['type' => 'string', 'nullable' => true],
                ]]]])),
            ),
            input: false,
            read: false,
            deserialize: false,
            processor: SupplierOrderProcessor::class,
        ),
        new Delete(
            name: self::OPERATION_REMOVE,
            uriTemplate: '/admin/supplier_order_lines/{id}',
            requirements: ['id' => '\d+'],
            status: 204,
            read: false,
            deserialize: false,
            processor: SupplierOrderProcessor::class,
        ),
    ],
    normalizationContext: ['groups' => [self::GROUP_ADMIN_READ]],
)]
class SupplierOrderLine implements PropelResourceInterface
{
    use PropelResourceTrait;

    public const string GROUP_ADMIN_READ = 'admin:supplier_order_line:read';

    public const string OPERATION_ADD = 'admin_supplier_order_line_add';
    public const string OPERATION_UPDATE = 'admin_supplier_order_line_update';
    public const string OPERATION_REMOVE = 'admin_supplier_order_line_remove';

    #[Groups([self::GROUP_ADMIN_READ])]
    public ?int $id = null;

    #[Groups([self::GROUP_ADMIN_READ])]
    public ?int $supplierOrderId = null;

    #[Groups([self::GROUP_ADMIN_READ])]
    public ?int $productSaleElementsId = null;

    #[Groups([self::GROUP_ADMIN_READ])]
    public ?string $productSaleElementsRef = null;

    #[Groups([self::GROUP_ADMIN_READ])]
    public ?string $supplierRef = null;

    #[Groups([self::GROUP_ADMIN_READ])]
    public ?string $title = null;

    #[Groups([self::GROUP_ADMIN_READ])]
    #[ApiProperty(
        description: 'Unit price excluding taxes, in the currency of the order. Null: not entered. Needs the right on the purchase prices, to read it and to write it.',
        security: 'is_granted("'.PurchasePriceVoter::VIEW.'")',
    )]
    public ?string $unitPrice = null;

    #[Groups([self::GROUP_ADMIN_READ])]
    public ?float $quantity = null;

    #[Groups([self::GROUP_ADMIN_READ])]
    public ?float $confirmedQuantity = null;

    #[Groups([self::GROUP_ADMIN_READ])]
    public ?float $receivedQuantity = null;

    #[Groups([self::GROUP_ADMIN_READ])]
    #[Context(normalizationContext: [DateTimeNormalizer::FORMAT_KEY => 'Y-m-d'])]
    #[ApiProperty(schema: ['type' => ['string', 'null'], 'format' => 'date'])]
    public ?\DateTimeInterface $expectedOn = null;

    #[Groups([self::GROUP_ADMIN_READ])]
    #[Context(normalizationContext: [DateTimeNormalizer::FORMAT_KEY => 'Y-m-d'])]
    #[ApiProperty(schema: ['type' => ['string', 'null'], 'format' => 'date'])]
    public ?\DateTimeInterface $confirmedOn = null;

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

    public function getSupplierOrderId(): ?int
    {
        return $this->supplierOrderId;
    }

    public function setSupplierOrderId(?int $supplierOrderId): self
    {
        $this->supplierOrderId = $supplierOrderId;

        return $this;
    }

    public function getProductSaleElementsId(): ?int
    {
        return $this->productSaleElementsId;
    }

    public function setProductSaleElementsId(?int $productSaleElementsId): self
    {
        $this->productSaleElementsId = $productSaleElementsId;

        return $this;
    }

    public function getProductSaleElementsRef(): ?string
    {
        return $this->productSaleElementsRef;
    }

    public function setProductSaleElementsRef(?string $productSaleElementsRef): self
    {
        $this->productSaleElementsRef = $productSaleElementsRef;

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

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function setTitle(?string $title): self
    {
        $this->title = $title;

        return $this;
    }

    public function getUnitPrice(): ?string
    {
        return $this->unitPrice;
    }

    public function setUnitPrice(?string $unitPrice): self
    {
        $this->unitPrice = $unitPrice;

        return $this;
    }

    public function getQuantity(): ?float
    {
        return $this->quantity;
    }

    public function setQuantity(float|int|string|null $quantity): self
    {
        $this->quantity = null === $quantity ? null : (float) $quantity;

        return $this;
    }

    public function getConfirmedQuantity(): ?float
    {
        return $this->confirmedQuantity;
    }

    public function setConfirmedQuantity(float|int|string|null $confirmedQuantity): self
    {
        $this->confirmedQuantity = null === $confirmedQuantity ? null : (float) $confirmedQuantity;

        return $this;
    }

    public function getReceivedQuantity(): ?float
    {
        return $this->receivedQuantity;
    }

    public function setReceivedQuantity(float|int|string|null $receivedQuantity): self
    {
        $this->receivedQuantity = null === $receivedQuantity ? null : (float) $receivedQuantity;

        return $this;
    }

    public function getExpectedOn(): ?\DateTimeInterface
    {
        return $this->expectedOn;
    }

    public function setExpectedOn(?\DateTimeInterface $expectedOn): self
    {
        $this->expectedOn = $expectedOn;

        return $this;
    }

    public function getConfirmedOn(): ?\DateTimeInterface
    {
        return $this->confirmedOn;
    }

    public function setConfirmedOn(?\DateTimeInterface $confirmedOn): self
    {
        $this->confirmedOn = $confirmedOn;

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
        return new SupplierOrderLineTableMap();
    }
}
