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

namespace Thelia\Action;

use Propel\Runtime\ActiveQuery\ModelCriteria;
use Propel\Runtime\Connection\ConnectionInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Thelia\Core\Event\OrderReturn\OrderReturnEvent;
use Thelia\Core\Event\ProductSaleElement\StockLevelChange;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Catalog\Quantity\QuantityScale;
use Thelia\Domain\Catalog\Stock\CallerTransaction;
use Thelia\Domain\Catalog\Stock\StockLevelAnnouncer;
use Thelia\Domain\OrderReturn\EventListener\SendOrderReturnStatusEmailListener;
use Thelia\Domain\OrderReturn\Exception\ReturnNotAllowedException;
use Thelia\Domain\OrderReturn\OrderReturnStateMachine;
use Thelia\Domain\OrderReturn\Service\OrderReturnComposer;
use Thelia\Domain\OrderReturn\Service\OrderReturnWriteTransaction;
use Thelia\Domain\OrderReturn\Service\OrderReturnWriteTransactionInterface;
use Thelia\Domain\OrderReturn\Service\RefundAmountCalculator;
use Thelia\Domain\OrderReturn\Service\ReturnEligibilityChecker;
use Thelia\Domain\OrderReturn\Service\StockIncrementer;
use Thelia\Domain\Pricing\MoneyRounding;
use Thelia\Mailer\MailerFactory;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Customer;
use Thelia\Model\Map\OrderProductTableMap;
use Thelia\Model\Map\OrderReturnLineTableMap;
use Thelia\Model\Map\OrderReturnTableMap;
use Thelia\Model\MessageQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderProductQuery;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderReturn as OrderReturnModel;
use Thelia\Model\OrderReturnLineQuery;
use Thelia\Model\OrderReturnQuery;
use Thelia\Model\OrderReturnReason;
use Thelia\Model\OrderReturnStatus;
use Thelia\Model\OrderReturnStatusQuery;

/**
 * Drives a return through its state machine: it validates each transition,
 * restocks the received goods according to the shop setting and recomputes the
 * refundable amount. The customer is told of the change by
 * {@see SendOrderReturnStatusEmailListener}, once the line recording it has been
 * written, which is why none of the three gestures dispatches the mail itself.
 */
class OrderReturn extends BaseAction implements EventSubscriberInterface
{
    /**
     * Restock every received line whatever its condition.
     */
    public const RESTOCK_MODE_AUTO = 'auto';
    /**
     * Never restock automatically.
     */
    public const RESTOCK_MODE_NEVER = 'never';
    /**
     * Restock only the lines the merchant marked as resellable.
     */
    public const RESTOCK_MODE_RESELLABLE = 'resellable';

    public const RESTOCK_MODE_CONFIG_KEY = 'order_return_restock_mode';

    public function __construct(
        protected MailerFactory $mailer,
        protected OrderReturnStateMachine $stateMachine,
        protected StockIncrementer $stockIncrementer,
        protected RefundAmountCalculator $refundCalculator,
        protected ReturnEligibilityChecker $eligibility,
        protected OrderReturnComposer $composer,
        // Optional so that a subclass written against the previous constructor
        // keeps working; the container always injects the shared instance,
        // which the eligibility checker reads too.
        protected OrderReturnWriteTransactionInterface $transaction = new OrderReturnWriteTransaction(),
        // Optional for the same reason: without it, the restocked quantities go through an announcer
        // of this instance (see announce()), which waits for the transaction of a caller as well.
        protected ?StockLevelAnnouncer $stockLevelAnnouncer = null,
    ) {
    }

