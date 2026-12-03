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

namespace Thelia\Domain\Catalog\Quantity;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Thelia\Model\Product;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\QuantityRuleItem;

#[Exclude]
final readonly class QuantityConstraints
{
    public function __construct(
        public ?float $minQuantity = null,
        public ?float $step = null,
        public ?float $maxQuantity = null,
        public ?float $packagingQuantity = null,
        public ?PackagingCode $packagingCode = null,
    ) {
    }

    public static function fromProduct(Product $product): self
    {
        return self::fromColumns(
            $product->getMinQuantity(),
            $product->getQuantityStep(),
            $product->getMaxQuantity(),
            $product->getPackagingQuantity(),
            $product->getPackagingCode(),
        );
    }

    public static function fromProductSaleElements(ProductSaleElements $productSaleElements): self
    {
        return self::fromColumns(
            $productSaleElements->getMinQuantity(),
            $productSaleElements->getQuantityStep(),
            $productSaleElements->getMaxQuantity(),
            $productSaleElements->getPackagingQuantity(),
            $productSaleElements->getPackagingCode(),
        );
    }

    public static function fromQuantityRuleItem(QuantityRuleItem $item): self
    {
        return self::fromColumns(
            $item->getMinQuantity(),
            $item->getQuantityStep(),
            $item->getMaxQuantity(),
            $item->getPackagingQuantity(),
            $item->getPackagingCode(),
        );
    }

    /**
     * @param array{min_quantity?: mixed, quantity_step?: mixed, max_quantity?: mixed, packaging_quantity?: mixed, packaging_code?: mixed} $row
     */
    public static function fromRow(array $row): self
    {
        return self::fromColumns(
            $row['min_quantity'] ?? null,
            $row['quantity_step'] ?? null,
            $row['max_quantity'] ?? null,
            $row['packaging_quantity'] ?? null,
            $row['packaging_code'] ?? null,
        );
    }

    public function over(self $fallback): self
    {
        return new self(
            $this->minQuantity ?? $fallback->minQuantity,
            $this->step ?? $fallback->step,
            $this->maxQuantity ?? $fallback->maxQuantity,
            $this->packagingQuantity ?? $fallback->packagingQuantity,
            $this->packagingCode ?? $fallback->packagingCode,
        );
    }

    /**
     * Each constraint on its own, the minimum and the step first, the packaging with its code.
     *
     * @return list<self>
     */
    public function oneByOne(): array
    {
        return [
            new self(minQuantity: $this->minQuantity),
            new self(step: $this->step),
            new self(maxQuantity: $this->maxQuantity),
            new self(packagingQuantity: $this->packagingQuantity, packagingCode: $this->packagingCode),
        ];
    }

    public function isEmpty(): bool
    {
        return null === $this->minQuantity
            && null === $this->step
            && null === $this->maxQuantity
            && null === $this->packagingQuantity
            && null === $this->packagingCode;
    }

    public function applyToProduct(Product $product): void
    {
        $product
            ->setMinQuantity(self::column($this->minQuantity))
            ->setQuantityStep(self::column($this->step))
            ->setMaxQuantity(self::column($this->maxQuantity))
            ->setPackagingQuantity(self::column($this->packagingQuantity))
            ->setPackagingCode($this->packagingCode?->value);
    }

    public function applyToProductSaleElements(ProductSaleElements $productSaleElements): void
    {
        $productSaleElements
            ->setMinQuantity(self::column($this->minQuantity))
            ->setQuantityStep(self::column($this->step))
            ->setMaxQuantity(self::column($this->maxQuantity))
            ->setPackagingQuantity(self::column($this->packagingQuantity))
            ->setPackagingCode($this->packagingCode?->value);
    }

    public function applyToQuantityRuleItem(QuantityRuleItem $item): void
    {
        $item
            ->setMinQuantity(self::column($this->minQuantity))
            ->setQuantityStep(self::column($this->step))
            ->setMaxQuantity(self::column($this->maxQuantity))
            ->setPackagingQuantity(self::column($this->packagingQuantity))
            ->setPackagingCode($this->packagingCode?->value);
    }

    private static function fromColumns(mixed $minQuantity, mixed $step, mixed $maxQuantity, mixed $packagingQuantity, mixed $packagingCode): self
    {
        return new self(
            self::number($minQuantity),
            self::number($step),
            self::number($maxQuantity),
            self::number($packagingQuantity),
            null === $packagingCode || '' === $packagingCode ? null : PackagingCode::tryFrom((string) $packagingCode),
        );
    }

    private static function number(mixed $value): ?float
    {
        return null === $value || '' === $value ? null : (float) $value;
    }

    private static function column(?float $value): ?string
    {
        return null === $value ? null : number_format($value, 6, '.', '');
    }
}
