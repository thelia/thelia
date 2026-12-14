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
 * The lead time retained for a supplier link: the own lead time of the link, else the
 * one of the supplier, else the default lead time of the shop, marked unknown. A default of
 * zero days is the delivery the same day.
 */
final readonly class LeadTime
{
    public function __construct(
        public int $days,
        public bool $known,
    ) {
    }

    /**
     * @param int $defaultDays the days counted when neither the link nor the supplier has a lead time
     */
    public static function resolve(?int $linkDays, ?int $supplierDays, int $defaultDays = 0): self
    {
        $days = $linkDays ?? $supplierDays;

        if (null === $days) {
            return new self(max(0, $defaultDays), false);
        }

        return new self(max(0, $days), true);
    }

    /**
     * Whether the days come from the default lead time of the shop: unknown, yet not zero.
     */
    public function isEstimated(): bool
    {
        return !$this->known && $this->days > 0;
    }
}
