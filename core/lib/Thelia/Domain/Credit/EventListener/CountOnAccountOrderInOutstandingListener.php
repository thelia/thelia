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
 * Counts an order placed with a payment module on account in the outstanding of its customer.
 *
 * The module takes no payment and writes nothing of the credit: the order is flagged here, by
 * the core, as soon as it is placed. ORDER_BEFORE_PAYMENT is sent once the order is committed and
 * before the payment module is called, at a priority above the history and the e-mails, so that
 * nothing reads the order unflagged. An order placed with another module stays out of the
 * outstanding, and an order flagged is never unflagged here.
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
