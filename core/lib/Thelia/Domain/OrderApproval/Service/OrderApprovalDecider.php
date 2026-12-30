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

namespace Thelia\Domain\OrderApproval\Service;

use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;
use Psr\Clock\ClockInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\OrderApproval\Event\OrderApprovalRequestEvent;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalAlreadyDecidedException;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalDecisionRefusedException;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalExpiredException;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalInProgressException;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalLinesUnavailableException;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalNotFoundException;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalReasonRequiredException;
use Thelia\Domain\OrderApproval\OrderApprovalActor;
use Thelia\Domain\OrderApproval\OrderApprovalEventAction;
use Thelia\Domain\OrderApproval\OrderApprovalStatus;
use Thelia\Log\Tlog;
use Thelia\Model\Cart;
use Thelia\Model\Map\OrderApprovalRequestTableMap;
use Thelia\Model\OrderApprovalRequest;
use Thelia\Model\OrderApprovalRequestQuery;

/**
 * Every change of the state of a request: the decision of an approver or of an administrator in
 * their place, the expiry, the closing by the shop, the extension of the delay.
 *
 * Each change holds the lock of the request (`thelia.order_approval.<id>`) and is written by a
 * conditional update that only moves a request still in the state it was read in: two decisions at
 * the same moment, on one server or on two, give one decision and one refusal, never two. A
 * pending request past its delay is expired the moment a decision meets it, whether or not the
 * expiry command has run.
 */