    /**
     * Open a return: the caller hands over an unsaved return carrying its order,
     * its customer and its lines, and gets back a written one.
     *
     * Everything else belongs to the domain and is stamped here - the eligibility
     * of every line under the row lock that protects it, the refundable amount,
     * the reason wording snapshot, the opening status and the reference - so the
     * merchant screens, the API and a module all open a return the same way
     * instead of each writing their own rows.
     *
     * @throws ReturnNotAllowedException when a line may not be returned
     */
    public function create(OrderReturnEvent $event, string $eventName, EventDispatcherInterface $dispatcher): void
    {
        $return = $event->getOrderReturn();
        $order = $return->getOrder();
        $customer = $return->getCustomer();

        if (!$order instanceof Order || !$customer instanceof Customer) {
            throw new ReturnNotAllowedException('A return needs both an order and the customer it belongs to.');
        }

        $initialStatusId = $this->composer->initialStatusId();

        if (null === $initialStatusId) {
            throw new ReturnNotAllowedException('The opening return status does not exist.');
        }

        // Before any lock: a return naming the order of another customer is
        // refused without holding that order, even for the length of a refusal.
        if ((int) $order->getCustomerId() !== (int) $customer->getId()) {
            throw new ReturnNotAllowedException(ReturnEligibilityChecker::ORDER_NOT_USABLE_MESSAGE);
        }

        $orderProductIds = [];
        foreach ($return->getOrderReturnLines() as $line) {
            $orderProductIds[] = (int) $line->getOrderProductId();
        }

        // Checking how much of a line is still returnable and writing the return
        // that consumes it belong to the same transaction, the rows locked before
        // anything is read, or two callers arriving together are both allowed
        // the same last unit.
        $this->transaction->run((int) $order->getId(), $orderProductIds, function (ConnectionInterface $connection) use ($return, $order, $customer, $initialStatusId): void {
            // Read again once locked: the order the caller handed over was
            // loaded before, maybe before another request changed its status.
            // Nested in a transaction of the caller, this plain read returns
            // the picture of that transaction, as every other read of it does.
            $order = OrderQuery::create()->findPk($order->getId(), $connection)
                ?? throw new ReturnNotAllowedException('The order does not exist.');

            // A customer-opened return goes through the full opening gate
            // (feature on, ownership, paid, window); the merchant-initiated
            // path does not.
            if (!$return->getCreatedByAdmin()) {
                $this->eligibility->assertOrderReturnable($order, $customer);
            }

            $lines = [];
            $requested = [];

            foreach ($return->getOrderReturnLines() as $line) {
                $orderProduct = $line->getOrderProduct();

                if (!$orderProduct instanceof OrderProduct) {
                    throw new ReturnNotAllowedException('A return line must name the order product it is about.');
                }

                $lines[] = [$line, $orderProduct];
                $requested[] = ['order_product' => $orderProduct, 'quantity' => (float) $line->getQuantity()];
            }

            if ([] === $requested) {
                throw new ReturnNotAllowedException('A return must carry at least one line.');
            }

            // Each line is rounded to the cent, the return as a whole is not the sum of
            // these: the order rounded the sum of its lines, and that is what was paid.
            $priced = $this->composer->priceRequestedReturn($order, $customer, $requested);

            foreach ($lines as $index => [$line, $orderProduct]) {
                $line->setProductSaleElementsId($orderProduct->getProductSaleElementsId());
                $line->setRefundAmount(number_format($priced['lines'][$index], 6, '.', ''));
            }

            $total = $priced['total'];

            $reason = $return->getOrderReturnReason();

            if ($reason instanceof OrderReturnReason) {
                $return->setReasonTitle($this->composer->reasonTitleFor($reason, $order));
            }

            if ($return->getIncludePostage()) {
                $total += $this->composer->postageRefund($order);
            }

            $return
                ->setStatusId($initialStatusId)
                ->setRefundAmount(number_format(MoneyRounding::toTheCent($total), 2, '.', ''))
                ->save($connection);
        });

        $event->setOrderReturn($return);
    }

