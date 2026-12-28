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

namespace Thelia\Domain\Credit\Service;

use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Credit\Event\SettlementEvent;
use Thelia\Domain\Credit\Exception\InvalidSettlementException;
use Thelia\Domain\Payment\Service\CurrencyMinorUnit;
use Thelia\Model\Admin;
use Thelia\Model\Map\OrderSettlementTableMap;
use Thelia\Model\Map\OrderTableMap;
use Thelia\Model\Order;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderSettlement;
use Thelia\Model\OrderSettlementQuery;
use Thelia\Model\OrderStatus;
use Thelia\Model\OrderStatusQuery;

/**
 * The settlements of an order: what the customer paid the shop, in part or in full, outside the
 * payment module (a transfer or a cheque received for an order paid on account).
 *
 * A settlement is never deleted nor edited. It is cancelled, which keeps it with who cancelled it,
 * when and why; to change one, {@see self::replace()} cancels it with a reason and records another
 * in its place, linked to it, so that the trace is complete: the old value stays on the cancelled
 * line, the new one is a line of its own. The outstanding reads the settlements that were not
 * cancelled.
 *
 * The order row is held for the whole operation, locked before anything else is read in the
 * transaction: the read view of InnoDB freezes at the first plain read, and one taken before the
 * lock would not show what the operation waited for wrote. The rows are then hydrated from the
 * database, never taken from the instance pool. So two settlements recorded at the same
 * moment cannot add up to more than the order owes. An amount that is not positive, or that is
 * more than what is left to settle, is refused with an {@see InvalidSettlementException}. The
 * settlement that brings the balance to zero moves an unpaid order to paid through
 * ORDER_UPDATE_STATUS, in the same transaction: both are written, or neither. An order in any
 * other status keeps it.
 *
 * Cancelling a settlement does not move a paid order back to unpaid: the shop decides what a
 * payment that was taken back means for the order, and moves its status itself.
 *
 * The administrator is an argument: the right to settle (`admin.customer.credit`) and the anti-replay
 * token are checked by the back office, the author is kept on the line with their login, which
 * outlives the account (the core keeps no foreign key to an administrator).
 */
