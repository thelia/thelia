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

use Thelia\Domain\Purchasing\Enum\SupplierOrderState;
use Thelia\Model\SupplierOrder;

final class SupplierOrderStateChangedEvent extends SupplierOrderEvent
{
    public function __construct(
        SupplierOrder $supplierOrder,
        private readonly SupplierOrderState $from,
        private readonly SupplierOrderState $to,
    ) {
        parent::__construct($supplierOrder);
    }

    public function getFrom(): SupplierOrderState
    {
        return $this->from;
    }

    public function getTo(): SupplierOrderState
    {
        return $this->to;
    }
}
