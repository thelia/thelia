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

namespace Thelia\Domain\Purchasing\Supplier;

/**
 * How a product sale element is bought from a supplier. The price is a decimal excluding
 * taxes, in the currency of the supplier; every value may stay unknown.
 */
final readonly class SupplierLinkData
{
    public function __construct(
        public ?string $supplierRef = null,
        public ?string $price = null,
        public ?float $packQuantity = null,
        public ?float $minimumQuantity = null,
        public ?int $leadTimeDays = null,
        public bool $doNotReorder = false,
    ) {
    }
}