final readonly class SettlementService
{
    private const int METHOD_LENGTH = 100;

    private const int REFERENCE_LENGTH = 255;

    private const int REASON_LENGTH = 255;

    public function __construct(
        private OutstandingCalculator $outstandingCalculator,
        private EventDispatcherInterface $dispatcher,
    ) {
    }

    /**
     * @param string $amount a positive DECIMAL, in the currency of the order
     * @param string $note   plain text: the tags are stripped when it is written
     *
     * @throws InvalidSettlementException
     */
    public function record(
        int|Order $order,
        string $amount,
        \DateTimeInterface $paidAt,
        string $method,
        ?string $reference,
        ?string $note,
        Admin $admin,
    ): OrderSettlement {
        $orderId = $order instanceof Order ? (int) $order->getId() : $order;

        if (!CreditAmount::isValid($amount) || CreditAmount::compare($amount, '0') <= 0) {
            throw InvalidSettlementException::amountIsNotPositive($amount);
        }

        [$method, $reference, $note] = $this->cleaned($method, $reference, $note);

        $connection = Propel::getConnection(OrderSettlementTableMap::DATABASE_NAME);
        $connection->beginTransaction();

        try {
            $statusId = OrderQuery::create()->lockStatusIdForUpdate($orderId, $connection)
                ?? throw InvalidSettlementException::unknownOrder($orderId);
            $this->forgetTheRowsReadBeforeTheLock();
            $stored = OrderQuery::create()->filterById($orderId)->findOne($connection)
                ?? throw InvalidSettlementException::unknownOrder($orderId);

            $this->assertOrderIsOpen($stored, $statusId);

            $balance = $this->outstandingCalculator->balanceOfOrder($orderId, $connection);
            $amount = $this->amountToSettle($amount, $balance, $stored);

            $settlement = $this->enter($stored, $amount, $paidAt, $method, $reference, $note, $admin, null, $connection);

            $this->payOrderWhenSettled($stored, $amount, $balance);

            $connection->commit();
        } catch (\Throwable $throwable) {
            $connection->rollBack();

            throw $throwable;
        }

        $this->outstandingCalculator->forget((int) $stored->getCustomerId());
        $this->dispatcher->dispatch(new SettlementEvent($settlement), TheliaEvents::CREDIT_SETTLEMENT_RECORD);

        return $settlement;
    }

    /**
     * @throws InvalidSettlementException
     */
    public function cancel(int|OrderSettlement $settlement, string $reason, Admin $admin): OrderSettlement
    {
        $settlementId = $settlement instanceof OrderSettlement ? (int) $settlement->getId() : $settlement;
        $reason = $this->cleanedReason($reason);

        $connection = Propel::getConnection(OrderSettlementTableMap::DATABASE_NAME);
        $orderId = $this->orderIdOf($settlementId, $connection);
        $connection->beginTransaction();

        try {
            OrderQuery::create()->lockStatusIdForUpdate($orderId, $connection);
            $this->forgetTheRowsReadBeforeTheLock();

            // Read again under the lock: another administrator may have cancelled it a moment ago.
            $stored = OrderSettlementQuery::create()->filterById($settlementId)->findOne($connection)
                ?? throw InvalidSettlementException::unknownSettlement($settlementId);

            if (null !== $stored->getCancelledAt()) {
                throw InvalidSettlementException::alreadyCancelled($settlementId);
            }

            $stored
                ->setCancelledAt(new \DateTimeImmutable())
                ->setCancelledByAdminId($admin->getId())
                ->setCancelReason($reason)
                ->save($connection);

            $customerId = (int) OrderQuery::create()->filterById($orderId)->select(['CustomerId'])->findOne($connection);

            $connection->commit();
        } catch (\Throwable $throwable) {
            $connection->rollBack();

            throw $throwable;
        }

        $this->outstandingCalculator->forget($customerId);
        $this->dispatcher->dispatch(new SettlementEvent($stored), TheliaEvents::CREDIT_SETTLEMENT_CANCEL);

        return $stored;
    }

    /**
     * Changes a settlement: the one given is cancelled with the reason, and the settlement that takes
     * its place is recorded in the same transaction, under the same lock on the order, linked to the
     * one it replaces. The new amount is checked against what the order owes once the old settlement
     * no longer counts. A settlement that was already cancelled, or that already has a replacement,
     * cannot be replaced again.
     *
     * @param string $amount a positive DECIMAL, in the currency of the order
     * @param string $reason why the settlement is changed, kept on the cancelled one
     * @param string $note   plain text: the tags are stripped when it is written
     *
     * @throws InvalidSettlementException
     */
    public function replace(
        int|OrderSettlement $settlement,
        string $reason,
        string $amount,
        \DateTimeInterface $paidAt,
        string $method,
        ?string $reference,
        ?string $note,
        Admin $admin,
    ): OrderSettlement {
        $settlementId = $settlement instanceof OrderSettlement ? (int) $settlement->getId() : $settlement;
        $reason = $this->cleanedReason($reason);

        if (!CreditAmount::isValid($amount) || CreditAmount::compare($amount, '0') <= 0) {
            throw InvalidSettlementException::amountIsNotPositive($amount);
        }

        [$method, $reference, $note] = $this->cleaned($method, $reference, $note);

        $connection = Propel::getConnection(OrderSettlementTableMap::DATABASE_NAME);
        $orderId = $this->orderIdOf($settlementId, $connection);
        $connection->beginTransaction();

        try {
            $statusId = OrderQuery::create()->lockStatusIdForUpdate($orderId, $connection)
                ?? throw InvalidSettlementException::unknownOrder($orderId);
            $this->forgetTheRowsReadBeforeTheLock();
            $stored = OrderQuery::create()->filterById($orderId)->findOne($connection)
                ?? throw InvalidSettlementException::unknownOrder($orderId);

            $this->assertOrderIsOpen($stored, $statusId);

            // Read again under the lock: another administrator may have cancelled or replaced it a moment ago.
            $replaced = OrderSettlementQuery::create()->filterById($settlementId)->findOne($connection)
                ?? throw InvalidSettlementException::unknownSettlement($settlementId);

            if (null !== $replaced->getCancelledAt()) {
                throw InvalidSettlementException::alreadyCancelled($settlementId);
            }

            // What the order owes once the settlement replaced no longer counts, checked before anything is written.
            $balance = CreditAmount::add($this->outstandingCalculator->balanceOfOrder($orderId, $connection), (string) $replaced->getAmount());
            $amount = $this->amountToSettle($amount, $balance, $stored);

            $replaced
                ->setCancelledAt(new \DateTimeImmutable())
                ->setCancelledByAdminId($admin->getId())
                ->setCancelReason($reason)
                ->save($connection);

            $replacement = $this->enter($stored, $amount, $paidAt, $method, $reference, $note, $admin, $settlementId, $connection);
            $this->payOrderWhenSettled($stored, $amount, $balance);

            $connection->commit();
        } catch (\Throwable $throwable) {
            $connection->rollBack();

            throw $throwable;
        }

        $this->outstandingCalculator->forget((int) $stored->getCustomerId());
        $this->dispatcher->dispatch(new SettlementEvent($replaced), TheliaEvents::CREDIT_SETTLEMENT_CANCEL);
        $this->dispatcher->dispatch(new SettlementEvent($replacement), TheliaEvents::CREDIT_SETTLEMENT_RECORD);

        return $replacement;
    }

    /**
     * Read before the transaction, a settlement never changing order: see the class comment.
     *
     * @throws InvalidSettlementException
     */
    private function orderIdOf(int $settlementId, ConnectionInterface $connection): int
    {
        return (int) (OrderSettlementQuery::create()->filterById($settlementId)->select(['OrderId'])->findOne($connection)
            ?? throw InvalidSettlementException::unknownSettlement($settlementId));
    }

    private function forgetTheRowsReadBeforeTheLock(): void
    {
        OrderTableMap::clearInstancePool();
        OrderSettlementTableMap::clearInstancePool();
    }

    /**
     * @return array{string, ?string, ?string} the method, the reference and the note, cleaned and checked
     *
     * @throws InvalidSettlementException
     */
    private function cleaned(string $method, ?string $reference, ?string $note): array
    {
        $method = trim($method);
        $reference = null === $reference || '' === trim($reference) ? null : trim($reference);
        $note = null === $note ? null : trim(strip_tags($note));
        $note = '' === $note ? null : $note;

        if ('' === $method) {
            throw InvalidSettlementException::missing('method');
        }

        if (mb_strlen($method) > self::METHOD_LENGTH) {
            throw InvalidSettlementException::tooLong('method', self::METHOD_LENGTH);
        }

        if (null !== $reference && mb_strlen($reference) > self::REFERENCE_LENGTH) {
            throw InvalidSettlementException::tooLong('reference', self::REFERENCE_LENGTH);
        }

        return [$method, $reference, $note];
    }

    /**
     * @throws InvalidSettlementException
     */
    private function cleanedReason(string $reason): string
    {
        $reason = trim(strip_tags($reason));

        if ('' === $reason) {
            throw InvalidSettlementException::missing('cancellation reason');
        }

        if (mb_strlen($reason) > self::REASON_LENGTH) {
            throw InvalidSettlementException::tooLong('cancellation reason', self::REASON_LENGTH);
        }

        return $reason;
    }

    private function enter(
        Order $order,
        string $amount,
        \DateTimeInterface $paidAt,
        string $method,
        ?string $reference,
        ?string $note,
        Admin $admin,
        ?int $replacesSettlementId,
        ConnectionInterface $connection,
    ): OrderSettlement {
        $settlement = (new OrderSettlement())
            ->setOrderId((int) $order->getId())
            ->setAmount(CreditAmount::normalize($amount))
            ->setCurrencyId((int) $order->getCurrencyId())
            ->setPaidAt($paidAt)
            ->setMethod($method)
            ->setReference($reference)
            ->setNote($note)
            ->setAdminId($admin->getId())
            ->setAdminLogin((string) $admin->getLogin())
            ->setReplacesSettlementId($replacesSettlementId);
        $settlement->save($connection);

        return $settlement;
    }

    /**
     * A balance may hold a fraction of the smallest coin (an old order, an old settlement): the amount
     * a screen shows for it, rounded, settles the whole of it.
     *
     * @throws InvalidSettlementException
     */
    private function amountToSettle(string $amount, string $balance, Order $order): string
    {
        $currencyCode = (string) $order->getCurrency()->getCode();
        $decimals = CurrencyMinorUnit::decimalsOf($currencyCode);

        if (0 === CreditAmount::compare($amount, $balance) || 0 === CreditAmount::compare($amount, CreditAmount::round($balance, $decimals))) {
            return $balance;
        }

        if (CreditAmount::compare($amount, $balance) > 0) {
            throw InvalidSettlementException::amountExceedsTheBalance(CreditAmount::normalize($amount), $balance, (int) $order->getId());
        }

        if (!CurrencyMinorUnit::fits($amount, $currencyCode)) {
            throw InvalidSettlementException::amountIsTooPrecise($amount, $currencyCode, $decimals);
        }

        return $amount;
    }

    private function payOrderWhenSettled(Order $order, string $amount, string $balance): void
    {
        if (0 === CreditAmount::compare($amount, $balance) && $this->isNotPaid($order)) {
            $this->dispatcher->dispatch(
                (new OrderEvent($order))->setStatus((int) OrderStatusQuery::getPaidStatus()->getId()),
                TheliaEvents::ORDER_UPDATE_STATUS,
            );
        }
    }

    private function assertOrderIsOpen(Order $order, int $statusId): void
    {
        $closed = [...OrderStatusQuery::getCanceledStatusIdList(), ...OrderStatusQuery::getRefundedStatusIdList()];

        if (\in_array($statusId, $closed, true)) {
            throw InvalidSettlementException::orderIsClosed((int) $order->getId());
        }
    }

    private function isNotPaid(Order $order): bool
    {
        return $order->getOrderStatus()->hasStatusHelper(OrderStatus::CODE_NOT_PAID);
    }
}
