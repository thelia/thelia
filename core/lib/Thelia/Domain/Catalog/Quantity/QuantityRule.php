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

use Thelia\Model\ProductSaleElements;

/**
 * The quantities a combination is sold in: a minimum, a step every quantity is a
 * multiple of, the decimals a quantity may carry (0 sells by the piece, more sells by
 * measure), and what one unit sold contains, for the reference price. The defaults are
 * what every combination did before the rules existed: from 1, by 1, whole numbers.
 *
 * Read from a combination already loaded, without a query.
 */
final readonly class QuantityRule
{
    public function __construct(
        public float $minQuantity = 1.0,
        public float $step = 1.0,
        public int $decimals = 0,
        public ?float $unitQuantity = null,
        public ?float $referenceUnitQuantity = null,
        public ?UnitCode $unitCode = null,
        public ?float $maxQuantity = null,
        public ?float $packagingQuantity = null,
        public ?PackagingCode $packagingCode = null,
    ) {
        if ($decimals < 0 || $decimals > QuantityScale::MAXIMUM_DECIMALS) {
            throw InvalidQuantityRuleException::decimalsOutOfRange($decimals);
        }

        if (QuantityScale::micro($minQuantity) <= 0) {
            throw InvalidQuantityRuleException::notPositive('minimum quantity');
        }

        if (QuantityScale::micro($step) <= 0) {
            throw InvalidQuantityRuleException::notPositive('quantity step');
        }

        if (!QuantityScale::fits($step, $decimals)) {
            throw InvalidQuantityRuleException::moreDecimalsThanAllowed('quantity step', $decimals);
        }

        if (!QuantityScale::fits($minQuantity, $decimals)) {
            throw InvalidQuantityRuleException::moreDecimalsThanAllowed('minimum quantity', $decimals);
        }

        if (null !== $unitQuantity && QuantityScale::micro($unitQuantity) <= 0) {
            throw InvalidQuantityRuleException::notPositive('unit quantity');
        }

        if (null !== $referenceUnitQuantity && QuantityScale::micro($referenceUnitQuantity) <= 0) {
            throw InvalidQuantityRuleException::notPositive('reference unit quantity');
        }

        if (null !== $maxQuantity) {
            if (!QuantityScale::fits($maxQuantity, $decimals)) {
                throw InvalidQuantityRuleException::moreDecimalsThanAllowed('maximum quantity', $decimals);
            }

            if (null === $this->largestScaledQuantity()) {
                throw InvalidQuantityRuleException::maximumBelowSmallestQuantity();
            }
        }

        if (null !== $packagingQuantity) {
            if (QuantityScale::micro($packagingQuantity) <= 0) {
                throw InvalidQuantityRuleException::notPositive('packaging quantity');
            }

            if (!QuantityScale::fits($packagingQuantity, $decimals)) {
                throw InvalidQuantityRuleException::moreDecimalsThanAllowed('packaging quantity', $decimals);
            }
        }
    }

    /**
     * The DECIMAL columns come out of Propel as strings and are turned into numbers here,
     * once. A unit code this version does not know reads as no unit: the unit only
     * serves the reference price and the display, never the quantity.
     */
    public static function fromProductSaleElements(ProductSaleElements $productSaleElements): self
    {
        $unitQuantity = $productSaleElements->getUnitQuantity();
        $referenceUnitQuantity = $productSaleElements->getReferenceUnitQuantity();
        $unitCode = $productSaleElements->getUnitCode();

        return new self(
            minQuantity: (float) ($productSaleElements->getMinQuantity() ?? 1),
            step: (float) ($productSaleElements->getQuantityStep() ?? 1),
            decimals: $productSaleElements->getQuantityDecimals() ?? 0,
            unitQuantity: null === $unitQuantity ? null : (float) $unitQuantity,
            referenceUnitQuantity: null === $referenceUnitQuantity ? null : (float) $referenceUnitQuantity,
            unitCode: null === $unitCode ? null : UnitCode::tryFrom($unitCode),
            maxQuantity: null === $productSaleElements->getMaxQuantity() ? null : (float) $productSaleElements->getMaxQuantity(),
            packagingQuantity: null === $productSaleElements->getPackagingQuantity() ? null : (float) $productSaleElements->getPackagingQuantity(),
            packagingCode: null === $productSaleElements->getPackagingCode() ? null : PackagingCode::tryFrom($productSaleElements->getPackagingCode()),
        );
    }

    /**
     * A default of the product that does not fit the combination is set aside on its own:
     * the other defaults, a maximum among them, still apply. They are taken in the order
     * of {@see QuantityConstraints::oneByOne()}, what can be bought before what limits it:
     * a maximum that no longer fits the minimum and the step kept is the one set aside.
     *
     * @throws InvalidQuantityRuleException when the combination's own values make no rule
     */
    public static function ofCatalog(ProductSaleElements $productSaleElements): self
    {
        $measure = self::measureOf($productSaleElements);

        try {
            return $measure->withConstraints(self::catalogConstraintsOf($productSaleElements));
        } catch (InvalidQuantityRuleException) {
        }

        $product = $productSaleElements->getProduct();
        $kept = QuantityConstraints::fromProductSaleElements($productSaleElements);

        foreach (null === $product ? [] : QuantityConstraints::fromProduct($product)->oneByOne() as $default) {
            $candidate = $kept->over($default);

            try {
                $measure->withConstraints($candidate);
                $kept = $candidate;
            } catch (InvalidQuantityRuleException) {
            }
        }

        return $measure->withConstraints($kept);
    }

    public static function catalogConstraintsOf(ProductSaleElements $productSaleElements): QuantityConstraints
    {
        $product = $productSaleElements->getProduct();

        return QuantityConstraints::fromProductSaleElements($productSaleElements)
            ->over(null === $product ? new QuantityConstraints() : QuantityConstraints::fromProduct($product));
    }

    public static function measureOf(ProductSaleElements $productSaleElements): self
    {
        $unitQuantity = $productSaleElements->getUnitQuantity();
        $referenceUnitQuantity = $productSaleElements->getReferenceUnitQuantity();
        $unitCode = $productSaleElements->getUnitCode();

        return new self(
            decimals: $productSaleElements->getQuantityDecimals() ?? 0,
            unitQuantity: null === $unitQuantity ? null : (float) $unitQuantity,
            referenceUnitQuantity: null === $referenceUnitQuantity ? null : (float) $referenceUnitQuantity,
            unitCode: null === $unitCode ? null : UnitCode::tryFrom($unitCode),
        );
    }

    public function withConstraints(QuantityConstraints $constraints): self
    {
        return new self(
            minQuantity: $constraints->minQuantity ?? 1.0,
            step: $constraints->step ?? 1.0,
            decimals: $this->decimals,
            unitQuantity: $this->unitQuantity,
            referenceUnitQuantity: $this->referenceUnitQuantity,
            unitCode: $this->unitCode,
            maxQuantity: $constraints->maxQuantity,
            packagingQuantity: $constraints->packagingQuantity,
            packagingCode: $constraints->packagingCode,
        );
    }

    /**
     * Writes the rule on the combination, without saving it. A minimum or a step equal to
     * what the combination reads today, its own value or the one of its product, is left
     * as stored: an empty column keeps following the product. Any other value is written
     * on the combination, 1 included.
     */
    public function applyTo(ProductSaleElements $productSaleElements): void
    {
        $read = self::catalogConstraintsOf($productSaleElements);

        $productSaleElements
            ->setMinQuantity(self::changedColumn($productSaleElements->getMinQuantity(), $read->minQuantity ?? 1.0, $this->minQuantity))
            ->setQuantityStep(self::changedColumn($productSaleElements->getQuantityStep(), $read->step ?? 1.0, $this->step))
            ->setQuantityDecimals($this->decimals)
            ->setUnitQuantity(null === $this->unitQuantity ? null : self::decimalColumn($this->unitQuantity))
            ->setReferenceUnitQuantity(null === $this->referenceUnitQuantity ? null : self::decimalColumn($this->referenceUnitQuantity))
            ->setUnitCode($this->unitCode?->value);
    }

    public function largestQuantity(): ?float
    {
        $largest = $this->largestScaledQuantity();

        return null === $largest ? null : QuantityScale::unscaled($largest, $this->decimals);
    }

    public function hasPackaging(): bool
    {
        return null !== $this->packagingQuantity;
    }

    public function isSoldByMeasure(): bool
    {
        return QuantityScale::isSoldByMeasure($this->decimals);
    }

    public function hasReferencePrice(): bool
    {
        return null !== $this->unitCode
            && null !== $this->unitQuantity
            && null !== $this->referenceUnitQuantity;
    }

    /**
     * The first multiple of the step that is not below the minimum: 6 for a minimum of 2
     * sold by 6.
     */
    public function smallestQuantity(): float
    {
        return QuantityScale::unscaled($this->smallestScaledQuantity(), $this->decimals);
    }

    /**
     * @internal the step in units of 10^-decimals
     */
    public function scaledStep(): int
    {
        return QuantityScale::scaledDown($this->step, $this->decimals);
    }

    /**
     * @internal the smallest quantity in units of 10^-decimals
     */
    public function smallestScaledQuantity(): int
    {
        $step = $this->scaledStep();
        $minimum = QuantityScale::scaledDown($this->minQuantity, $this->decimals);

        return intdiv($minimum + $step - 1, $step) * $step;
    }

    public function largestScaledQuantity(): ?int
    {
        if (null === $this->maxQuantity) {
            return null;
        }

        $step = $this->scaledStep();
        $largest = intdiv(QuantityScale::scaledDown($this->maxQuantity, $this->decimals), $step) * $step;

        return $largest < $this->smallestScaledQuantity() ? null : $largest;
    }

    private static function changedColumn(?string $stored, float $read, float $value): ?string
    {
        if (QuantityScale::micro($read) === QuantityScale::micro($value)) {
            return $stored;
        }

        return self::decimalColumn($value);
    }

    private static function decimalColumn(float $value): string
    {
        return number_format($value, 6, '.', '');
    }
}
