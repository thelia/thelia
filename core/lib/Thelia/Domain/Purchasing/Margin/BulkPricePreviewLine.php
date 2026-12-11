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

namespace Thelia\Domain\Purchasing\Margin;

/**
 * One combination a bulk pricing would change. Every amount excludes taxes, in the default
 * currency, a decimal string; the old price is null when the combination has none yet.
 */
final readonly class BulkPricePreviewLine
{
    public function __construct(
        public int $productId,
        public string $productRef,
        public int $saleElementsId,
        public string $reference,
        public string $cost,
        public ?string $oldPrice,
        public string $newPrice,
        public bool $newPriceBelowCost,
        public ?string $salePrice,
        public bool $salePriceBelowCost,
    ) {
    }

    public function changes(): bool
    {
        return null === $this->oldPrice || MarginDecimal::toMicro($this->oldPrice) !== MarginDecimal::toMicro($this->newPrice);
    }
}
