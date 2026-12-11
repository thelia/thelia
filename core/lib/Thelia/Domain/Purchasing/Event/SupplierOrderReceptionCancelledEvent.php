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

use Thelia\Model\SupplierOrder;
use Thelia\Model\SupplierOrderReception;

final class SupplierOrderReceptionCancelledEvent extends SupplierOrderEvent
{
    public function __construct(SupplierOrder $supplierOrder, private readonly SupplierOrderReception $reception)
    {
        parent::__construct($supplierOrder);
    }

    public function getReception(): SupplierOrderReception
    {
        return $this->reception;
    }
}
