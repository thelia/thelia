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

namespace Thelia\Domain\Purchasing\Replenishment;

use Thelia\Domain\Purchasing\Forecast\SalesForecast;
use Thelia\Domain\Purchasing\Supplier\LeadTime;
use Thelia\Domain\Purchasing\SupplierOrder\ExpectedQuantity;

/**
 * A product sale element to order again, with what the proposal is made of.
 */
final readonly class ReplenishmentItem
{
    /**
     * @param float              $stock            the general stock, below zero when sold ahead
     * @param ExpectedQuantity   $expected         what open supplier orders still bring, drafts included; `ordered()` gives it without the drafts
     * @param LeadTime           $leadTime         the lead time retained: of the link, else of the supplier, else the default of the shop, marked unknown
     * @param \DateTimeImmutable $arrivalOn        the day an order placed today arrives, closures of the supplier skipped
     * @param float              $need             the sales forecast until the arrival, then over the coverage
     * @param float              $proposedQuantity what to order: at least the minimum, a multiple of the pack; zero when drafts already hold it
     * @param string|null        $unitPrice        the price of the link, in the currency of the supplier; null when unknown
     * @param array<int, string> $linkedSuppliers  the suppliers it may be ordered from instead, by id, the ordering one first
     * @param int                $safetyDays       the safety margin retained, in days of sales
     */
    public function __construct(
        public int $productSaleElementsId,
        public int $productId,
        public string $ref,
        public float $stock,
        public float $threshold,
        public ExpectedQuantity $expected,
        public SalesForecast $forecast,
        public LeadTime $leadTime,
        public \DateTimeImmutable $arrivalOn,
        public float $need,
        public float $proposedQuantity,
        public ?float $minimumQuantity,
        public ?float $packQuantity,
        public ?string $supplierRef,
        public ?string $unitPrice,
        public array $linkedSuppliers,
        public int $safetyDays = 0,
    ) {
    }

    /** The amount of the proposed quantity, in the currency of the supplier; null when the price is unknown. */
    public function amount(): ?string
    {
        return null === $this->unitPrice ? null : number_format($this->proposedQuantity * (float) $this->unitPrice, 6, '.', '');
    }
}
