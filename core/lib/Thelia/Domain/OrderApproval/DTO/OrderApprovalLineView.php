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

namespace Thelia\Domain\OrderApproval\DTO;

use Thelia\Domain\OrderApproval\Service\OrderApprovalAmount;

/**
 * A frozen line of a request, as an approver reads it before deciding: what the buyer asked
 * for at the frozen price, what the catalog asks for it now, and whether it can still be ordered.
 *
 * Amounts are DECIMAL strings in the currency of the request. The prices compared are the unit
 * prices without taxes (the promotional one when the line was frozen on a promotion); the taxed
 * frozen price is what the buyer will be charged.
 */
final readonly class OrderApprovalLineView
{
    public const string AVAILABLE = 'available';
    public const string DELETED = 'deleted';
    public const string NOT_VISIBLE = 'not_visible';
    public const string OUT_OF_STOCK = 'out_of_stock';

    public function __construct(
        public int $id,
        public int $position,
        public ?int $productId,
        public ?int $productSaleElementsId,
        public ?string $productRef,
        public ?string $productSaleElementsRef,
        public string $title,
        public float $quantity,
        public string $frozenUnitPrice,
        public string $frozenTaxedUnitPrice,
        public string $frozenTaxedTotal,
        public ?string $currentUnitPrice,
        public ?string $priceGap,
        public string $availability,
    ) {
    }

    public function isAvailable(): bool
    {
        return self::AVAILABLE === $this->availability;
    }

    public function hasPriceGap(): bool
    {
        return null !== $this->priceGap && !OrderApprovalAmount::isZero($this->priceGap);
    }
}
