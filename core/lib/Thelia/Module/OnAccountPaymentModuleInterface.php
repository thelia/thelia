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

namespace Thelia\Module;

/**
 * Marks a payment module that takes no payment when the order is placed: the customer pays
 * the shop later, on account, within the credit the trade terms grant.
 *
 * The core, not the module, counts the order of such a module in the outstanding of its
 * customer (`order.outstanding`, set when the order is placed) and gives it a due date when
 * it is invoiced. The module has nothing to implement and writes nothing of the credit. It takes
 * no payment at the order, so it is a deferred payment module too.
 */
interface OnAccountPaymentModuleInterface extends DeferredPaymentModuleInterface
{
}
