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

namespace Thelia\Domain\Payment\EventListener;

use Propel\Runtime\ActiveQuery\Criteria;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Thelia\Core\Event\Order\OrderEditEvent;
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Credit\Event\SettlementEvent;
use Thelia\Domain\Credit\Service\CreditAmount;
use Thelia\Domain\Credit\Service\OutstandingCalculator;
use Thelia\Domain\Payment\Enum\PaymentTransactionType;
use Thelia\Domain\Payment\Service\OrderPaymentPartSettlement;
use Thelia\Domain\Payment\Service\PaymentAmount;
use Thelia\Domain\Payment\Service\PaymentModuleLocator;
use Thelia\Domain\Payment\Service\PaymentTransactionRecorder;
use Thelia\Exception\TheliaProcessException;
use Thelia\Log\Tlog;
use Thelia\Model\Order;
use Thelia\Model\OrderPaymentTransactionQuery;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderSettlement;
use Thelia\Model\OrderSettlementQuery;
use Thelia\Model\OrderStatus;
use Thelia\Model\OrderStatusQuery;
use Thelia\Module\PaymentModuleWithCaptureInterface;

/**
 * Gives the orders of a payment module that keeps no journal their capture line, and
 * their refund line.
 *
 * A module that takes the price at once tells the core nothing but "paid", through
 * the order status. The first time an order reaches a paid status, a succeeded capture
 * of what the module charged is written (the total, less the parts instant means paid),
 * carrying the transaction reference the module saved on the order, so that Cheque, FreeOrder
 * and every published module show one movement without a line of code. Nothing is written for
 * a module that authorizes first and captures later, nor when the journal already holds an
 * authorization or a capture: whatever wrote them told the story, and an open authorization
 * was not taken by marking the order paid.
 *
 * An order on account is the exception: it ships, and so reaches a paid status, long before its
 * customer pays. Its capture is written once nothing is left to settle on it, whether its status
 * says so or a settlement brings the balance to zero on an order already shipped, and holds what
 * was settled, which an order edited since may exceed or not reach. From then on the journal follows
 * the settlements: one more is one more capture, one cancelled or lowered takes its amount off.
 *
 * Priority 4: after Thelia\Action\Order::updateStatus (128) has saved the status, and
 * after every core listener of the paid status — history and invoice numbering (64),
 * coupons (10), status actions (5) — so that nothing here can cut them off. A failure is
 * logged and the status change goes on: the status is already committed, and a provider
 * notification answered with an error would be retried on an order already paid.
 *
 * The first time such an order reaches a refunded status, what the journal still counts as
 * taken is written given back: the module returned it on its own, and a journal that kept
 * it as taken would hold the order as paid for, against its status, once the back office
 * turns it unpaid again.
 */
