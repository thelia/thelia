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

namespace Thelia\Domain\Purchasing\Enum;

/**
 * What the shop must look at on a supplier order created at a sale.
 */
enum SupplierOrderAlert: string
{
    /** The order was to be sent at once and the e-mail failed: it is still a draft. */
    case SendFailed = 'send_failed';

    /** The supplier is inactive: nothing was sent, the order is still a draft. */
    case SupplierInactive = 'supplier_inactive';

    /** The customer order was cancelled after the supplier order was sent: the supplier is to be told. */
    case SourceOrderCancelled = 'source_order_cancelled';

    /** The customer order was lowered after the supplier order was sent: the supplier is to be told. */
    case SourceOrderReduced = 'source_order_reduced';

    /** The alert stored on an order; an unknown value is no alert. */
    public static function fromStored(?string $value): ?self
    {
        return null === $value ? null : self::tryFrom($value);
    }
}
