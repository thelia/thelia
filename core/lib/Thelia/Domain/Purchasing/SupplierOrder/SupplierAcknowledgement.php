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

namespace Thelia\Domain\Purchasing\SupplierOrder;

/**
 * What the supplier answered to a sent order: the date and reference of its acknowledgement, and
 * per line, if it said so, the quantity and the delivery date it confirmed.
 */
final readonly class SupplierAcknowledgement
{
    /**
     * @param array<int, array{quantity?: float|null, date?: \DateTimeImmutable|null}> $lines     by supplier order line id;
     *                                                                                            a null value clears what was confirmed
     * @param bool                                                                     $keepsDate the date noted before stays, none being given
     * @param bool                                                                     $keepsRef  the reference noted before stays, none being given
     */
    public function __construct(
        public ?\DateTimeImmutable $date,
        public ?string $ref,
        public array $lines = [],
        public bool $keepsDate = false,
        public bool $keepsRef = false,
    ) {
    }
}