final readonly class RecordImmediateCaptureListener
{
    public function __construct(
        private PaymentTransactionRecorder $recorder,
        private PaymentModuleLocator $moduleLocator,
        private OrderPaymentPartSettlement $partSettlement,
        private OutstandingCalculator $outstandingCalculator,
    ) {
    }

    #[AsEventListener(event: TheliaEvents::ORDER_UPDATE_STATUS, priority: 4)]
    public function onOrderStatusUpdate(OrderEvent $event): void
    {
        $order = $event->getOrder();

        if (!$order->isPaid(false)) {
            return;
        }

        // Paid to processing, processing to sent: the order was paid already, and the
        // capture written then.
        if ($this->wasAlreadyPaid($event)) {
            return;
        }

        $this->recordTheCaptureOf($order, $event->getSourceModuleCode());
    }

    #[AsEventListener(event: TheliaEvents::CREDIT_SETTLEMENT_RECORD)]
    public function onSettlementRecorded(SettlementEvent $event): void
    {
        $settlement = $event->getSettlement();
        $order = OrderQuery::create()->findPk($settlement->getOrderId());

        if (null === $order) {
            return;
        }

        $this->recordTheFirstCaptureOf($order);

        $replacedId = $settlement->getReplacesSettlementId();
        $replaced = null === $replacedId ? null : OrderSettlementQuery::create()->findPk($replacedId);

        $this->followTheSettlement($order, $settlement, PaymentAmount::subtract((string) $settlement->getAmount(), (string) ($replaced?->getAmount() ?? '0')), 'settlement-'.$settlement->getId());
    }

    #[AsEventListener(event: TheliaEvents::CREDIT_SETTLEMENT_CANCEL)]
    public function onSettlementCancelled(SettlementEvent $event): void
    {
        $settlement = $event->getSettlement();

        // Replaced: the settlement that takes its place is announced next, and carries the difference.
        if (OrderSettlementQuery::create()->filterByReplacesSettlementId($settlement->getId())->exists()) {
            return;
        }

        $order = OrderQuery::create()->findPk($settlement->getOrderId());

        if (null !== $order) {
            // Its own reference: a settlement that lowered another one has written a void already.
            $this->followTheSettlement($order, $settlement, PaymentAmount::subtract('0', (string) $settlement->getAmount()), 'settlement-'.$settlement->getId().'-cancelled');
        }
    }

    /**
     * A shop that issues no invoice number may edit an order already paid, down to what was settled on it.
     */
    #[AsEventListener(event: TheliaEvents::ORDER_AFTER_EDIT)]
    public function onOrderEdited(OrderEditEvent $event): void
    {
        $this->recordTheFirstCaptureOf($event->getOrder());
    }

    /**
     * An order already paid gets one capture this way: a settlement corrected after everything was
     * given back brings no new money.
     */
    private function recordTheFirstCaptureOf(Order $order): void
    {
        if (!$this->isOnAccount($order) || !$order->isPaid(false)
            || OrderPaymentTransactionQuery::create()->holdsMovement((int) $order->getId(), [PaymentTransactionType::CAPTURE])) {
            return;
        }

        $this->recordTheCaptureOf($order, null);
    }

    /**
     * @param string $change what the settlement adds to the amount settled on the order, negative when it takes some off
     */
    private function followTheSettlement(Order $order, OrderSettlement $settlement, string $change, string $reference): void
    {
        if (!$this->isOnAccount($order) || $this->moduleCapturesByHand($order)) {
            return;
        }

        try {
            $this->recorder->recordSettlementChange(
                $order,
                $change,
                fn (): string => $this->amountSettledOn($order),
                $reference,
            );
        } catch (\Throwable $throwable) {
            Tlog::getInstance()->error(\sprintf(
                'The settlement %d of order %s could not be written to its payment journal: %s',
                (int) $settlement->getId(),
                (string) $order->getRef(),
                $throwable->getMessage(),
            ));
        }
    }

    private function recordTheCaptureOf(Order $order, ?string $sourceModuleCode): void
    {
        if ($this->moduleCapturesByHand($order)) {
            return;
        }

        try {
            if ($this->isOnAccount($order) && CreditAmount::compare($this->outstandingCalculator->balanceOfOrder((int) $order->getId()), '0') > 0) {
                return;
            }

            $this->recorder->recordImmediateCaptureIfNone(
                $order,
                $this->isOnAccount($order) ? $this->amountSettledOn($order) : ($this->partSettlement->balanceOf($order) ?? $order->getTotalAmount()),
                $order->getTransactionRef(),
                $sourceModuleCode ?? $this->paymentModuleCodeOf($order),
            );
        } catch (\Throwable $throwable) {
            Tlog::getInstance()->error(\sprintf(
                'The capture of order %s, paid, could not be written to its payment journal: %s',
                (string) $order->getRef(),
                $throwable->getMessage(),
            ));
        }
    }

    #[AsEventListener(event: TheliaEvents::ORDER_UPDATE_STATUS, priority: 4)]
    public function onOrderRefunded(OrderEvent $event): void
    {
        $order = $event->getOrder();

        if (!$order->isRefunded(false) || $this->wasAlreadyRefunded($event)) {
            return;
        }

        if ($this->moduleCapturesByHand($order)) {
            return;
        }

        try {
            $this->recorder->recordImmediateRefundIfNone(
                $order,
                $order->getTransactionRef(),
                $event->getSourceModuleCode() ?? $this->paymentModuleCodeOf($order),
            );
        } catch (\Throwable $throwable) {
            Tlog::getInstance()->error(\sprintf(
                'The refund of order %s, refunded, could not be written to its payment journal: %s',
                (string) $order->getRef(),
                $throwable->getMessage(),
            ));
        }
    }

    /**
     * What the customer paid the shop, the instant parts left out: neither what the order costs, which
     * an edit moves, nor the part left on account at its placement.
     */
    private function amountSettledOn(Order $order): string
    {
        $amount = '0.000000';

        foreach (OrderSettlementQuery::create()->filterByOrderId($order->getId())->filterByCancelledAt(null, Criteria::ISNULL)->select('Amount')->find() as $settled) {
            $amount = PaymentAmount::add($amount, (string) $settled);
        }

        return $amount;
    }

    private function isOnAccount(Order $order): bool
    {
        return 1 === (int) $order->getOutstanding();
    }

    private function wasAlreadyPaid(OrderEvent $event): bool
    {
        return $this->previousStatusOf($event)?->isPaid(false) ?? false;
    }

    private function wasAlreadyRefunded(OrderEvent $event): bool
    {
        return $this->previousStatusOf($event)?->isRefunded(false) ?? false;
    }

    private function previousStatusOf(OrderEvent $event): ?OrderStatus
    {
        $previousStatusId = $event->getPreviousStatusId();

        return null === $previousStatusId ? null : OrderStatusQuery::create()->findPk($previousStatusId);
    }

    private function moduleCapturesByHand(Order $order): bool
    {
        try {
            $module = $this->moduleLocator->paymentModuleOf($order);
        } catch (TheliaProcessException) {
            // The module is gone: whoever marks the order paid now is the author of
            // the movement, and the line is still worth writing.
            return false;
        } catch (\Throwable $throwable) {
            Tlog::getInstance()->warning(\sprintf('The payment module of order %s cannot be instantiated: %s', (string) $order->getRef(), $throwable->getMessage()));

            return false;
        }

        return $module instanceof PaymentModuleWithCaptureInterface
            && $this->moduleLocator->forOrder($order, static fn (): bool => $module->supportsDeferredCapture());
    }

    private function paymentModuleCodeOf(Order $order): ?string
    {
        try {
            return $order->getPaymentModuleInstance()->getCode();
        } catch (\Throwable) {
            return $order->getPaymentModuleTitle();
        }
    }
}
