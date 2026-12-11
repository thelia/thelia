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
use Thelia\Model\SupplierOrder;

/**
 * Something happened to a supplier order, and it is written: sent once the transaction is committed.
 */
abstract class SupplierOrderEvent extends Event
{
    public function __construct(private readonly SupplierOrder $supplierOrder)
    {
    }

    public function getSupplierOrder(): SupplierOrder
    {
        return $this->supplierOrder;
    }
}
