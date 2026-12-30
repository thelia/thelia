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

namespace Thelia\Domain\Payment\Service;

use Thelia\Domain\Catalog\Quantity\QuantityTranslation;
use Thelia\Domain\Payment\DTO\PaymentOperationResult;
use Thelia\Domain\Payment\Enum\PaymentTransactionState;
use Thelia\Domain\Payment\Enum\RefundReason;
use Thelia\Domain\Payment\Exception\DuplicateRefundException;
use Thelia\Domain\Payment\Exception\InvalidPaymentAmountException;
use Thelia\Domain\Payment\Exception\PaymentException;
use Thelia\Domain\Payment\Exception\RefundNotSupportedException;
use Thelia\Exception\TheliaProcessException;
use Thelia\Log\Tlog;
use Thelia\Model\Order;
use Thelia\Model\OrderPaymentTransaction;
use Thelia\Model\OrderPaymentTransactionQuery;
use Thelia\Module\PaymentModuleRefundingInFullInterface;
use Thelia\Module\PaymentModuleWithRefundInterface;
use Thelia\Tools\TerminalText;

/**
 * Gives back all or part of what an order's payment collected: through the module that took
 * it, or recorded by hand when the money left another way (a bank transfer, a cheque).
 *
 * What can be given back is read in the journal — what was captured, less what was refunded
 * or is waiting for the provider's answer — never in the order total, which a partly
 * captured order does not match. The amount is checked and the line written under the lock
 * of the order's journal; the same amount asked again within a minute is refused as a
 * repetition. The provider is called outside the lock, and its answer recorded as for a
 * capture, see ProviderCallRunner.
 *
 * The service never moves the order: once nothing collected is left, the journal does,
 * through the transition graph. ORDER_REFUNDED is sent from the journal, once the money was given back (AnnounceRefundListener).
 */