    /**
     * Point the reception of a return: what the merchant says came back, line by
     * line, is written, put back in stock according to the shop setting, and the
     * refundable amount is recomputed on the received quantities rather than the
     * requested ones. The return then moves to the received status.
     *
     * Recording and moving are one gesture on purpose: they are two writes on
     * the same rows, and splitting them would let the same units be restocked
     * twice - once here and once on the transition.
     *
     * The received quantities are read from {@see OrderReturnEvent::getReceivedLines()},
     * keyed by return line id.
     *
     * @throws ReturnNotAllowedException when a quantity is impossible, or the return is not open for reception
     */
    public function receive(OrderReturnEvent $event, string $eventName, EventDispatcherInterface $dispatcher): void
    {
        $return = $event->getOrderReturn();
        $declaredLines = $event->getReceivedLines();

        $receivedStatus = OrderReturnStatusQuery::create()->findOneByCodeCached(OrderReturnStatus::CODE_RECEIVED);

        if (null === $receivedStatus) {
            throw new ReturnNotAllowedException('The received return status does not exist.');
        }

        $changes = $this->inReturnTransaction($return, function (ConnectionInterface $connection) use ($return, $declaredLines, $receivedStatus): array {
            $fromCode = $return->getStatusCode();

            if (null === $fromCode || !$this->stateMachine->canTransition($fromCode, OrderReturnStatus::CODE_RECEIVED)) {
                throw new ReturnNotAllowedException('The return cannot move from "%from" to "%to".', parameters: ['%from' => $fromCode ?? 'none', '%to' => OrderReturnStatus::CODE_RECEIVED]);
            }

            foreach ($return->getOrderReturnLines() as $line) {
                $declared = $declaredLines[(int) $line->getId()] ?? null;

                if (null === $declared) {
                    continue;
                }

                $quantity = (float) $declared['quantity'];

                $this->eligibility->assertReceivable($line->getOrderProduct($connection), $quantity, (float) $line->getQuantity(), (float) $line->getQuantityReceived());

                $line->setQuantityReceived($quantity);

                if (\array_key_exists('condition', $declared)) {
                    $line->setReceivedCondition($declared['condition']);
                }

                if (\array_key_exists('resellable', $declared)) {
                    $line->setResellable((bool) $declared['resellable']);
                }

                $line->save($connection);
            }

            $changes = $this->restockReceivedLines($return, $connection);

            $return
                ->setRefundAmount(number_format(MoneyRounding::toTheCent($this->repriceOnTheReceivedQuantities($return, $connection)), 2, '.', ''))
                ->setStatusId((int) $receivedStatus->getId())
                ->save($connection);

            return $changes;
        });

        $this->announce($changes, $dispatcher);

        $event->setOrderReturn($return);
    }

    /**
     * Move a return to a new status, enforcing the authorized transitions.
     *
     * @throws ReturnNotAllowedException when the transition is not authorized
     */
    public function updateStatus(OrderReturnEvent $event, string $eventName, EventDispatcherInterface $dispatcher): void
    {
        $return = $event->getOrderReturn();
        $targetStatusId = $event->getTargetStatusId();

        if (null === $targetStatusId) {
            throw new ReturnNotAllowedException('No target status given for the return status update.');
        }

        $targetStatus = OrderReturnStatusQuery::create()->findPk($targetStatusId);

        if (null === $targetStatus) {
            throw new ReturnNotAllowedException('The target return status does not exist.');
        }

        $toCode = $targetStatus->getEffectiveCode();

        $changes = $this->inReturnTransaction($return, function (ConnectionInterface $connection) use ($return, $event, $targetStatusId, $toCode): array {
            $fromCode = $return->getStatusCode();

            if (null === $fromCode || !$this->stateMachine->canTransition($fromCode, $toCode)) {
                throw new ReturnNotAllowedException('The return cannot move from "%from" to "%to".', parameters: ['%from' => $fromCode ?? 'none', '%to' => $toCode]);
            }

            $expectedCode = $event->getExpectedStatusCode();

            if (null !== $expectedCode && $expectedCode !== $fromCode) {
                throw new ReturnNotAllowedException('The return is no longer "%expected" but "%actual".', parameters: ['%expected' => $expectedCode, '%actual' => $fromCode]);
            }

            $changes = [];

            if (OrderReturnStatus::CODE_RECEIVED === $toCode) {
                $changes = $this->restockReceivedLines($return, $connection);
                $return->setRefundAmount(number_format(MoneyRounding::toTheCent($this->repriceOnTheReceivedQuantities($return, $connection)), 2, '.', ''));
            }

            if (OrderReturnStatus::CODE_REFUSED === $toCode && null !== $event->getRefusalReason()) {
                $return->setRefusalReason($event->getRefusalReason());
            }

            $return->setStatusId($targetStatusId)->save($connection);
            $event->setPreviousStatusCode($fromCode);

            return $changes;
        });

        $this->announce($changes, $dispatcher);

        $event->setOrderReturn($return);
    }

