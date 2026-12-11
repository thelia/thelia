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
 * one of the supplier, else zero days marked unknown.
 */
final readonly class LeadTime
{
    public function __construct(
        public int $days,
        public bool $known,
    ) {
    }

    public static function resolve(?int $linkDays, ?int $supplierDays): self
    {
        $days = $linkDays ?? $supplierDays;

        if (null === $days) {
            return new self(0, false);
        }

        return new self(max(0, $days), true);
    }
}
