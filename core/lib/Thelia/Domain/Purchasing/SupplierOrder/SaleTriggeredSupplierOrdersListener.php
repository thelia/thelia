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

namespace Thelia\Domain\Purchasing\SupplierOrder;

use Propel\Runtime\Propel;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Contracts\Service\ResetInterface;
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Catalog\Stock\CallerTransactionInterface;
use Thelia\Domain\Purchasing\Enum\SupplierOrderAlert;
use Thelia\Domain\Purchasing\Enum\SupplierOrderState;
use Thelia\Domain\Purchasing\Event\SupplierOrderSentEvent;
use Thelia\Domain\Purchasing\Event\SupplierOrderStateChangedEvent;
use Thelia\Log\Tlog;
use Thelia\Model\Map\SupplierOrderTableMap;
use Thelia\Model\Order;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderStatusQuery;

/**
 * Orders from the suppliers when a customer order is paid, by whatever path it is paid (payment
 * module, back office, API, command), and gives them up when it is cancelled.
 *
 * The stock the sale found is read before the change of status (priority 200, before
 * Action\Order::updateStatus at 128) and after it (priority 32, after the invoice at 64): the units
 * the payment took, the order took them at its creation, or nobody took them yet (a module that
 * takes the stock later). A paid order is handled at once when no transaction of a caller is open,
 * otherwise once it is over (the same ends as StockLevelAnnouncer), and only if the order is still
 * paid then: an e-mail never leaves for a payment that was rolled back.
 */
final class SaleTriggeredSupplierOrdersListener implements EventSubscriberInterface, ResetInterface
{
    /** @var array<int, array<int, float>> by customer order id, the stock of its combinations before the payment */
    private array $stockBeforePayment = [];

    /** @var array<int, array<int, float>> by customer order id, the parts to order once the caller's transaction is over */
    private array $waiting = [];

    public function __construct(
        private readonly SaleTriggeredSupplierOrders $orders,
        private readonly CallerTransactionInterface $callerTransaction,
        private readonly EventDispatcherInterface $dispatcher,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            TheliaEvents::ORDER_UPDATE_STATUS => [
                ['readStockBeforePayment', 200],
                ['onStatusChange', 32],
            ],
            SupplierOrderSentEvent::class => 'clearSendingAlerts',
            SupplierOrderStateChangedEvent::class => 'clearAlertsOfClosedOrders',
            KernelEvents::TERMINATE => ['flush', 90],
            ConsoleEvents::TERMINATE => ['flush', 90],
            WorkerMessageHandledEvent::class => ['flush', 90],
            WorkerMessageFailedEvent::class => ['flush', 90],
        ];
    }

    public function readStockBeforePayment(OrderEvent $event): void
    {
        $order = $event->getOrder();
        $target = null === $event->getStatus() ? null : OrderStatusQuery::create()->findPk($event->getStatus());

        if (null === $order->getId() || null === $target || !$target->isPaid(false) || $order->isPaid(false)) {
            return;
        }

        $sold = $this->orders->soldOnOrder((int) $order->getId());

        if ([] !== $sold) {
            $this->stockBeforePayment[(int) $order->getId()] = $this->orders->stockOf(array_keys($sold));
        }
    }

    public function onStatusChange(OrderEvent $event): void
    {
        $order = $event->getOrder();
        $orderId = (int) $order->getId();
        $before = $this->stockBeforePayment[$orderId] ?? null;
        unset($this->stockBeforePayment[$orderId]);

        $previous = null === $event->getPreviousStatusId() ? null : OrderStatusQuery::create()->findPk($event->getPreviousStatusId());

        if (0 === $orderId || null === $previous) {
            return;
        }

        try {
            if ($order->isPaid(false) && !$previous->isPaid(false)) {
                $this->onPayment($order, $before);
            } elseif ($order->isCancelled(false) && !$previous->isCancelled(false)) {
                $this->orders->cancelFor($order);
            }
        } catch (\Throwable $failure) {
            Tlog::getInstance()->error(\sprintf('The supplier orders of order %s were not handled: %s', (string) $order->getRef(), $failure->getMessage()));
        }
    }

    /** Handles the paid orders that waited for the transaction of a caller, now that it is over. */
    public function flush(): void
    {
        if ([] === $this->waiting || $this->callerTransaction->isOpen(Propel::getConnection(SupplierOrderTableMap::DATABASE_NAME))) {
            return;
        }

        $waiting = $this->waiting;
        $this->waiting = [];

        foreach ($waiting as $orderId => $uncovered) {
            $order = OrderQuery::create()->findPk($orderId);

            if (null === $order || !$order->isPaid(false)) {
                continue;
            }

            $this->createAndSend($order, $uncovered);
        }
    }

    public function clearSendingAlerts(SupplierOrderSentEvent $event): void
    {
        $this->orders->clearAlert((int) $event->getSupplierOrder()->getId(), SupplierOrderAlert::SendFailed, SupplierOrderAlert::SupplierInactive);
    }

    public function clearAlertsOfClosedOrders(SupplierOrderStateChangedEvent $event): void
    {
        if (\in_array($event->getTo(), [SupplierOrderState::Cancelled, SupplierOrderState::Closed], true)) {
            $this->orders->clearAlert((int) $event->getSupplierOrder()->getId(), ...SupplierOrderAlert::cases());
        }
    }

    public function reset(): void
    {
        $this->stockBeforePayment = [];
        $this->waiting = [];
    }

    /**
     * @param array<int, float>|null $before the stock read before the change of status
     */
    private function onPayment(Order $order, ?array $before): void
    {
        $sold = $this->orders->soldOnOrder((int) $order->getId());

        if ([] === $sold) {
            return;
        }

        $after = $this->orders->stockOf(array_keys($sold));
        $takenAtCreation = null;
        $uncovered = [];

        foreach ($sold as $id => $quantity) {
            $now = $after[$id] ?? 0.0;

            if (null !== $before && isset($before[$id]) && $now < $before[$id]) {
                // The payment took the units: the sale found the stock read before it.
                $stockForTheSale = $before[$id];
            } else {
                $takenAtCreation ??= $this->tookItsStockAtCreation($order, null !== $before);
                $stockForTheSale = $takenAtCreation ? $now + $quantity : $now;
            }

            $uncovered[$id] = SaleTriggeredSupplierOrders::uncoveredQuantity($quantity, $stockForTheSale);
        }

        if ($this->callerTransaction->isOpen(Propel::getConnection(SupplierOrderTableMap::DATABASE_NAME))) {
            $this->waiting[(int) $order->getId()] = $uncovered;

            return;
        }

        $this->createAndSend($order, $uncovered);
    }

    /**
     * @param array<int, float> $uncovered
     */
    private function createAndSend(Order $order, array $uncovered): void
    {
        try {
            $created = $this->orders->createFor($order, $uncovered);
            $this->orders->sendAutomatically(array_map(static fn ($supplierOrder): int => (int) $supplierOrder->getId(), $created));
        } catch (\Throwable $failure) {
            Tlog::getInstance()->error(\sprintf('The supplier orders of order %s were not created: %s', (string) $order->getRef(), $failure->getMessage()));
        }
    }

    /**
     * Whether the units of the order left the stock when it was placed. Without the stock read before
     * the payment (the change of status came another way), the order is taken to hold its units.
     */
    private function tookItsStockAtCreation(Order $order, bool $readBefore): bool
    {
        if (!$readBefore) {
            return true;
        }

        try {
            return $order->isStockManagedOnOrderCreation($this->dispatcher);
        } catch (\Throwable) {
            return true;
        }
    }
}