final readonly class PaymentRefundService
{
    /** The error code a refund recorded by hand carries: no provider was called. */
    public const string ERROR_CODE_OFFLINE = 'offline';

    private const string OFFLINE_DEFAULT_NOTE = 'Refunded outside the payment provider.';

    private const int COMMENT_MAX_LENGTH = 255;

    /**
     * How long, in seconds, the same refund asked again on the same order is taken for a
     * repetition rather than a new refund.
     */
    private const int REPEAT_WINDOW_SECONDS = 60;

    public function __construct(
        private PaymentTransactionRecorder $recorder,
        private PaymentTransactionTotalsReader $totalsReader,
        private ProviderCallRunner $runner,
        private RefundRequestContext $requests,
        private PaymentModuleLocator $moduleLocator,
    ) {
    }

    /**
     * @param float|null $amount what to give back, in the order currency; null gives back everything still refundable
     *
     * @throws PaymentException when the shop or the provider refuses the refund, or the outcome is unknown (PaymentProviderUnreachableException)
     */
    public function refund(Order $order, ?float $amount, RefundReason $reason, ?string $comment = null): OrderPaymentTransaction
    {
        // The whole movement runs with the configuration of the order's sale unit: the call of
        // the module, and what the journal writes and announces before and after it, so that a
        // listener of the journal or of the status reads the same as the module.
        return $this->moduleLocator->forOrder($order, fn (): OrderPaymentTransaction => $this->refundForItsSaleUnit($order, $amount, $reason, $comment));
    }

    private function refundForItsSaleUnit(Order $order, ?float $amount, RefundReason $reason, ?string $comment): OrderPaymentTransaction
    {
        $module = $this->refundModuleOf($order);
        $moduleCode = $module->getCode();
        $comment = self::cleanComment($comment);

        $inFull = $module instanceof PaymentModuleRefundingInFullInterface && $module->refundsOnlyInFull($order);

        return $this->requests->during((int) $order->getId(), $reason, $comment, false, function () use ($order, $amount, $reason, $comment, $module, $moduleCode, $inFull): OrderPaymentTransaction {
            $transaction = $this->runner->keepingTheLine(fn (): OrderPaymentTransaction => $this->recorder->withOrderLock(
                $order,
                fn (): OrderPaymentTransaction => $this->recorder->recordRefund(
                    $order,
                    $this->checkedAmount($order, $amount, $inFull),
                    null,
                    PaymentTransactionState::PENDING,
                    OrderPaymentTransactionQuery::create()->findLatestSucceededCapture((int) $order->getId()),
                    $moduleCode,
                ),
            ));

            return $this->runner->run(
                static fn (): PaymentOperationResult => $module->refund($order, PaymentAmount::toFloat((string) $transaction->getAmount()), $transaction, $reason, $comment),
                $transaction,
                $moduleCode,
            );
        });
    }

    /**
     * Records money given back outside the payment provider. Any order can have one, whatever
     * its module: the line says so, with the merchant's comment.
     */
    public function recordOfflineRefund(Order $order, ?float $amount, RefundReason $reason, ?string $comment = null): OrderPaymentTransaction
    {
        // No module is called, but what the journal announces still reads the order's sale unit.
        return $this->moduleLocator->forOrder($order, fn (): OrderPaymentTransaction => $this->recordOfflineRefundForItsSaleUnit($order, $amount, $reason, $comment));
    }

    private function recordOfflineRefundForItsSaleUnit(Order $order, ?float $amount, RefundReason $reason, ?string $comment): OrderPaymentTransaction
    {
        $comment = self::cleanComment($comment);

        return $this->requests->during((int) $order->getId(), $reason, $comment, true, fn (): OrderPaymentTransaction => $this->runner->keepingTheLine(fn (): OrderPaymentTransaction => $this->recorder->withOrderLock(
            $order,
            fn (): OrderPaymentTransaction => $this->recorder->recordRefund(
                $order,
                $this->checkedAmount($order, $amount),
                // A reference of its own, the journal asking one of every outcome: no provider gave any.
                'offline-'.bin2hex(random_bytes(8)),
                PaymentTransactionState::SUCCEEDED,
                OrderPaymentTransactionQuery::create()->findLatestSucceededCapture((int) $order->getId()),
                null,
                self::ERROR_CODE_OFFLINE,
                $comment ?? self::OFFLINE_DEFAULT_NOTE,
            ),
        )));
    }

    /**
     * Whether the payment of the order, as things stand, can only be given back in full through
     * its module. A module that cannot refund answers no: a refund recorded by hand is free.
     */
    public function refundsOnlyInFull(Order $order): bool
    {
        return $this->moduleLocator->forOrder($order, function () use ($order): bool {
            try {
                $module = $this->refundModuleOf($order);
            } catch (\Throwable) {
                return false;
            }

            return $module instanceof PaymentModuleRefundingInFullInterface && $module->refundsOnlyInFull($order);
        });
    }

    /**
     * Whether the payment module of the order refunds through its provider. A module that
     * cannot even be instantiated answers no, so the order sheet still renders, and the
     * fault is logged.
     */
    public function supportsRefund(Order $order): bool
    {
        try {
            $this->refundModuleOf($order);
        } catch (RefundNotSupportedException) {
            return false;
        } catch (\Throwable $throwable) {
            Tlog::getInstance()->warning(\sprintf('The payment module of order %s cannot be asked whether it refunds: %s', (string) $order->getRef(), $throwable->getMessage()));

            return false;
        }

        return true;
    }

    /**
     * The amount, read under the lock: positive, a whole number of the currency's smallest
     * coin, no more than what is left to give back, and not the one just asked.
     */
    private function checkedAmount(Order $order, ?float $amount, bool $inFull = false): string
    {
        $currencyCode = $order->getCurrency()->getCode();
        $orderRef = (string) $order->getRef();
        $refundable = $this->totalsReader->forOrder((int) $order->getId())->refundable();

        if (!PaymentAmount::isPositive($refundable)) {
            throw new InvalidPaymentAmountException(QuantityTranslation::trans('Order %ref: nothing collected is left to refund.', ['%ref' => $orderRef]));
        }

        $whole = CurrencyMinorUnit::floor($refundable, $currencyCode);

        // The provider gives this payment back in full or not at all, for now.
        if ($inFull && null !== $amount && 0 !== PaymentAmount::compare(PaymentAmount::normalize($amount), $whole)) {
            throw new InvalidPaymentAmountException(QuantityTranslation::trans('Order %ref: its payment can only be given back in full for now, %amount.', ['%ref' => $orderRef, '%amount' => self::money($whole, $currencyCode)]));
        }

        $amount ??= PaymentAmount::toFloat($whole);

        if (!PaymentAmount::isPositive($amount)) {
            throw new InvalidPaymentAmountException(QuantityTranslation::trans('Order %ref: a refund needs a positive amount, %amount given.', ['%ref' => $orderRef, '%amount' => PaymentAmount::forMessage($amount)]));
        }

        if (!CurrencyMinorUnit::fits($amount, $currencyCode)) {
            throw new InvalidPaymentAmountException(QuantityTranslation::trans('Order %ref: %amount is not an amount that can be refunded in %currency.', ['%ref' => $orderRef, '%amount' => PaymentAmount::forMessage($amount), '%currency' => (string) $currencyCode]));
        }

        $normalizedAmount = PaymentAmount::normalize($amount);

        if (PaymentAmount::compare($normalizedAmount, $refundable) > 0) {
            throw new InvalidPaymentAmountException(QuantityTranslation::trans('Order %ref: a refund of %amount exceeds the %left collected and not yet given back.', ['%ref' => $orderRef, '%amount' => self::money($normalizedAmount, $currencyCode), '%left' => self::money($refundable, $currencyCode)]));
        }

        $repeated = OrderPaymentTransactionQuery::create()->findRecentRefundOf(
            (int) $order->getId(),
            $normalizedAmount,
            new \DateTimeImmutable('-'.self::REPEAT_WINDOW_SECONDS.' seconds'),
        );

        if (null !== $repeated) {
            throw new DuplicateRefundException(QuantityTranslation::trans('Order %ref: the same amount was refunded a moment ago. Read the payment journal before asking again.', ['%ref' => $orderRef]));
        }

        return $normalizedAmount;
    }

    /**
     * An amount as the administrator reads it, in the language the message is translated in.
     */
    private static function money(string $amount, ?string $currencyCode): string
    {
        return (new \NumberFormatter(QuantityTranslation::locale(), \NumberFormatter::CURRENCY))
            ->formatCurrency(PaymentAmount::toFloat($amount), (string) $currencyCode);
    }

    private function refundModuleOf(Order $order): PaymentModuleWithRefundInterface
    {
        try {
            $module = $this->moduleLocator->paymentModuleOf($order);
        } catch (TheliaProcessException) {
            throw new RefundNotSupportedException((string) $order->getRef(), $this->moduleLocator->nameOf($order));
        }

        if (!$module instanceof PaymentModuleWithRefundInterface || !$this->moduleLocator->forOrder($order, static fn (): bool => $module->supportsRefund())) {
            throw new RefundNotSupportedException((string) $order->getRef(), $module->getCode());
        }

        return $module;
    }

    /**
     * Typed by an administrator and sent to the provider: on one line, without the control and
     * formatting characters that hide or reorder text, at most 255 characters, nothing for an
     * empty text. A byte that is not UTF-8 is replaced, it does not empty the comment.
     */
    private static function cleanComment(?string $comment): ?string
    {
        if (null === $comment) {
            return null;
        }

        $comment = trim(TerminalText::onOneLine($comment));

        return '' === $comment ? null : mb_substr($comment, 0, self::COMMENT_MAX_LENGTH);
    }
}
