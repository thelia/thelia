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
 * Marks a payment module that takes no payment when the order is placed: the customer settles
 * later, by a means of their own (a cheque, a wire transfer, an invoice paid on account).
 *
 * What an administrator acting on behalf of a customer may pay with when the shop limits it to
 * deferred payments (`impersonation_payment_mode` = deferred): a representative never enters a
 * card for the customer. Every module on account is one. The module has nothing to implement.
 */
interface DeferredPaymentModuleInterface extends PaymentModuleInterface
{
}
