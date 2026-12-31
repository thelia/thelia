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
 * still paid then: nothing is ordered for a payment that was rolled back. A cancelled order waits
 * the same way: the caller holds the order and its stock, and taking the draft of a supplier
 * then would lock in the other order than a sale does.
 */
final class SaleTriggeredSupplierOrdersListener implements EventSubscriberInterface, ResetInterface
{
    /** @var array<int, true> the customer orders to handle once the caller's transaction is over */
    private array $waiting = [];

    /** @var array<int, array{0: list<string>, 1: list<string>}> the paid orders edited, with the refs they sell less of then more of, to count again once the caller's transaction is over */
    private array $edited = [];

    /** @var array<int, true> the customer orders given up, to take off the drafts once the caller's transaction is over */
    private array $givenUp = [];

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
                $this->onPayment($order);
            } elseif (self::isGivenUp($order->isCancelled(false), $order->isRefunded(false)) && !self::isGivenUp($previous->isCancelled(false), $previous->isRefunded(false))) {
                $this->onGivenUp($order);
            }
        } catch (\Throwable $failure) {
            Tlog::getInstance()->error(\sprintf('The supplier orders of order %s were not handled: %s', (string) $order->getRef(), $failure->getMessage()));
        }
    }

    /** A paid order edited is counted again: what it no longer sells leaves the drafts or flags the orders sent, what its new lines lack is ordered. */
    public function onEdit(OrderEditEvent $event): void
    {
        $order = $event->getOrder();

        try {
            if (0 !== (int) $order->getId() && $order->isPaid(false)) {
                $this->onPaidOrderEdited($order, ...self::changedReferences($event->getSummary()));
            }
        } catch (\Throwable $failure) {
            Tlog::getInstance()->error(\sprintf('The supplier orders of order %s were not handled after its edit: %s', (string) $order->getRef(), $failure->getMessage()));
        }
    }

    /** Handles the orders paid or given up that waited for the transaction of a caller, now that it is over. */
    public function flush(): void
    {
        if (([] === $this->waiting && [] === $this->edited && [] === $this->givenUp) || $this->callerTransaction->isOpen(Propel::getConnection(SupplierOrderTableMap::DATABASE_NAME))) {
            return;
        }

        $waiting = $this->waiting;
        $edited = $this->edited;
        $givenUp = $this->givenUp;
        $this->reset();

        foreach (array_keys($givenUp) as $orderId) {
            $order = OrderQuery::create()->findPk($orderId);

            // A cancellation rolled back takes nothing off.
            if (null !== $order && self::isGivenUp($order->isCancelled(false), $order->isRefunded(false))) {
                $this->cancel($order, $edited[$orderId][0] ?? []);
            }
        }

        foreach ($edited as $orderId => [$lowered, $raised]) {
            $order = OrderQuery::create()->findPk($orderId);

            if (null !== $order && $order->isPaid(false)) {
                $this->countAgain($order, $lowered, $raised);
            }
        }

        foreach (array_keys($waiting) as $orderId) {
            $order = OrderQuery::create()->findPk($orderId);

            if (null === $order || !$order->isPaid(false)) {
                continue;
            }

            $this->create($order);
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
        $this->edited = [];
        $this->givenUp = [];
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

        $this->create($order);
    }

    /**
     * @param list<string> $lowered
     * @param list<string> $raised
     */
    private function onPaidOrderEdited(Order $order, array $lowered, array $raised): void
    {
        if ($this->callerTransaction->isOpen(Propel::getConnection(SupplierOrderTableMap::DATABASE_NAME))) {
            [$loweredBefore, $raisedBefore] = $this->edited[(int) $order->getId()] ?? [[], []];
            $this->edited[(int) $order->getId()] = [[...$loweredBefore, ...$lowered], [...$raisedBefore, ...$raised]];

            return;
        }

        $this->countAgain($order, $lowered, $raised);
    }

    /**
     * The lines an edit removed are gone from the order: only the event still names them.
     *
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

    /**
     * @param list<string> $lowered
     * @param list<string> $raised
     */
    private function countAgain(Order $order, array $lowered, array $raised): void
    {
        try {
            $this->orders->reduceFor($order, $lowered);
        } catch (\Throwable $failure) {
            Tlog::getInstance()->error(\sprintf('What order %s no longer sells was not taken off the supplier orders: %s', (string) $order->getRef(), $failure->getMessage()));
        }

        $this->create($order);

        try {
            $this->orders->reviewSentOrders($order, $lowered, $raised);
        } catch (\Throwable $failure) {
            Tlog::getInstance()->error(\sprintf('The supplier orders already sent for order %s were not reviewed after its edit: %s', (string) $order->getRef(), $failure->getMessage()));
        }
    }

    private function onGivenUp(Order $order): void
    {
        if ($this->callerTransaction->isOpen(Propel::getConnection(SupplierOrderTableMap::DATABASE_NAME))) {
            $this->givenUp[(int) $order->getId()] = true;

            return;
        }

        $this->cancel($order);
    }

    /** @param list<string> $refsTakenOff */
    private function cancel(Order $order, array $refsTakenOff = []): void
    {
        try {
            $this->orders->cancelFor($order, $refsTakenOff);
        } catch (\Throwable $failure) {
            Tlog::getInstance()->error(\sprintf('The supplier orders of order %s were not given up: %s', (string) $order->getRef(), $failure->getMessage()));
        }
    }

    /** What the order calls for is added to the drafts of its suppliers; they leave at the hour of each supplier. */
    private function create(Order $order): void
    {
        try {
            // Paid again after a cancellation: the supplier is no longer to be told.
            $this->orders->clearCancelledAlertsOf($order);
            $this->orders->createFor($order);
            $this->orders->settleReducedAlertsFor($order);
        } catch (\Throwable $failure) {
            Tlog::getInstance()->error(\sprintf('The supplier orders of order %s were not created: %s', (string) $order->getRef(), $failure->getMessage()));
        }
    }
}
