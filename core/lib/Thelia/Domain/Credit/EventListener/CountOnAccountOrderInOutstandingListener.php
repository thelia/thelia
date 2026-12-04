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

namespace Thelia\Domain\Credit\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Model\ModuleQuery;
use Thelia\Module\OnAccountPaymentModuleInterface;

/**
 * Counts an order paid with a payment module on account in the outstanding of its customer, for
 * the orders the placement did not flag itself.
 *
 * The orders written by the order facade are flagged inside their own transaction
 * ({@see \Thelia\Domain\Credit\Checkout\Service\CreditPlacementGuard}), so that no moment exists where
 * the order is committed and uncounted; this listener finds them flagged and does nothing. It stays
 * for an order that reaches ORDER_BEFORE_PAYMENT by another road (an import, a module writing orders
 * on its own). ORDER_BEFORE_PAYMENT is sent once the order is committed and before the payment module
 * is called, at a priority above the history and the e-mails. An order paid with another module stays
 * out of the outstanding, and an order flagged is never unflagged here.
 */
final readonly class CountOnAccountOrderInOutstandingListener
{
    #[AsEventListener(event: TheliaEvents::ORDER_BEFORE_PAYMENT, priority: 200)]
    public function onOrderPlaced(OrderEvent $event): void
    {
        $order = $event->getOrder();

        if (null === $order->getId() || null === $order->getPaymentModuleId() || 1 === (int) $order->getOutstanding()) {
            return;
        }

        $module = ModuleQuery::create()->findPk((int) $order->getPaymentModuleId());

        if (null === $module || !is_a($module->getFullNamespace(), OnAccountPaymentModuleInterface::class, true)) {
            return;
        }

        $order
            ->setOutstanding(1)
            ->setDisableVersioning(true)
            ->save();
    }
}
