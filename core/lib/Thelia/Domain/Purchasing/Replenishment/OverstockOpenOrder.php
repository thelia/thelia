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

/**
 * A supplier order still expecting an item: what the overstock report points at, to slow down or
 * cancel.
 */
final readonly class OverstockOpenOrder
{
    public function __construct(
        public int $supplierOrderId,
        public string $reference,
        public string $state,
        public string $supplierName,
        public float $quantity,
        public ?\DateTimeImmutable $expectedOn,
    ) {
    }
}