    /**
     * Notify the customer of a return status change, when a message is configured for it.
     * Reached through ORDER_RETURN_SEND_STATUS_EMAIL, dispatched by
     * {@see \Thelia\Domain\OrderReturn\Service\OrderReturnStatusEmailDispatcher}.
     */
    public function sendStatusEmail(OrderReturnEvent $event): void
    {
        $return = $event->getOrderReturn();
        $customer = $return->getCustomer();

        if (null === $customer) {
            return;
        }

        $messageCode = 'order_return_status_changed';

        // The message is provided by the install/skeleton layer; stay a no-op
        // until it is configured so the state machine never fails on a missing
        // template.
        if (null === MessageQuery::create()->findOneByName($messageCode)) {
            return;
        }

        $this->mailer->sendEmailToCustomer($messageCode, $customer, [
            'return_id' => $return->getId(),
            'return_ref' => $return->getRef(),
            'order_id' => $return->getOrderId(),
            'order_ref' => $return->getOrder()?->getRef(),
            'status_code' => $return->getStatusCode(),
            'refusal_reason' => $return->getRefusalReason(),
            'previous_status_code' => $event->getPreviousStatusCode(),
        ]);
    }

    /**
     * What the return refunds once received, its lines priced again on what came
     * back: a line keeps the amount it refunds, which is what the next return on
     * the same order product is capped by.
     */
    private function repriceOnTheReceivedQuantities(OrderReturnModel $return, ConnectionInterface $connection): float
    {
        $total = $this->composer->repriceReturn($return, true, $connection);

        foreach ($return->getOrderReturnLines(null, $connection) as $line) {
            $line->save($connection);
        }

        return $total;
    }

    /**
     * Runs $work in the transaction a return is written in, with the locks
     * every return write takes in the same order - the order, then the order
     * product lines of the return by increasing id - and then the return row:
     * a reception and a patch of one of its lines wait on each other, so the
     * reception never restocks a quantity a patch is changing, nor checks its
     * own against a quantity a patch is changing.
     *
     * The order product lines are read before the transaction, for the ids of
     * the rows to lock only.
     *
     * @param callable(ConnectionInterface): list<StockLevelChange> $work the changes of stock it wrote
     *
     * @return list<StockLevelChange>
     */
    private function inReturnTransaction(OrderReturnModel $return, callable $work): array
    {
        /** @var list<int> $orderProductIds */
        $orderProductIds = array_map(intval(...), OrderReturnLineQuery::create()
            ->filterByOrderReturnId((int) $return->getId())
            ->select([OrderReturnLineTableMap::COL_ORDER_PRODUCT_ID])
            ->find()
            ->getData());

        /** @var list<StockLevelChange> $changes */
        $changes = $this->transaction->run((int) $return->getOrderId(), $orderProductIds, function (ConnectionInterface $connection) use ($return, $work): array {
            $this->lockReturn($return, $connection);

            return $work($connection);
        });

        return $changes;
    }

