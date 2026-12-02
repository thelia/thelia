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

use ApiPlatform\Metadata\ApiFilter;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use Propel\Runtime\Map\TableMap;
use Symfony\Component\Serializer\Annotation\Groups;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Constraints\Positive;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Thelia\Api\Bridge\Propel\Attribute\Relation;
use Thelia\Api\Bridge\Propel\Filter\SearchFilter;
use Thelia\Domain\Catalog\Quantity\InvalidQuantityRuleException;
use Thelia\Domain\Catalog\Quantity\PackagingCode;
use Thelia\Domain\Catalog\Quantity\QuantityConstraints;
use Thelia\Domain\Catalog\Quantity\QuantityRule as DomainQuantityRule;
use Thelia\Model\Map\QuantityRuleItemTableMap;
use Thelia\Model\ProductSaleElements as ProductSaleElementsModel;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Model\QuantityRuleItemQuery;

/**
 * One line of a quantity rule: for a product or a combination, the minimum, the step, the
 * maximum and the packaging a customer of the rule buys by. A value left out keeps the value
 * of the catalog.
 *
 * Administration only: the quantities a customer is held to are read on the sale element.
 */
#[ApiResource(
    operations: [
        new Post(uriTemplate: '/admin/quantity_rule_items'),
        new GetCollection(uriTemplate: '/admin/quantity_rule_items'),
        new Get(uriTemplate: '/admin/quantity_rule_items/{id}'),
        new Put(uriTemplate: '/admin/quantity_rule_items/{id}'),
        new Patch(uriTemplate: '/admin/quantity_rule_items/{id}'),
        new Delete(uriTemplate: '/admin/quantity_rule_items/{id}'),
    ],
    normalizationContext: ['groups' => [self::GROUP_ADMIN_READ]],
    denormalizationContext: ['groups' => [self::GROUP_ADMIN_WRITE]],
)]
#[ApiFilter(
    filterClass: SearchFilter::class,
    properties: [
        'id',
        'quantityRule.id' => [
            'strategy' => 'exact',
            'fieldPath' => 'quantity_rule_item.quantity_rule_id',
        ],
        'product.id' => [
            'strategy' => 'exact',
            'fieldPath' => 'quantity_rule_item.product_id',
        ],
        'productSaleElements.id' => [
            'strategy' => 'exact',
            'fieldPath' => 'quantity_rule_item.product_sale_elements_id',
        ],
    ],
)]
class QuantityRuleItem implements PropelResourceInterface
{
    use PropelResourceTrait;

    public const GROUP_ADMIN_READ = 'admin:quantity_rule_item:read';
    public const GROUP_ADMIN_WRITE = 'admin:quantity_rule_item:write';

    #[Groups([self::GROUP_ADMIN_READ])]
    public ?int $id = null;