final readonly class OrderApprovalDecider
{
    private const float LOCK_TTL_SECONDS = 30.0;

    public function __construct(
        private LockFactory $lockFactory,
        private OrderApprovalAccess $access,
        private OrderApprovalExpiry $expiry,
        private OrderApprovalLineInspector $lineInspector,
        private OrderApprovalHistory $history,
        private OrderApprovalNotifier $notifier,
        private EventDispatcherInterface $dispatcher,
        private ClockInterface $clock,
        private OrderApprovalPlacement $placement,
    ) {
    }

    /**
     * Accepts a pending request. Refused when a line can no longer be ordered: the lines at fault are
     * named. The buyer is mailed the link that rebuilds the cart.
     *
     * @throws OrderApprovalNotFoundException         a customer who may not see the request
     * @throws OrderApprovalDecisionRefusedException  a customer who sees it but may not decide
     * @throws OrderApprovalAlreadyDecidedException
     * @throws OrderApprovalExpiredException
     * @throws OrderApprovalLinesUnavailableException
     * @throws OrderApprovalInProgressException       another decision is being taken on it
     */
    public function accept(int $requestId, OrderApprovalActor $actor, ?string $comment = null): OrderApprovalRequest
    {
        return $this->decide($requestId, $actor, OrderApprovalStatus::Accepted, OrderApprovalText::clean($comment));
    }

    /**
     * Rejects a pending request, with the reason the buyer reads. Markup is removed from the reason.
     *
     * @throws OrderApprovalReasonRequiredException
     * @throws OrderApprovalNotFoundException
     * @throws OrderApprovalDecisionRefusedException
     * @throws OrderApprovalAlreadyDecidedException
     * @throws OrderApprovalExpiredException
     * @throws OrderApprovalInProgressException
     */
    public function reject(int $requestId, OrderApprovalActor $actor, string $reason): OrderApprovalRequest
    {
        $reason = OrderApprovalText::clean($reason) ?? throw new OrderApprovalReasonRequiredException();

        return $this->decide($requestId, $actor, OrderApprovalStatus::Rejected, $reason);
    }

    /**
     * Closes a request that no longer has a purpose: a pending one, or an accepted one not ordered
     * yet. The cart rebuilt from it, if any, loses its frozen prices. The buyer is mailed unless
     * $notify is false (a buyer who left the company).
     *
     * @throws OrderApprovalReasonRequiredException
     * @throws OrderApprovalAlreadyDecidedException
     * @throws OrderApprovalInProgressException
     * @throws OrderApprovalNotFoundException
     */
    public function cancel(int $requestId, OrderApprovalActor $actor, string $reason, bool $notify = true): OrderApprovalRequest
    {
        $reason = OrderApprovalText::clean($reason) ?? throw new OrderApprovalReasonRequiredException();

        return $this->locked($requestId, function (OrderApprovalRequest $request) use ($actor, $reason, $notify): OrderApprovalRequest {
            $this->write($request, OrderApprovalStatus::Cancelled, $actor, $reason, [OrderApprovalStatus::Pending, OrderApprovalStatus::Accepted], false);

            if ($notify) {
                $this->notifier->decisionToRequester($request);
            }

            return $request;
        });
    }

    /**
     * Writes the expiry of a pending request past its delay; does nothing to any other.
     *
     * @return bool whether this call expired it
     *
     * @throws OrderApprovalInProgressException
     * @throws OrderApprovalNotFoundException
     */
    public function expire(int $requestId): bool
    {
        return $this->locked($requestId, fn (OrderApprovalRequest $request): bool => $this->expireIfDue($request));
    }

    /**
     * Gives a pending request a new expiry, later than now. The approvers are reminded again before it.
     *
     * @throws OrderApprovalAlreadyDecidedException
     * @throws OrderApprovalInProgressException
     * @throws OrderApprovalNotFoundException
     */
    public function extend(int $requestId, \DateTimeImmutable $expiresAt, OrderApprovalActor $actor): OrderApprovalRequest
    {
        if ($expiresAt <= $this->clock->now()) {
            throw new \InvalidArgumentException('The new expiry of an approval request is later than now.');
        }

        return $this->locked($requestId, function (OrderApprovalRequest $request) use ($expiresAt, $actor): OrderApprovalRequest {
            $connection = $this->connection();
            $connection->beginTransaction();

            try {
                $statement = $connection->prepare(
                    'UPDATE order_approval_request SET expires_at = :expires_at, reminded_at = NULL, updated_at = :now WHERE id = :id AND status = :pending',
                );
                $statement->bindValue(':expires_at', $expiresAt->format('Y-m-d H:i:s'));
                $statement->bindValue(':now', $this->clock->now()->format('Y-m-d H:i:s'));
                $statement->bindValue(':id', (int) $request->getId(), \PDO::PARAM_INT);
                $statement->bindValue(':pending', OrderApprovalStatus::Pending->value);
                $statement->execute();

                if (1 !== $statement->rowCount()) {
                    throw new OrderApprovalAlreadyDecidedException(OrderApprovalStatus::from((string) $request->getStatus()));
                }

                $this->history->record((int) $request->getId(), OrderApprovalEventAction::Extended, $actor, $expiresAt->format(\DATE_ATOM), $connection);
                $connection->commit();
            } catch (\Throwable $throwable) {
                $connection->rollBack();

                throw $throwable;
            }

            $request->reload();

            return $request;
        });
    }

    private function decide(int $requestId, OrderApprovalActor $actor, OrderApprovalStatus $decision, ?string $reason): OrderApprovalRequest
    {
        return $this->locked($requestId, function (OrderApprovalRequest $request) use ($actor, $decision, $reason): OrderApprovalRequest {
            if ($actor->isCustomer()) {
                $this->access->assertMayDecide((int) $actor->customerId, $request);
            }

            if ($this->expireIfDue($request)) {
                throw new OrderApprovalExpiredException();
            }

            if (OrderApprovalStatus::Pending->value !== $request->getStatus()) {
                throw new OrderApprovalAlreadyDecidedException(OrderApprovalStatus::from((string) $request->getStatus()));
            }

            if (OrderApprovalStatus::Accepted === $decision) {
                $unavailable = array_values(array_filter($this->lineInspector->linesOf($request), static fn ($line): bool => !$line->isAvailable()));

                if ([] !== $unavailable) {
                    throw new OrderApprovalLinesUnavailableException($unavailable);
                }
            }

            $this->write($request, $decision, $actor, $reason, [OrderApprovalStatus::Pending], true);
            $this->notifier->decisionToRequester($request);

            return $request;
        });
    }

    private function expireIfDue(OrderApprovalRequest $request): bool
    {
        if (OrderApprovalStatus::Pending->value !== $request->getStatus() || !$this->expiry->isPastItsDelay($request)) {
            return false;
        }

        try {
            $this->write($request, OrderApprovalStatus::Expired, OrderApprovalActor::system(), null, [OrderApprovalStatus::Pending], true);
        } catch (OrderApprovalAlreadyDecidedException) {
            return OrderApprovalStatus::Expired->value === $request->getStatus();
        }

        $this->notifier->decisionToRequester($request);

        return true;
    }

    /**
     * The conditional update and its line of history, in one transaction, then the event.
     *
     * @param list<OrderApprovalStatus> $from        the states the request may be moved from
     * @param bool                      $pendingOnly an accepted request already ordered is never moved
     *
     * @throws OrderApprovalAlreadyDecidedException when the request is no longer in one of them
     */
    private function write(OrderApprovalRequest $request, OrderApprovalStatus $to, OrderApprovalActor $actor, ?string $reason, array $from, bool $pendingOnly): void
    {
        $connection = $this->connection();
        $now = $this->clock->now()->format('Y-m-d H:i:s');
        $requestId = (int) $request->getId();
        $releasedCarts = [];
        $placeholders = [];
        $parameters = [];

        foreach ($from as $index => $status) {
            $placeholders[] = ':from_'.$index;
            $parameters[':from_'.$index] = $status->value;
        }

        $connection->beginTransaction();

        try {
            $statement = $connection->prepare(
                'UPDATE order_approval_request
                SET status = :to, decided_at = :now, decided_by_customer_id = :customer_id, decided_by_admin_id = :admin_id,
                    decision_reason = :reason, updated_at = :now
                WHERE id = :id AND order_id IS NULL AND status IN ('.implode(', ', $placeholders).')',
            );
            $statement->bindValue(':to', $to->value);
            $statement->bindValue(':now', $now);
            $statement->bindValue(':customer_id', $actor->isCustomer() ? $actor->customerId : null, $actor->isCustomer() ? \PDO::PARAM_INT : \PDO::PARAM_NULL);
            $statement->bindValue(':admin_id', $actor->isAdmin() ? $actor->adminId : null, $actor->isAdmin() ? \PDO::PARAM_INT : \PDO::PARAM_NULL);
            $statement->bindValue(':reason', $reason, null === $reason ? \PDO::PARAM_NULL : \PDO::PARAM_STR);
            $statement->bindValue(':id', $requestId, \PDO::PARAM_INT);

            foreach ($parameters as $name => $value) {
                $statement->bindValue($name, $value);
            }

            $statement->execute();

            if (1 !== $statement->rowCount()) {
                $request->reload(false, $connection);

                throw new OrderApprovalAlreadyDecidedException(OrderApprovalStatus::from((string) $request->getStatus()));
            }

            if (!$pendingOnly) {
                // A cart rebuilt from an accepted request no longer stands for it.
                $releasedCarts = $this->placement->releaseCartsOf($requestId, $connection);
            }

            $this->history->record($requestId, self::actionOf($to), $actor, $reason, $connection);
            $connection->commit();
        } catch (\Throwable $throwable) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }

            throw $throwable;
        }

        $request->reload();
        $this->priceAtTodaysPrices($releasedCarts, $requestId);

        $this->dispatcher->dispatch(
            new OrderApprovalRequestEvent($request, self::actionOf($to), $actor),
            \in_array($to, [OrderApprovalStatus::Accepted, OrderApprovalStatus::Rejected], true) ? TheliaEvents::ORDER_APPROVAL_DECIDE : TheliaEvents::ORDER_APPROVAL_CLOSE,
        );
    }

    /**
     * Once the request is closed for good: a price that cannot be worked out does not keep it open.
     *
     * @param list<Cart> $carts
     */
    private function priceAtTodaysPrices(array $carts, int $requestId): void
    {
        foreach ($carts as $cart) {
            try {
                $this->placement->priceAtTodaysPrices($cart);
            } catch (\Throwable $throwable) {
                Tlog::getInstance()->error(\sprintf('The cart %d of the closed approval request %d could not be priced again: %s', (int) $cart->getId(), $requestId, $throwable->getMessage()));
            }
        }
    }

    /**
     * @template T
     *
     * @param \Closure(OrderApprovalRequest): T $change
     *
     * @return T
     */
    private function locked(int $requestId, \Closure $change): mixed
    {
        $lock = $this->lockFactory->createLock('thelia.order_approval.'.$requestId, self::LOCK_TTL_SECONDS);

        if (!$lock->acquire()) {
            throw new OrderApprovalInProgressException();
        }

        try {
            $request = OrderApprovalRequestQuery::create()->findPk($requestId) ?? throw new OrderApprovalNotFoundException();
            // Read again from the database, not from the pool of the process: another request may have
            // moved it since this process last read it.
            $request->reload();

            return $change($request);
        } finally {
            $lock->release();
        }
    }

    private static function actionOf(OrderApprovalStatus $status): OrderApprovalEventAction
    {
        return match ($status) {
            OrderApprovalStatus::Accepted => OrderApprovalEventAction::Accepted,
            OrderApprovalStatus::Rejected => OrderApprovalEventAction::Rejected,
            OrderApprovalStatus::Expired => OrderApprovalEventAction::Expired,
            OrderApprovalStatus::Cancelled, OrderApprovalStatus::Pending => OrderApprovalEventAction::Cancelled,
        };
    }

    private function connection(): ConnectionInterface
    {
        return Propel::getWriteConnection(OrderApprovalRequestTableMap::DATABASE_NAME);
    }
}
