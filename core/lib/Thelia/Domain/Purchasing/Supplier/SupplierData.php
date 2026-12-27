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

use Thelia\Domain\Purchasing\Enum\SupplierSendingMode;

/**
 * What the shop knows of a supplier. Only the name is required; amounts are decimals in
 * the currency of the supplier, null when there is none.
 */
final readonly class SupplierData
{
    /**
     * Keeps the stored safety days, null being a value of its own: the shop setting applies.
     */
    public const int SAFETY_DAYS_UNCHANGED = \PHP_INT_MIN;

    public function __construct(
        public string $name,
        public bool $active = true,
        public ?string $orderEmail = null,
        public ?string $address1 = null,
        public ?string $address2 = null,
        public ?string $zipcode = null,
        public ?string $city = null,
        public ?int $countryId = null,
        public ?string $phone = null,
        public ?int $currencyId = null,
        public ?int $leadTimeDays = null,
        public ?string $minimumOrderAmount = null,
        public ?string $freeShippingAmount = null,
        public ?string $paymentTerms = null,
        public ?string $note = null,
        public SupplierSendingMode $sendingMode = SupplierSendingMode::Manual,
        public ?int $safetyDays = self::SAFETY_DAYS_UNCHANGED,
    ) {
    }
}