    /**
     * Tells the listeners of the stock levels what the restocking changed, now that the stock is
     * written for good: at once when the transaction of the return was the outermost, when the
     * transaction of a caller is over otherwise, never when it is rolled back.
     *
     * @param list<StockLevelChange> $changes
     */
    private function announce(array $changes, EventDispatcherInterface $dispatcher): void
    {
        if (!$this->stockLevelAnnouncer instanceof StockLevelAnnouncer) {
            // Built without the shared announcer (a subclass, a module written against the previous
            // constructor): one of its own, that waits for the transaction of a caller like the
            // shared one and is flushed at the same moments, once it is subscribed to the dispatcher.
            $this->stockLevelAnnouncer = new StockLevelAnnouncer($dispatcher, new CallerTransaction());
            $dispatcher->addSubscriber($this->stockLevelAnnouncer);
        }

        $this->stockLevelAnnouncer->announceChanges($changes);
    }

    /**
     * Holds the return row until the end of the transaction in progress and
     * rereads it with its lines, so two callers cannot decide on the same
     * stale status or quantities. The lines leave the instance pool first: a
     * deep reload reads them again, but a pooled line would come back as it
     * was loaded before the lock.
     *
     * In a transaction this reception opened, its plain reads see every commit
     * up to the locks, and a deep reload is enough. Nested in a transaction the
     * caller opened, a plain read returns the picture the caller took at its
     * first read, whatever was committed since: the return and its lines are
     * then read with locking reads, which see the last commit.
     */
    private function lockReturn(OrderReturnModel $return, ConnectionInterface $connection): void
    {
        OrderReturnLineTableMap::clearInstancePool();

        if (!$this->transaction->readsSeeCommits()) {
            $this->rereadLocked($return, $connection);

            return;
        }

        $lock = $connection->prepare('SELECT `id` FROM `order_return` WHERE `id` = :id FOR UPDATE');
        $lock->bindValue(':id', $return->getId(), \PDO::PARAM_INT);
        $lock->execute();
        $lock->closeCursor();

        $return->reload(true, $connection);
    }

    /**
     * Loads the return and its lines as they are now, each held by a locking
     * read on its primary key: the return first, then its lines by increasing
     * id, as a patch of a line takes them. The ids of the lines come from a
     * plain read, which is enough: a return never gains nor loses a line once
     * written, and a line that is gone is left out.
     */
    private function rereadLocked(OrderReturnModel $return, ConnectionInterface $connection): void
    {
        OrderReturnTableMap::removeInstanceFromPool((string) $return->getId());

        $dataFetcher = OrderReturnQuery::create()
            ->filterById($return->getId())
            ->lockForUpdate()
            ->setFormatter(ModelCriteria::FORMAT_STATEMENT)
            ->find($connection);
        $row = $dataFetcher->fetch();
        $dataFetcher->close();

        if (!$row) {
            throw new ReturnNotAllowedException('The return does not exist.');
        }

        $return->hydrate($row, 0, true, $dataFetcher->getIndexType());

        /** @var list<int> $lineIds */
        $lineIds = array_map(intval(...), OrderReturnLineQuery::create()
            ->filterByOrderReturnId((int) $return->getId())
            ->orderById()
            ->select([OrderReturnLineTableMap::COL_ID])
            ->find($connection)
            ->getData());

        $return->clearOrderReturnLines();

        foreach ($lineIds as $lineId) {
            $line = OrderReturnLineQuery::create()->filterById($lineId)->lockForUpdate()->findOne($connection);

            if (null !== $line) {
                $return->addOrderReturnLine($line);
            }
        }

        $return->resetPartialOrderReturnLines(false);
    }

