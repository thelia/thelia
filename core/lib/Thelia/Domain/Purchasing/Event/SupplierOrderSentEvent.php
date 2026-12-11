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

final class SupplierOrderSentEvent extends SupplierOrderEvent
{
    /**
     * @param bool $emailed false when the order was marked as sent, having left another way
     */
    public function __construct(SupplierOrder $supplierOrder, private readonly bool $emailed)
    {
        parent::__construct($supplierOrder);
    }

    public function isEmailed(): bool
    {
        return $this->emailed;
    }
}
