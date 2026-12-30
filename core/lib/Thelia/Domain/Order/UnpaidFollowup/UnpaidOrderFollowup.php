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

namespace Thelia\Domain\Order\UnpaidFollowup;

use Propel\Runtime\ActiveQuery\Criteria;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Order\Enum\OrderHistoryEventType;
use Thelia\Domain\Order\Service\OrderHistoryRecorder;
use Thelia\Log\Tlog;
use Thelia\Mailer\Exception\EmailNotSentException;
use Thelia\Mailer\MailerFactory;
use Thelia\Model\Map\OrderTableMap;
use Thelia\Model\Order;
use Thelia\Model\OrderHistoryQuery;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderSettlementQuery;
use Thelia\Model\OrderStatus;
use Thelia\Model\OrderStatusQuery;
use Thelia\Model\SubscriptionOrderQuery;

/**
 * Applies the follow-up schedule to the unpaid orders: reminds their customer, then cancels
 * them if the merchant asked for it.
 *
 * An order is unpaid when its status stands for `not_paid`, custom equivalents included. One
 * paid on account, or partly settled, is not late: its customer owes it under their terms, and
 * the due payments follow it. Nor is the order of a subscription installment, which the billing
 * of the subscription follows.
 * Each step applied is written in the order history (`unpaid_followup`, with the delay of
 * the step), and that line is what keeps a step from being applied twice, however often the
 * follow-up runs. A reminder is written only once the e-mail has left, so one that failed is
 * tried again on the next run.
 *
 * The logic of a step lives here, callable on its own, so that a message handler can take
 * over from the command the day the work goes through a queue.
 */
