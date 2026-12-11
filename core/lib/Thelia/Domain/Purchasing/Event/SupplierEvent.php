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

namespace Thelia\Domain\Purchasing\Event;

use Symfony\Contracts\EventDispatcher\Event;
use Thelia\Model\Supplier;

/**
 * Something changed on a supplier, its contacts or its closures, and it is written.
 */
abstract class SupplierEvent extends Event
{
    public function __construct(
        private readonly Supplier $supplier,
    ) {
    }

    public function getSupplier(): Supplier
    {
        return $this->supplier;
    }
}
