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

namespace Thelia\Tests\Support\Payment;

use Symfony\Component\HttpFoundation\Response;
use Thelia\Model\Order;
use Thelia\Module\AbstractPaymentModule;
use Thelia\Module\BalanceChargingPaymentModuleInterface;
use Thelia\Module\OnAccountPaymentModuleInterface;

/**
 * A payment module on account that takes no payment: what the core reads of it is its interface.
 */
final class OnAccountTestPaymentModule extends AbstractPaymentModule implements OnAccountPaymentModuleInterface, BalanceChargingPaymentModuleInterface
{
    public function pay(Order $order): ?Response
    {
        return null;
    }

    public function isValidPayment(): bool
    {
        return true;
    }
}
