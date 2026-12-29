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
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Contracts\Service\ResetInterface;
use Thelia\Core\Event\Order\OrderEditEvent;
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Catalog\Stock\CallerTransactionInterface;
use Thelia\Domain\Purchasing\Enum\SupplierOrderAlert;
use Thelia\Domain\Purchasing\Enum\SupplierOrderState;
use Thelia\Domain\Purchasing\Event\SupplierOrderLinesChangedEvent;
use Thelia\Domain\Purchasing\Event\SupplierOrderSentEvent;
use Thelia\Domain\Purchasing\Event\SupplierOrderStateChangedEvent;
use Thelia\Log\Tlog;
use Thelia\Model\Map\SupplierOrderTableMap;
use Thelia\Model\Order;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderStatusQuery;

/**
 * Orders from the suppliers when a customer order is paid, by whatever path it is paid (payment
 * module, back office, API, command), or when a paid order is edited, and gives them up when it
 * is cancelled or refunded.
 *
 * Handled after the change of status and the actions of its status (priority 0, after
 * Action\Order::updateStatus at 128 and the status actions at 5): the stock is taken by then,
 * whoever takes it. A paid order is handled at once when no transaction of a caller is open,
 * otherwise once it is over (the same ends as StockLevelAnnouncer), and only if the order is
 * still paid then: an e-mail never leaves for a payment that was rolled back.
 */
final class SaleTriggeredSupplierOrdersListener implements EventSubscriberInterface, ResetInterface
{
    /** @var array<int, true> the customer orders to handle once the caller's transaction is over */
    private array $waiting = [];

    public function __construct(
        private readonly SaleTriggeredSupplierOrders $orders,
        private readonly CallerTransactionInterface $callerTransaction,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            TheliaEvents::ORDER_UPDATE_STATUS => ['onStatusChange', 0],
            TheliaEvents::ORDER_AFTER_EDIT => 'onEdit',
            SupplierOrderSentEvent::class => 'clearSendingAlerts',
            SupplierOrderStateChangedEvent::class => 'clearAlertsOfClosedOrders',
            SupplierOrderLinesChangedEvent::class => 'settleReducedAlert',
            KernelEvents::TERMINATE => ['flush', 90],
            ConsoleEvents::TERMINATE => ['flush', 90],
            WorkerMessageHandledEvent::class => ['flush', 90],
            WorkerMessageFailedEvent::class => ['flush', 90],
        ];
    }

    public function onStatusChange(OrderEvent $event): void
    {
        $order = $event->getOrder();
        $orderId = (int) $order->getId();
        $previous = null === $event->getPreviousStatusId() ? null : OrderStatusQuery::create()->findPk($event->getPreviousStatusId());

        if (0 === $orderId || null === $previous) {
            return;
        }

        try {
            if ($order->isPaid(false) && !$previous->isPaid(false)) {
                // Paid again after a cancellation: the supplier is no longer to be told.
                $this->orders->clearAlertsOfOrder($orderId, SupplierOrderAlert::SourceOrderCancelled);
                $this->onPayment($order);
            } elseif (self::isGivenUp($order->isCancelled(false), $order->isRefunded(false)) && !self::isGivenUp($previous->isCancelled(false), $previous->isRefunded(false))) {
                $this->orders->cancelFor($order);
            }
        } catch (\Throwable $failure) {
            Tlog::getInstance()->error(\sprintf('The supplier orders of order %s were not handled: %s', (string) $order->getRef(), $failure->getMessage()));
        }
    }

    /** A paid order edited is counted again: what its new lines lack is ordered, what it sells less of is cut or flagged. */
    public function onEdit(OrderEditEvent $event): void
    {
        $order = $event->getOrder();

        try {
            if (0 !== (int) $order->getId() && $order->isPaid(false)) {
                $this->onPayment($order);
                $this->orders->reviewAfterEdit($order, ...self::changedReferences($event->getSummary()));
            }
        } catch (\Throwable $failure) {
            Tlog::getInstance()->error(\sprintf('The supplier orders of order %s were not handled after its edit: %s', (string) $order->getRef(), $failure->getMessage()));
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

        foreach (array_keys($waiting) as $orderId) {
            $order = OrderQuery::create()->findPk($orderId);

            if (null === $order || !$order->isPaid(false)) {
                continue;
            }

            $this->createAndSend($order);
        }
    }

    public function clearSendingAlerts(SupplierOrderSentEvent $event): void
    {
        $this->orders->clearAlert((int) $event->getSupplierOrder()->getId(), SupplierOrderAlert::SendFailed, SupplierOrderAlert::SupplierInactive);
    }

    /** The merchant lowered the order, or the supplier confirmed less. */
    public function settleReducedAlert(SupplierOrderLinesChangedEvent $event): void
    {
        $this->orders->settleReducedAlert((int) $event->getSupplierOrder()->getId());
    }

    public function clearAlertsOfClosedOrders(SupplierOrderStateChangedEvent $event): void
    {
        $supplierOrderId = (int) $event->getSupplierOrder()->getId();

        if (\in_array($event->getTo(), [SupplierOrderState::Cancelled, SupplierOrderState::Closed], true)) {
            $this->orders->clearAlert($supplierOrderId, ...SupplierOrderAlert::cases());
        } elseif (SupplierOrderState::Received === $event->getTo()) {
            // Everything came in: there is nothing left to cancel or close.
            $this->orders->clearAlert($supplierOrderId, SupplierOrderAlert::SourceOrderCancelled, SupplierOrderAlert::SourceOrderReduced);
        }
    }

    public function reset(): void
    {
        $this->waiting = [];
    }

    /**
     * @param array<string, mixed> $summary
     *
     * @return array{0: list<string>, 1: list<string>} the references sold less of, or no longer, then those sold more of
     */
    private static function changedReferences(array $summary): array
    {
        $lowered = array_column($summary['removed'] ?? [], 'ref');
        $raised = array_column($summary['added'] ?? [], 'ref');

        foreach ($summary['quantities'] ?? [] as ['ref' => $reference, 'from' => $from, 'to' => $to]) {
            if ($to < $from) {
                $lowered[] = $reference;
            } elseif ($to > $from) {
                $raised[] = $reference;
            }
        }

        return [array_values(array_map(strval(...), $lowered)), array_values(array_map(strval(...), $raised))];
    }

    /** A customer order cancelled or refunded gives up what was ordered for it. */
    private static function isGivenUp(bool $cancelled, bool $refunded): bool
    {
        return $cancelled || $refunded;
    }

    private function onPayment(Order $order): void
    {
        if ($this->callerTransaction->isOpen(Propel::getConnection(SupplierOrderTableMap::DATABASE_NAME))) {
            $this->waiting[(int) $order->getId()] = true;

            return;
        }

        $this->createAndSend($order);
    }

    private function createAndSend(Order $order): void
    {
        try {
            $created = $this->orders->createFor($order);
            $this->orders->sendAutomatically(array_map(static fn ($supplierOrder): int => (int) $supplierOrder->getId(), $created));
            $this->orders->settleReducedAlertsFor($order);
        } catch (\Throwable $failure) {
            Tlog::getInstance()->error(\sprintf('The supplier orders of order %s were not created: %s', (string) $order->getRef(), $failure->getMessage()));
        }
    }
}