final readonly class UnpaidOrderFollowup
{
    private const int CANDIDATES_PER_READ = 500;

    public function __construct(
        private UnpaidFollowupSettings $settings,
        private UnpaidOrderPaymentLinkGenerator $paymentLinkGenerator,
        private OrderHistoryRecorder $orderHistoryRecorder,
        private MailerFactory $mailer,
        private EventDispatcherInterface $dispatcher,
    ) {
    }

    /**
     * The orders that are due a step now, oldest id first, at most $limit of them, after the
     * order $afterOrderId.
     *
     * @return list<DueUnpaidFollowup>
     */
    public function dueFollowups(\DateTimeImmutable $now, int $limit, int $afterOrderId = 0): array
    {
        $schedule = $this->settings->schedule();
        $notPaidStatusIds = $this->notPaidStatusIds();
        $firstDelay = $schedule->firstDelayHours();

        if (null === $firstDelay || [] === $notPaidStatusIds || $limit <= 0) {
            return [];
        }

        $excludedModuleIds = $this->settings->excludedPaymentModuleIds();
        $due = [];
        $afterId = $afterOrderId;

        // Read in slices: the orders already followed up to their last step stay unpaid and
        // keep matching, and they must not hide the ones further down that are due.
        do {
            $candidates = $this->candidates($now->modify(\sprintf('-%d hours', $firstDelay)), $notPaidStatusIds, $excludedModuleIds, $afterId);
            $lastApplied = $this->lastAppliedDelays(array_keys($candidates));

            foreach ($candidates as $orderId => $createdAt) {
                $afterId = $orderId;
                $step = $schedule->stepDue($this->ageInHours($createdAt, $now), $lastApplied[$orderId] ?? null);

                // An order whose payment is secured keeps matching for as long as it waits: it takes
                // no place in the limit.
                if (null !== $step && null !== $this->orderToFollowUp($orderId, $step)) {
                    $due[] = new DueUnpaidFollowup($orderId, $step);
                }

                if (\count($due) >= $limit) {
                    return $due;
                }
            }
        } while (\count($candidates) === self::CANDIDATES_PER_READ);

        return $due;
    }

    /**
     * Applies one step to one order, read again first: an order paid or cancelled since it
     * was found due is left alone.
     */
    public function apply(DueUnpaidFollowup $followup): UnpaidFollowupOutcome
    {
        $order = $this->orderToFollowUp($followup->orderId, $followup->step);

        if (null === $order || $this->wasApplied($followup)) {
            return UnpaidFollowupOutcome::SKIPPED;
        }

        return $followup->step->isCancellation()
            ? $this->cancel($order, $followup->step)
            : $this->remind($order, $followup->step);
    }

    private function remind(Order $order, UnpaidFollowupStep $step): UnpaidFollowupOutcome
    {
        if (!$this->paymentLinkGenerator->isShopAddressKnown()) {
            Tlog::getInstance()->error(\sprintf('The reminder of the unpaid order %s was not sent, its links would lead nowhere: set the address of the shop (url_site).', $order->getRef()));

            return UnpaidFollowupOutcome::FAILED;
        }

        try {
            $this->mailer->sendEmailToCustomerOrFail((string) $step->messageCode, $order->getCustomer(), [
                'order_id' => (int) $order->getId(),
                'order_ref' => $order->getRef(),
                'payment_url' => $this->paymentLinkGenerator->generate($order),
                'followup_delay_hours' => $step->delayHours,
            ]);
        } catch (EmailNotSentException) {
            // Logged where it was raised; nothing is written, so the next run tries again.
            return UnpaidFollowupOutcome::FAILED;
        }

        $this->record($order, $step);

        return UnpaidFollowupOutcome::REMINDED;
    }

    private function cancel(Order $order, UnpaidFollowupStep $step): UnpaidFollowupOutcome
    {
        $unpaidStatusId = (int) $order->getStatusId();
        $cancelledStatus = OrderStatusQuery::create()->findOneByCode(OrderStatus::CODE_CANCELED);

        if (null === $cancelledStatus) {
            return UnpaidFollowupOutcome::FAILED;
        }

        try {
            // Through the status flow, like a cancellation made by hand: the stock and the
            // coupons are given back by its listeners. A refused transition, or a listener
            // that throws, undoes the change of this order only: the run goes on. The status
            // is the one the order was read with: a payment confirmed since wins, and the
            // cancellation is dropped.
            $this->dispatcher->dispatch(
                (new OrderEvent($order))->setStatus((int) $cancelledStatus->getId())->expectStatus($unpaidStatusId),
                TheliaEvents::ORDER_UPDATE_STATUS,
            );
        } catch (\Throwable $exception) {
            Tlog::getInstance()->error(\sprintf('The unpaid order %s could not be cancelled: %s', $order->getRef(), $exception->getMessage()));

            return UnpaidFollowupOutcome::FAILED;
        }

        $order->reload();

        if (!$order->getOrderStatus()->hasStatusHelper(OrderStatus::CODE_CANCELED)) {
            return $unpaidStatusId === (int) $order->getStatusId() ? UnpaidFollowupOutcome::FAILED : UnpaidFollowupOutcome::SKIPPED;
        }

        $this->record($order, $step);

        return UnpaidFollowupOutcome::CANCELLED;
    }

    private function record(Order $order, UnpaidFollowupStep $step): void
    {
        $this->orderHistoryRecorder->record(
            (int) $order->getId(),
            OrderHistoryEventType::UNPAID_FOLLOWUP->value,
            array_filter([
                'step' => $step->kind->value,
                'delay_hours' => $step->delayHours,
                'message_code' => $step->messageCode,
            ], static fn (mixed $value): bool => null !== $value),
        );
    }

    /**
     * The order as the database holds it now, when it is still one to follow up.
     */
    private function orderToFollowUp(int $orderId, UnpaidFollowupStep $step): ?Order
    {
        // Read again, never taken from the pool: it may have been paid since it was loaded.
        OrderTableMap::clearInstancePool();
        $order = OrderQuery::create()->findPk($orderId);

        if (null === $order || !$this->isUnpaid($order)) {
            return null;
        }

        // Nothing to ask a customer who paid the same cart with another order; this one is still
        // cancelled when its time comes.
        return !$step->isCancellation() && $this->isItsCartPaidByAnotherOrder($order) ? null : $order;
    }

    private function isItsCartPaidByAnotherOrder(Order $order): bool
    {
        if (null === $order->getCartId()) {
            return false;
        }

        $otherOrders = OrderQuery::create()
            ->filterByCartId($order->getCartId())
            ->filterById($order->getId(), Criteria::NOT_EQUAL)
            ->find();

        foreach ($otherOrders as $otherOrder) {
            if ($otherOrder->isPaymentSecured()) {
                return true;
            }
        }

        return false;
    }

    /**
     * An order whose payment is authorized, or whose authorization awaits its answer, has
     * nothing left for its customer to pay, whatever its status says. The order of a subscription
     * installment is charged again, or cancelled, by the billing of the subscription.
     */
    private function isUnpaid(Order $order): bool
    {
        return $order->getOrderStatus()->hasStatusHelper(OrderStatus::CODE_NOT_PAID)
            && 1 !== (int) $order->getOutstanding()
            && !OrderSettlementQuery::create()->filterByOrderId($order->getId())->filterByCancelledAt(null, Criteria::ISNULL)->exists()
            && !SubscriptionOrderQuery::create()->filterByOrderId($order->getId())->exists()
            && !$order->isPaymentSecured();
    }

    private function wasApplied(DueUnpaidFollowup $followup): bool
    {
        $lastApplied = $this->lastAppliedDelays([$followup->orderId])[$followup->orderId] ?? null;

        return null !== $lastApplied && $lastApplied >= $followup->step->delayHours;
    }

    /**
     * @param list<int> $notPaidStatusIds
     * @param list<int> $excludedModuleIds
     *
     * @return array<int, string> creation date by order id
     */
    private function candidates(\DateTimeImmutable $createdBefore, array $notPaidStatusIds, array $excludedModuleIds, int $afterId): array
    {
        $query = OrderQuery::create()
            ->filterByStatusId($notPaidStatusIds, Criteria::IN)
            ->filterByOutstanding(0)
            ->filterByCreatedAt($createdBefore, Criteria::LESS_EQUAL)
            ->filterById($afterId, Criteria::GREATER_THAN);

        if ([] !== $excludedModuleIds) {
            $query->filterByPaymentModuleId($excludedModuleIds, Criteria::NOT_IN);
        }

        /** @var list<array{Id: int|string, CreatedAt: string}> $rows */
        $rows = $query
            ->orderById()
            ->limit(self::CANDIDATES_PER_READ)
            ->select(['Id', 'CreatedAt'])
            ->find()
            ->getData();

        $candidates = [];

        foreach ($rows as $row) {
            $candidates[(int) $row['Id']] = $row['CreatedAt'];
        }

        return $candidates;
    }

    /**
     * The delay of the last step applied to each order, in one read.
     *
     * @param list<int> $orderIds
     *
     * @return array<int, int>
     */
    private function lastAppliedDelays(array $orderIds): array
    {
        if ([] === $orderIds) {
            return [];
        }

        /** @var list<array{OrderId: int|string, Payload: ?string}> $rows */
        $rows = OrderHistoryQuery::create()
            ->filterByOrderId($orderIds, Criteria::IN)
            ->filterByEventType(OrderHistoryEventType::UNPAID_FOLLOWUP->value)
            ->select(['OrderId', 'Payload'])
            ->find()
            ->getData();

        $delays = [];

        foreach ($rows as $row) {
            $payload = json_decode((string) $row['Payload'], true);
            $delay = \is_array($payload) && \is_int($payload['delay_hours'] ?? null) ? $payload['delay_hours'] : null;
            $orderId = (int) $row['OrderId'];

            if (null !== $delay && $delay > ($delays[$orderId] ?? 0)) {
                $delays[$orderId] = $delay;
            }
        }

        return $delays;
    }

    /**
     * @return list<int> the statuses that stand for an unpaid order, custom equivalents included,
     *                   but for the hold of an authorized payment, which waits for its capture
     */
    private function notPaidStatusIds(): array
    {
        $ids = [];

        foreach (OrderStatusQuery::create()->find() as $status) {
            if (OrderStatus::CODE_AWAITING_CAPTURE !== $status->getCode() && $status->hasStatusHelper(OrderStatus::CODE_NOT_PAID)) {
                $ids[] = (int) $status->getId();
            }
        }

        return $ids;
    }

    private function ageInHours(string $createdAt, \DateTimeImmutable $now): int
    {
        return intdiv($now->getTimestamp() - (new \DateTimeImmutable($createdAt))->getTimestamp(), 3600);
    }
}