    #[Relation(targetResource: QuantityRule::class)]
    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE])]
    #[NotNull(groups: [self::GROUP_ADMIN_WRITE])]
    public QuantityRule $quantityRule;

    #[Relation(targetResource: Product::class)]
    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE])]
    public ?Product $product = null;

    #[Relation(targetResource: ProductSaleElements::class)]
    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE])]
    public ?ProductSaleElements $productSaleElements = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE])]
    #[Positive(groups: [self::GROUP_ADMIN_WRITE])]
    public ?float $minQuantity = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE])]
    #[Positive(groups: [self::GROUP_ADMIN_WRITE])]
    public ?float $quantityStep = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE])]
    #[Positive(groups: [self::GROUP_ADMIN_WRITE])]
    public ?float $maxQuantity = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE])]
    #[Positive(groups: [self::GROUP_ADMIN_WRITE])]
    public ?float $packagingQuantity = null;

    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE])]
    #[Choice(callback: [PackagingCode::class, 'values'], groups: [self::GROUP_ADMIN_WRITE])]
    public ?string $packagingCode = null;

    #[Groups([self::GROUP_ADMIN_READ])]
    public ?\DateTime $createdAt = null;

    #[Groups([self::GROUP_ADMIN_READ])]
    public ?\DateTime $updatedAt = null;

    #[Callback(groups: [self::GROUP_ADMIN_WRITE])]
    public function validateOneTarget(ExecutionContextInterface $context): void
    {
        if (null === $this->product && null === $this->productSaleElements) {
            $context->buildViolation('A line needs a product or a combination.')
                ->atPath('product')
                ->addViolation();

            return;
        }

        if (null !== $this->product && null !== $this->productSaleElements) {
            $context->buildViolation('A line targets a product or a combination, not both.')
                ->atPath('productSaleElements')
                ->addViolation();
        }
    }

    #[Callback(groups: [self::GROUP_ADMIN_WRITE])]
    public function validateAgainstTheCatalog(ExecutionContextInterface $context): void
    {
        foreach ([$this->minQuantity, $this->quantityStep, $this->maxQuantity, $this->packagingQuantity] as $value) {
            if (null !== $value && $value <= 0) {
                return;
            }
        }

        $override = new QuantityConstraints(
            $this->minQuantity,
            $this->quantityStep,
            $this->maxQuantity,
            $this->packagingQuantity,
            PackagingCode::tryFrom((string) $this->packagingCode),
        );

        foreach ($this->targetedSaleElements() as $saleElements) {
            try {
                DomainQuantityRule::measureOf($saleElements)->withConstraints($override->over(DomainQuantityRule::catalogConstraintsOf($saleElements)));
            } catch (InvalidQuantityRuleException $exception) {
                $context->buildViolation(\sprintf('%s (%s)', $exception->getMessage(), $saleElements->getRef()))
                    ->atPath(null !== $this->maxQuantity ? 'maxQuantity' : 'minQuantity')
                    ->addViolation();

                return;
            }
        }
    }

    /**
     * @return iterable<ProductSaleElementsModel>
     */
    private function targetedSaleElements(): iterable
    {
        if (null !== $id = $this->productSaleElements?->getId()) {
            return ProductSaleElementsQuery::create()->filterById($id)->find();
        }

        if (null !== $id = $this->product?->getId()) {
            return ProductSaleElementsQuery::create()->filterByProductId($id)->find();
        }

        return [];
    }

    #[Callback(groups: [self::GROUP_ADMIN_WRITE])]
    public function validateUniqueness(ExecutionContextInterface $context): void
    {
        if (!isset($this->quantityRule) || (null === $this->product) === (null === $this->productSaleElements)) {
            return;
        }

        $query = QuantityRuleItemQuery::create()->filterByQuantityRuleId($this->quantityRule->getId());

        if (null !== $this->product) {
            $query->filterByProductId($this->product->getId());
        } else {
            $query->filterByProductSaleElementsId($this->productSaleElements->getId());
        }

        if (null !== $this->id) {
            $query->filterById($this->id, '<>');
        }

        if ($query->exists()) {
            $context->buildViolation('This quantity rule already has a line for this product or combination.')
                ->atPath(null !== $this->product ? 'product' : 'productSaleElements')
                ->addViolation();
        }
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

    public function getQuantityRule(): QuantityRule
    {
        return $this->quantityRule;
    }

    public function setQuantityRule(QuantityRule $quantityRule): self
    {
        $this->quantityRule = $quantityRule;

        return $this;
    }

    public function getProduct(): ?Product
    {
        return $this->product;
    }

    public function setProduct(?Product $product): self
    {
        $this->product = $product;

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

    public function getMinQuantity(): ?float
    {
        return $this->minQuantity;
    }

    public function setMinQuantity(float|string|null $minQuantity): self
    {
        $this->minQuantity = null === $minQuantity ? null : (float) $minQuantity;

        return $this;
    }

    public function getQuantityStep(): ?float
    {
        return $this->quantityStep;
    }

    public function setQuantityStep(float|string|null $quantityStep): self
    {
        $this->quantityStep = null === $quantityStep ? null : (float) $quantityStep;

        return $this;
    }

    public function getMaxQuantity(): ?float
    {
        return $this->maxQuantity;
    }

    public function setMaxQuantity(float|string|null $maxQuantity): self
    {
        $this->maxQuantity = null === $maxQuantity ? null : (float) $maxQuantity;

        return $this;
    }

    public function getPackagingQuantity(): ?float
    {
        return $this->packagingQuantity;
    }

    public function setPackagingQuantity(float|string|null $packagingQuantity): self
    {
        $this->packagingQuantity = null === $packagingQuantity ? null : (float) $packagingQuantity;

        return $this;
    }

    public function getPackagingCode(): ?string
    {
        return $this->packagingCode;
    }

    public function setPackagingCode(?string $packagingCode): self
    {
        $this->packagingCode = $packagingCode;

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
        return new QuantityRuleItemTableMap();
    }
}
