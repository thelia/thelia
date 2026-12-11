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
 * A period a supplier ships nothing, first and last day included. Overlapping closures
 * of a supplier are merged into one period.
 */
final readonly class SupplierClosurePeriod
{
    public function __construct(
        public \DateTimeImmutable $startsOn,
        public \DateTimeImmutable $endsOn,
    ) {
    }

    public function contains(\DateTimeImmutable $day): bool
    {
        return $day >= $this->startsOn && $day <= $this->endsOn;
    }
}
