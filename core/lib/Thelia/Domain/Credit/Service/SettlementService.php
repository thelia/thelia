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

use Propel\Runtime\Propel;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Credit\Event\SettlementEvent;
use Thelia\Domain\Credit\Exception\InvalidSettlementException;
use Thelia\Model\Admin;
use Thelia\Model\Map\OrderSettlementTableMap;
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
 * when and why; to change one, cancel it and record another, so that the trace is complete. The
 * outstanding reads the settlements that were not cancelled.
 *
 * The order row is held for the whole operation, so that two settlements recorded at the same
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

        $connection = Propel::getConnection(OrderSettlementTableMap::DATABASE_NAME);
        $connection->beginTransaction();

        try {
            $statusId = OrderQuery::create()->lockStatusIdForUpdate($orderId, $connection)
                ?? throw InvalidSettlementException::unknownOrder($orderId);
            $stored = OrderQuery::create()->filterById($orderId)->findOne()
                ?? throw InvalidSettlementException::unknownOrder($orderId);

            $this->assertOrderIsOpen($stored, $statusId);

            $balance = $this->outstandingCalculator->balanceOfOrder($orderId, $connection);

            if (CreditAmount::compare($amount, $balance) > 0) {
                throw InvalidSettlementException::amountExceedsTheBalance(CreditAmount::normalize($amount), $balance, $orderId);
            }

            $settlement = (new OrderSettlement())
                ->setOrderId($orderId)
                ->setAmount(CreditAmount::normalize($amount))
                ->setCurrencyId((int) $stored->getCurrencyId())
                ->setPaidAt($paidAt)
                ->setMethod($method)
                ->setReference($reference)
                ->setNote($note)
                ->setAdminId($admin->getId())
                ->setAdminLogin((string) $admin->getLogin());
            $settlement->save($connection);

            if (0 === CreditAmount::compare($amount, $balance) && $this->isNotPaid($stored)) {
                $this->dispatcher->dispatch(
                    (new OrderEvent($stored))->setStatus((int) OrderStatusQuery::getPaidStatus()->getId()),
                    TheliaEvents::ORDER_UPDATE_STATUS,
                );
            }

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
        $reason = trim(strip_tags($reason));

        if ('' === $reason) {
            throw InvalidSettlementException::missing('cancellation reason');
        }

        if (mb_strlen($reason) > self::REASON_LENGTH) {
            throw InvalidSettlementException::tooLong('cancellation reason', self::REASON_LENGTH);
        }

        $connection = Propel::getConnection(OrderSettlementTableMap::DATABASE_NAME);
        $connection->beginTransaction();

        try {
            $orderId = OrderSettlementQuery::create()->filterById($settlementId)->select(['OrderId'])->findOne()
                ?? throw InvalidSettlementException::unknownSettlement($settlementId);

            OrderQuery::create()->lockStatusIdForUpdate((int) $orderId, $connection);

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

            $customerId = (int) OrderQuery::create()->filterById((int) $orderId)->select(['CustomerId'])->findOne($connection);

            $connection->commit();
        } catch (\Throwable $throwable) {
            $connection->rollBack();

            throw $throwable;
        }

        $this->outstandingCalculator->forget($customerId);
        $this->dispatcher->dispatch(new SettlementEvent($stored), TheliaEvents::CREDIT_SETTLEMENT_CANCEL);

        return $stored;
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