    /**
     * @return list<StockLevelChange> what went back to the shared counter of each sale element
     */
    private function restockReceivedLines(OrderReturnModel $return, ConnectionInterface $connection): array
    {
        $mode = ConfigQuery::read(self::RESTOCK_MODE_CONFIG_KEY, self::RESTOCK_MODE_RESELLABLE);

        if (self::RESTOCK_MODE_NEVER === $mode) {
            return [];
        }

        $saleUnitId = $return->getOrder()?->getSaleUnitId();
        $quantities = [];

        foreach ($return->getOrderReturnLines() as $line) {
            $quantity = (float) $line->getQuantityReceived();

            if ($quantity <= 0) {
                continue;
            }

            $fitForSale = self::RESTOCK_MODE_RESELLABLE !== $mode || (bool) $line->getResellable();

            // What goes back to the stock is sold again: the margins read on the line whether its cost came back.
            if ($fitForSale && !$line->getResellable()) {
                $line->setResellable(true)->save($connection);
            }

            // A pack goes back as its components: the sale element of the pack holds no stock.
            // The line of the order is the one the refund reads right after: asking it costs nothing more.
            $orderProduct = $line->getOrderProduct();

            if ($orderProduct instanceof OrderProduct && $orderProduct->isBundleLine()) {
                foreach ($this->stockIncrementer->componentLinesOfBundle($orderProduct, $quantity, $connection) as [$componentLine, $componentQuantity]) {
                    $quantities[] = [(int) $componentLine->getProductSaleElementsId(), $this->bringBack($componentLine, $componentQuantity, $fitForSale, $connection)];
                }

                continue;
            }

            $productSaleElementsId = $line->getProductSaleElementsId();

            if (null !== $productSaleElementsId && $orderProduct instanceof OrderProduct) {
                $quantities[] = [(int) $productSaleElementsId, $this->bringBack($orderProduct, $quantity, $fitForSale, $connection)];
            }
        }

        $quantities = array_values(array_filter($quantities, static fn (array $move): bool => 0.0 !== $move[1]));

        return $this->stockIncrementer->moveInAscendingId($quantities, $connection, $saleUnitId);
    }

    /**
     * Writes a returned quantity on the line of the order and answers what it moves in stock,
     * once what a change of order status gave back and the earlier returns are counted: what
     * goes back when it is fit for sale, and, below zero, what leaves the stock when it is not
     * and the status had put it back already.
     * The line is read again with a lock: a status change writes it too.
     *
     * Units the status gave back are the return's from now on: an order paid again does not
     * take them a second time, and given up again does not give them back.
     */
    private function bringBack(OrderProduct $orderProduct, float $quantity, bool $fitForSale, ConnectionInterface $connection): float
    {
        OrderProductTableMap::removeInstanceFromPool((string) $orderProduct->getId());

        $line = OrderProductQuery::create()->filterById($orderProduct->getId())->lockForUpdate()->findOne($connection);

        if (null === $line) {
            return 0.0;
        }

        $released = (float) $line->getQuantityReleased();
        $notReturned = $line->getQuantityNotReturned();
        $returned = round(min($quantity, $notReturned), QuantityScale::MAXIMUM_DECIMALS);
        $stillOut = round(max(0.0, min($returned, $notReturned - $released)), QuantityScale::MAXIMUM_DECIMALS);
        $alreadyBack = round($returned - $stillOut, QuantityScale::MAXIMUM_DECIMALS);

        if ($returned > 0.0) {
            $fitForSale
                ? $line->setQuantityRestocked(round((float) $line->getQuantityRestocked() + $returned, QuantityScale::MAXIMUM_DECIMALS))
                : $line->setQuantityWrittenOff(round((float) $line->getQuantityWrittenOff() + $returned, QuantityScale::MAXIMUM_DECIMALS));

            $line
                ->setQuantityReleased(round(max(0.0, $released - $alreadyBack), QuantityScale::MAXIMUM_DECIMALS))
                ->save($connection);
        }

        if (!$fitForSale) {
            return -$alreadyBack;
        }

        // Beyond what the line sold, the units replaced a returned one (order_return_cumulative_quantity
        // turned off): neither the status nor an earlier return gave them back.
        return round($stillOut + ($quantity - $returned), QuantityScale::MAXIMUM_DECIMALS);
    }

    public static function getSubscribedEvents(): array
    {
        return [
            TheliaEvents::ORDER_RETURN_CREATE => ['create', 128],
            TheliaEvents::ORDER_RETURN_RECEIVE => ['receive', 128],
            TheliaEvents::ORDER_RETURN_UPDATE_STATUS => ['updateStatus', 128],
            TheliaEvents::ORDER_RETURN_SEND_STATUS_EMAIL => ['sendStatusEmail', 128],
        ];
    }
}
