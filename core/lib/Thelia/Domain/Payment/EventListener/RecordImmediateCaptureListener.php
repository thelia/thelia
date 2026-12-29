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
 * says so or a settlement brings the balance to zero on an order already shipped.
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
        $order = OrderQuery::create()->findPk($event->getSettlement()->getOrderId());

        if (null !== $order) {
            $this->recordTheFirstCaptureOf($order);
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
                $this->isOnAccount($order) ? $this->amountPaidOnAccount($order) : ($this->partSettlement->balanceOf($order) ?? $order->getTotalAmount()),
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
     * Read from what the order costs now: it may have been edited since its placement wrote the part
     * left on account.
     */
    private function amountPaidOnAccount(Order $order): string
    {
        $amount = PaymentAmount::subtract($this->outstandingCalculator->totalOfOrder((int) $order->getId()), $this->partSettlement->amountOfSettledInstantParts($order));

        return PaymentAmount::isPositive($amount) ? $amount : '0.000000';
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
