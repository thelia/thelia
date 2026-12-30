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

use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\Order\OrderPaymentTransactionEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Order\DTO\OrderHistoryActor;
use Thelia\Domain\Order\Enum\OrderHistoryActorType;
use Thelia\Domain\Order\Service\OrderHistoryActorResolver;
use Thelia\Domain\Payment\Enum\PaymentTransactionState;
use Thelia\Domain\Payment\Enum\PaymentTransactionType;
use Thelia\Domain\Payment\Exception\CaptureExceedsAuthorizationException;
use Thelia\Domain\Payment\Exception\ConflictingPaymentReferenceException;
use Thelia\Domain\Payment\Exception\InvalidPaymentAmountException;
use Thelia\Domain\Payment\Exception\InvalidProviderReferenceException;
use Thelia\Domain\Payment\Exception\MissingProviderReferenceException;
use Thelia\Domain\Payment\Exception\PaymentAnnouncementFailedException;
use Thelia\Domain\Payment\Exception\PaymentException;
use Thelia\Log\Tlog;
use Thelia\Model\Admin;
use Thelia\Model\Map\OrderPaymentTransactionTableMap;
use Thelia\Model\Map\OrderTableMap;
use Thelia\Model\Order;
use Thelia\Model\OrderPaymentTransaction;
use Thelia\Model\OrderPaymentTransactionQuery;
use Thelia\Model\OrderQuery;
use Thelia\Tools\TerminalText;

/**
 * Writes the payment journal of an order.
 *
 * One method per movement rather than a generic save: each one knows what it has to
 * check. A capture never exceeds what the authorization still holds, a refund never
 * exceeds what was taken, once the movements still waiting for the provider's answer are
 * counted as done. Every check runs with the write that depends on it under the lock of
 * the order's journal, so two workers can never both pass it.
 *
 * A movement reported again is answered with the line already written, and the
 * ORDER_PAYMENT_TRANSACTION_RECORDED event is raised again for it, so a notification that
 * failed half way — the line written, the order not moved — heals when the provider
 * replays it. The listeners of that event must therefore stand being called twice for
 * the same line. A line with a provider reference is found by it: a module reports every
 * settled capture and refund with the reference the provider gave it. Only the capture
 * the shop writes for a module that keeps no journal goes without one, and is found by
 * its type, outcome and amount within the last minute. A reference the journal
 * does not know settles the one pending line of that movement and amount still waiting
 * for its reference, when there is exactly one. A reference the journal
 * holds with another outcome or another amount is refused: a new attempt carries a new
 * reference.
 *
 * The event is raised once the journal is released, with the order read afresh: its
 * listeners call payment modules and move the order, and must neither run with the
 * journal locked nor decide on a status an earlier listener already changed. A listener
 * that fails surfaces as a PaymentAnnouncementFailedException carrying the line, which
 * stays written.
 *
 * A failure here is not swallowed, unlike an order history entry: a payment whose trace
 * cannot be written is a payment the merchant cannot account for.
 *
 * Not to be called inside a database transaction the caller opened: the lock is released
 * before that transaction commits, and the event is raised for rows its rollback erases.
 */
final readonly class PaymentTransactionRecorder
{
    /**
     * How long, in seconds, the capture written for a module that keeps no journal stands
     * for the same capture written again.
     */
    private const int REPLAY_WINDOW_SECONDS = 60;

    /**
     * The error code of a void the provider made itself when the authorization lapsed
     * before it was captured.
     */
    public const string REASON_EXPIRED = 'expired';

    /**
     * Annotates the refund line deduced from the status of the order alone, which no
     * module nor administrator reported: the money went back, nobody said how.
     */
    public const string REASON_REFUNDED_STATUS = 'refunded_status';

    private const string DUPLICATE_KEY_SQLSTATE = '23000';

    /** The size of the psp_reference column. */
    private const int PSP_REFERENCE_MAX_LENGTH = 100;

    private PaymentAnnouncementQueue $announcements;

    public function __construct(
        private OrderHistoryActorResolver $actorResolver,
        private PaymentTransactionTotalsReader $totalsReader,
        private EventDispatcherInterface $eventDispatcher,
        private PaymentJournalLock $journalLock,
    ) {
        $this->announcements = new PaymentAnnouncementQueue();
    }

    /**
     * @param string $pspReference the reference the provider gave the authorization; required, it is what tells a replayed notification from a second authorization
     */
    public function recordAuthorization(
        Order $order,
        float|string $amount,
        ?string $pspReference = null,
        PaymentTransactionState $state = PaymentTransactionState::SUCCEEDED,
        ?string $moduleCode = null,
        ?string $errorCode = null,
        ?string $errorMessage = null,
    ): OrderPaymentTransaction {
        if (!PaymentAmount::isPositive($amount)) {
            throw new InvalidPaymentAmountException(\sprintf('Order %s: an authorization needs a positive amount, %s given.', (string) $order->getRef(), PaymentAmount::forMessage($amount)));
        }

        if (null === $this->cleanReference($pspReference)) {
            throw new MissingProviderReferenceException(\sprintf('Order %s: an authorization is recorded with the reference the provider gave it.', (string) $order->getRef()));
        }

        return $this->record($order, PaymentTransactionType::AUTHORIZATION, $amount, $state, $pspReference, null, $moduleCode, $errorCode, $errorMessage);
    }

    public function recordCapture(
        Order $order,
        float|string $amount,
        ?string $pspReference = null,
        PaymentTransactionState $state = PaymentTransactionState::SUCCEEDED,
        ?OrderPaymentTransaction $authorization = null,
        ?string $moduleCode = null,
        ?string $errorCode = null,
        ?string $errorMessage = null,
    ): OrderPaymentTransaction {
        // Zero is a capture: an order that costs nothing is paid without taking anything.
        if (PaymentAmount::compare($amount, 0) < 0) {
            throw new InvalidPaymentAmountException(\sprintf('Order %s: a capture cannot be negative, %s given.', (string) $order->getRef(), PaymentAmount::forMessage($amount)));
        }

        $this->assertReferenceOfAnOutcome($order, PaymentTransactionType::CAPTURE, $state, $pspReference);

        $guard = PaymentTransactionState::FAILED === $state
            ? null
            : fn (): null => $this->assertCaptureFitsAuthorization($order, $amount);

        return $this->record($order, PaymentTransactionType::CAPTURE, $amount, $state, $pspReference, $authorization, $moduleCode, $errorCode, $errorMessage, $guard);
    }

    public function recordRefund(
        Order $order,
        float|string $amount,
        ?string $pspReference = null,
        PaymentTransactionState $state = PaymentTransactionState::SUCCEEDED,
        ?OrderPaymentTransaction $capture = null,
        ?string $moduleCode = null,
        ?string $errorCode = null,
        ?string $errorMessage = null,
    ): OrderPaymentTransaction {
        if (!PaymentAmount::isPositive($amount)) {
            throw new InvalidPaymentAmountException(\sprintf('Order %s: a refund needs a positive amount, %s given.', (string) $order->getRef(), PaymentAmount::forMessage($amount)));
        }

        $this->assertReferenceOfAnOutcome($order, PaymentTransactionType::REFUND, $state, $pspReference);

        $guard = PaymentTransactionState::FAILED === $state
            ? null
            : function () use ($order, $amount): null {
                $refundable = $this->totalsReader->forOrder((int) $order->getId())->refundable();

                if (PaymentAmount::compare($amount, $refundable) > 0) {
                    throw new InvalidPaymentAmountException(\sprintf('Order %s: a refund of %s exceeds the %s taken and not yet given back.', (string) $order->getRef(), PaymentAmount::forMessage($amount), PaymentAmount::forMessage($refundable)));
                }

                return null;
            };

        return $this->record($order, PaymentTransactionType::REFUND, $amount, $state, $pspReference, $capture, $moduleCode, $errorCode, $errorMessage, $guard);
    }

    /**
     * Releases what the authorization still holds once the captures awaiting their
     * answer are set aside. The amount is read under the lock, so the totals read zero
     * left to capture afterwards.
     *
     * A void the journal already knows is answered with its own amount, not with what is
     * left once it is counted: by its reference, or, for a reference it does not know yet,
     * as the one pending void still waiting for it — a release the shop asked for whose
     * answer never came back.
     */
    public function recordVoid(
        Order $order,
        ?string $pspReference = null,
        PaymentTransactionState $state = PaymentTransactionState::SUCCEEDED,
        ?OrderPaymentTransaction $authorization = null,
        ?string $moduleCode = null,
        ?string $errorCode = null,
        ?string $errorMessage = null,
    ): OrderPaymentTransaction {
        $this->assertReferenceOfAnOutcome($order, PaymentTransactionType::VOID, $state, $pspReference);

        return $this->locked((int) $order->getId(), function () use ($order, $pspReference, $state, $authorization, $moduleCode, $errorCode, $errorMessage): OrderPaymentTransaction {
            $orderId = (int) $order->getId();
            $reference = $this->cleanReference($pspReference);

            $known = null === $reference
                ? null
                : OrderPaymentTransactionQuery::create()->findByReference($orderId, PaymentTransactionType::VOID, $reference)
                    ?? ($state->isSettled() ? $this->lineWaitingForItsReference($orderId, PaymentTransactionType::VOID) : null);

            if (null !== $known) {
                return $this->record($order, PaymentTransactionType::VOID, (string) $known->getAmount(), $state, $reference, $authorization, $moduleCode, $errorCode, $errorMessage);
            }

            $remaining = $this->totalsReader->forOrder($orderId)->remainingToCapture;

            if (PaymentTransactionState::FAILED !== $state && !PaymentAmount::isPositive($remaining)) {
                throw new InvalidPaymentAmountException(\sprintf('Order %s: no authorization holds anything to release.', (string) $order->getRef()));
            }

            return $this->record($order, PaymentTransactionType::VOID, $remaining, $state, $reference, $authorization, $moduleCode, $errorCode, $errorMessage);
        });
    }

    /**
     * The authorization lapsed at the provider before it was all captured: what it still
     * held is released, as a void annotated with REASON_EXPIRED. What was captured stays.
     *
     * A provider rarely gives the lapse a reference of its own; the line then carries the
     * reference of the authorization, which makes a replayed notice the same line.
     */
    public function recordExpiry(
        Order $order,
        ?string $pspReference = null,
        ?OrderPaymentTransaction $authorization = null,
        ?string $moduleCode = null,
    ): OrderPaymentTransaction {
        $authorization ??= OrderPaymentTransactionQuery::create()->findLatestSucceededAuthorization((int) $order->getId());

        return $this->recordVoid(
            $order,
            $pspReference ?? $authorization?->getPspReference(),
            PaymentTransactionState::SUCCEEDED,
            $authorization,
            $moduleCode,
            self::REASON_EXPIRED,
            'The authorization expired at the provider before it was captured.',
        );
    }

    /**
     * The capture line of an order paid by a module that keeps no journal: written when the
     * order reaches a paid status, and only when the journal holds no authorization and no
     * capture yet, whatever wrote them, or when a refund gave back all that its captures
     * took (an order paid again after its refund).
     *
     * No ceiling applies: the order was paid by whoever marked it so, and the line says
     * so. Nothing is written when the journal already tells the story, which keeps a
     * capture nobody took off an order whose authorization is still open.
     */
    public function recordImmediateCaptureIfNone(
        Order $order,
        float|string $amount,
        ?string $pspReference = null,
        ?string $moduleCode = null,
    ): ?OrderPaymentTransaction {
        $orderId = (int) $order->getId();

        return $this->locked($orderId, function () use ($order, $orderId, $amount, $pspReference, $moduleCode): ?OrderPaymentTransaction {
            if (OrderPaymentTransactionQuery::create()->holdsMovement($orderId, [PaymentTransactionType::AUTHORIZATION])) {
                return null;
            }

            $capturedBefore = OrderPaymentTransactionQuery::create()->holdsMovement($orderId, [PaymentTransactionType::CAPTURE]);

            if ($capturedBefore && !$this->hasGivenEverythingBack($orderId)) {
                return null;
            }

            if ($capturedBefore && null !== $pspReference && null !== OrderPaymentTransactionQuery::create()->findByReference($orderId, PaymentTransactionType::CAPTURE, $pspReference)) {
                // The reference of the order is on the first capture already and is unique
                // per movement: the new line goes without it rather than not at all.
                $pspReference = null;
            }

            // Written again after a refund: the line of the first payment is not a replay.
            return $this->record($order, PaymentTransactionType::CAPTURE, $amount, PaymentTransactionState::SUCCEEDED, $pspReference, null, $moduleCode, null, null, null, $this->immediateCaptureAuthor($moduleCode), $capturedBefore);
        });
    }

    /**
     * The line of an order on account whose settlements changed after its capture was written: one more
     * capture when more was settled, a void of the capture when a settlement was cancelled or lowered.
     *
     * Nothing is written before the first capture, which holds every settlement made until then. The
     * journal never counts more, or less, than what is settled because of this line, and money
     * already given back is not taken off a second time. The reference makes a change announced
     * again the same line.
     *
     * @param string             $change  what is settled on top of what was, negative when less is
     * @param callable(): string $settled what is settled on the order, read under the lock
     */
    public function recordSettlementChange(Order $order, string $change, callable $settled, string $reference): ?OrderPaymentTransaction
    {
        $orderId = (int) $order->getId();

        return $this->locked($orderId, function () use ($order, $orderId, $change, $settled, $reference): ?OrderPaymentTransaction {
            $journal = OrderPaymentTransactionQuery::create();
            $capture = $journal->findLatestSucceededCapture($orderId);

            if (null === $capture || $journal->holdsMovement($orderId, [PaymentTransactionType::AUTHORIZATION])) {
                return null;
            }

            $type = PaymentAmount::isPositive($change) ? PaymentTransactionType::CAPTURE : PaymentTransactionType::VOID;

            if (null !== $journal->findByReference($orderId, $type, $reference)) {
                return null;
            }

            $totals = $this->totalsReader->forOrder($orderId);
            $missing = PaymentAmount::subtract($settled(), $totals->captured);

            $amount = PaymentTransactionType::CAPTURE === $type
                ? self::lowestOf($change, $missing)
                : self::lowestOf(PaymentAmount::subtract('0', $change), PaymentAmount::subtract('0', $missing), $totals->refundable());

            if (!PaymentAmount::isPositive($amount)) {
                return null;
            }

            return $this->record($order, $type, $amount, PaymentTransactionState::SUCCEEDED, $reference, PaymentTransactionType::VOID === $type ? $capture : null, null, null, null);
        });
    }

    private static function lowestOf(string $first, string ...$others): string
    {
        foreach ($others as $other) {
            if (PaymentAmount::compare($other, $first) < 0) {
                $first = $other;
            }
        }

        return $first;
    }

    private function hasGivenEverythingBack(int $orderId): bool
    {
        $totals = $this->totalsReader->forOrder($orderId);

        return PaymentAmount::isPositive($totals->captured)
            && !PaymentAmount::isPositive($totals->netCaptured())
            && !$totals->hasPendingCapture();
    }

    /**
     * The refund line of an order paid by a module that keeps no journal, when it reaches a
     * refunded status: the module gave the money back on its own, and the status is all it
     * says of it. What the journal still counts as taken is written given back, so that the
     * journal does not hold, against the status, money the buyer no longer paid.
     *
     * The status says refunded in full, so what a partial refund left taken is written too.
     * Nothing is written when a refund still awaits its answer, nor when the journal counts
     * nothing left to give back. The line carries REASON_REFUNDED_STATUS as its error code,
     * the annotation of a refund nobody reported.
     */
    public function recordImmediateRefundIfNone(
        Order $order,
        ?string $pspReference = null,
        ?string $moduleCode = null,
    ): ?OrderPaymentTransaction {
        $orderId = (int) $order->getId();

        return $this->locked($orderId, function () use ($order, $orderId, $pspReference, $moduleCode): ?OrderPaymentTransaction {
            $totals = $this->totalsReader->forOrder($orderId);

            // A refund still waiting for its answer may give all of it back: nothing to add.
            if (PaymentAmount::isPositive($totals->pendingRefund)) {
                return null;
            }

            $refundable = $totals->refundable();

            if (!PaymentAmount::isPositive($refundable)) {
                return null;
            }

            $refundedBefore = OrderPaymentTransactionQuery::create()->holdsMovement($orderId, [PaymentTransactionType::REFUND]);

            if ($refundedBefore && null !== $pspReference && null !== OrderPaymentTransactionQuery::create()->findByReference($orderId, PaymentTransactionType::REFUND, $pspReference)) {
                // The reference of the order is on the first refund already and is unique
                // per movement: the new line goes without it rather than not at all.
                $pspReference = null;
            }

            // Written again after a new capture: the line of the first refund is not a replay.
            return $this->record($order, PaymentTransactionType::REFUND, $refundable, PaymentTransactionState::SUCCEEDED, $pspReference, null, $moduleCode, self::REASON_REFUNDED_STATUS, null, null, $this->immediateCaptureAuthor($moduleCode), $refundedBefore);
        });
    }

    /**
     * The money of a module that takes the price at once moves through that module, even
     * when an administrator marks the order paid by hand on receiving a cheque: the module
     * is the author of the capture, and the administrator who marked it paid stays named
     * on the line. Without a module to name, the usual precedence applies.
     */
    private function immediateCaptureAuthor(?string $moduleCode): ?OrderHistoryActor
    {
        if (null === $moduleCode || '' === $moduleCode) {
            return null;
        }

        $administrator = $this->actorResolver->actingAdministrator($moduleCode);

        return new OrderHistoryActor(
            OrderHistoryActorType::MODULE,
            $moduleCode,
            $administrator instanceof Admin ? $administrator->getId() : null,
        );
    }

    /**
     * Gives a pending line its outcome. The only change a line ever receives, with the
     * reference the provider gave it when the line was written without one.
     *
     * A line already settled the same way, under the same reference, is answered as it is:
     * the module's answer and the provider's notification may both bring the outcome.
     *
     * A succeeded outcome needs the provider reference, given here or already carried:
     * without it, the provider's notification could never find the line and would write
     * the movement a second time. A reference the line already carries is never replaced.
     */
    public function settle(
        OrderPaymentTransaction $transaction,
        PaymentTransactionState $state,
        ?string $pspReference = null,
        ?string $errorCode = null,
        ?string $errorMessage = null,
        ?string $moduleCode = null,
    ): OrderPaymentTransaction {
        if (!$state->isSettled()) {
            throw new \InvalidArgumentException('A pending line is settled to succeeded or failed, not left pending.');
        }

        $pspReference = $this->cleanReference($pspReference);

        return $this->locked((int) $transaction->getOrderId(), function () use ($transaction, $state, $pspReference, $errorCode, $errorMessage, $moduleCode): OrderPaymentTransaction {
            // Read afresh under the lock: the caller's object may be stale, or one whose save
            // once failed, which Propel would then ignore.
            $transaction = $this->freshCopyOf($transaction);

            if (!$transaction->isPending()) {
                if ($transaction->getState() === $state->value && (null === $pspReference || $pspReference === $transaction->getPspReference())) {
                    $this->announce($transaction->getOrder(), $transaction, $moduleCode, replay: true);

                    return $transaction;
                }

                throw new PaymentException(\sprintf('Payment transaction #%d is already %s and cannot be settled again.', (int) $transaction->getId(), (string) $transaction->getState()));
            }

            $carried = $transaction->getPspReference();

            if (null !== $pspReference && null !== $carried && $pspReference !== $carried) {
                throw new PaymentException(\sprintf('Payment transaction #%d carries the reference %s; it is not settled under %s.', (int) $transaction->getId(), $carried, $pspReference));
            }

            if (PaymentTransactionState::SUCCEEDED === $state && null === ($pspReference ?? $carried)) {
                throw new MissingProviderReferenceException(\sprintf('Payment transaction #%d cannot be settled as succeeded without the reference the provider gave it.', (int) $transaction->getId()));
            }

            $transaction->setState($state->value);

            if (null !== $pspReference) {
                $transaction->setPspReference($pspReference);
            }

            $transaction
                ->setErrorCode(self::errorCodeOf($errorCode))
                ->setErrorMessage(self::errorMessageOf($errorMessage));

            // A reference another line carries is refused here, the line left pending as the
            // database holds it, for the caller to note why and the notification to settle.
            $this->save($transaction);

            $this->announce($transaction->getOrder(), $transaction, $moduleCode);

            return $transaction;
        });
    }

    /**
     * Gives a pending line the reference the provider answered with, so that the
     * notification bringing its outcome finds it.
     */
    public function attachReference(OrderPaymentTransaction $transaction, string $pspReference): OrderPaymentTransaction
    {
        $pspReference = $this->cleanReference($pspReference);

        if (null === $pspReference) {
            return $transaction;
        }

        return $this->locked((int) $transaction->getOrderId(), function () use ($transaction, $pspReference): OrderPaymentTransaction {
            // Read afresh under the lock: the notification may have settled the line since
            // the caller read it.
            $line = $this->freshCopyOf($transaction);

            if (!$line->isPending() || null !== $line->getPspReference()) {
                return $line;
            }

            $line->setPspReference($pspReference);
            $this->save($line);

            return $line;
        });
    }

    /**
     * Notes on a pending line why its outcome is not known — a call that threw or timed
     * out may have reached the provider. The line stays pending, keeping what it asked
     * for out of reach of another movement, until the provider's notification settles it.
     */
    public function markOutcomeUnknown(OrderPaymentTransaction $transaction, string $errorCode, string $errorMessage): OrderPaymentTransaction
    {
        // One conditional update, without the lock: it is called when the journal may be
        // busy, and must never annotate a line the notification settled in the meantime.
        OrderPaymentTransactionQuery::create()
            ->filterById($transaction->getId())
            ->filterByState(PaymentTransactionState::PENDING->value)
            ->update(['ErrorCode' => $errorCode, 'ErrorMessage' => $errorMessage]);

        return $this->freshCopyOf($transaction);
    }

    /**
     * The code a module or the core gives a line, on one line and cut to what the column
     * holds: in a strict SQL mode, a longer one would fail the write and leave the line as
     * it was.
     */
    private static function errorCodeOf(?string $errorCode): ?string
    {
        if (null === $errorCode) {
            return null;
        }

        $code = trim(TerminalText::onOneLine($errorCode));

        return '' === $code ? null : mb_substr($code, 0, OrderPaymentTransaction::ERROR_CODE_MAX_LENGTH);
    }

    /**
     * The message of a line comes from a provider, through a module: its control characters
     * are replaced and it is cut, so that a whole answer cannot be kept, nor shown.
     */
    private static function errorMessageOf(?string $errorMessage): ?string
    {
        if (null === $errorMessage) {
            return null;
        }

        return mb_substr(TerminalText::withoutControlCharacters($errorMessage), 0, OrderPaymentTransaction::ERROR_MESSAGE_MAX_LENGTH);
    }

    /**
     * Runs $work with the journal of the order locked, so that what it reads still holds
     * when it writes.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function withOrderLock(Order $order, callable $work): mixed
    {
        return $this->locked((int) $order->getId(), $work);
    }

    /**
     * @param (callable(): null)|null $guard the check that has to hold when the line is written, run under the lock
     */
    private function record(
        Order $order,
        PaymentTransactionType $type,
        float|string $amount,
        PaymentTransactionState $state,
        ?string $pspReference,
        ?OrderPaymentTransaction $parent,
        ?string $moduleCode,
        ?string $errorCode,
        ?string $errorMessage,
        ?callable $guard = null,
        ?OrderHistoryActor $author = null,
        bool $isNewMovement = false,
    ): OrderPaymentTransaction {
        $orderId = (int) $order->getId();
        $pspReference = $this->cleanReference($pspReference);
        $amount = PaymentAmount::normalize($amount);

        if (null !== $parent && (int) $parent->getOrderId() !== $orderId) {
            throw new \InvalidArgumentException(\sprintf('Payment transaction #%d belongs to another order than %s.', (int) $parent->getId(), (string) $order->getRef()));
        }

        return $this->locked($orderId, function () use ($order, $orderId, $type, $amount, $state, $pspReference, $parent, $moduleCode, $errorCode, $errorMessage, $guard, $author, $isNewMovement): OrderPaymentTransaction {
            $existing = $isNewMovement ? null : (null !== $pspReference
                ? OrderPaymentTransactionQuery::create()->findByReference($orderId, $type, $pspReference)
                : $this->replayedReferenceLessLine($orderId, $type, $state, $amount));

            if (null !== $existing) {
                return $this->answerReplay($order, $existing, $amount, $state, $pspReference, $errorCode, $errorMessage, $moduleCode);
            }

            $waiting = null !== $pspReference && $state->isSettled()
                ? $this->lineWaitingForItsReference($orderId, $type, $amount)
                : null;

            if (null !== $waiting) {
                return $this->settle($waiting, $state, $pspReference, $errorCode, $errorMessage, $moduleCode);
            }

            if (null !== $guard) {
                $guard();
            }

            $actor = $author ?? $this->actorOf($moduleCode);

            $transaction = new OrderPaymentTransaction();
            $transaction
                ->setOrderId($orderId)
                ->setType($type->value)
                ->setState($state->value)
                ->setAmount($amount)
                ->setCurrencyId((int) $order->getCurrencyId())
                ->setPspReference($pspReference)
                ->setParentId($parent?->getId())
                ->setPaymentModuleId($order->getPaymentModuleId())
                ->setActorType($actor->actorType->value)
                // A module chooses its code, as long as it likes: cut to the column, so that a
                // strict SQL mode does not refuse the line and take the caller's transaction away.
                ->setActorLabel(null === $actor->label ? null : mb_substr($actor->label, 0, OrderPaymentTransaction::ACTOR_LABEL_MAX_LENGTH))
                ->setAdminId($actor->adminId)
                ->setErrorCode(self::errorCodeOf($errorCode))
                ->setErrorMessage(self::errorMessageOf($errorMessage));

            $this->save($transaction);
            $this->announce($order, $transaction, $moduleCode);

            return $transaction;
        });
    }

    /**
     * The same movement reported again: a pending line gets the outcome the report brings,
     * a line with the same outcome and amount is answered as is and announced again, so
     * that whatever failed after it was first written runs this time. Anything else is a
     * reference the provider reused for another movement, and is refused.
     */
    private function answerReplay(
        Order $order,
        OrderPaymentTransaction $existing,
        string $amount,
        PaymentTransactionState $state,
        ?string $pspReference,
        ?string $errorCode,
        ?string $errorMessage,
        ?string $moduleCode,
    ): OrderPaymentTransaction {
        $sameAmount = 0 === PaymentAmount::compare($amount, (string) $existing->getAmount());

        if ($existing->isPending() && $state->isSettled() && $sameAmount) {
            return $this->settle($existing, $state, $pspReference, $errorCode, $errorMessage, $moduleCode);
        }

        if ($sameAmount && ($existing->getState() === $state->value || PaymentTransactionState::PENDING === $state)) {
            $this->announce($order, $existing, $moduleCode, replay: true);

            return $existing;
        }

        throw new ConflictingPaymentReferenceException(\sprintf('Order %s: the %s %s is already recorded as %s of %s; a new attempt is reported with a new reference.', (string) $order->getRef(), (string) $existing->getType(), (string) ($existing->getPspReference() ?? '#'.$existing->getId()), (string) $existing->getState(), PaymentAmount::forMessage((string) $existing->getAmount())));
    }

    /**
     * A settled line without a provider reference — the capture written for a module
     * that keeps no journal — stands for the same movement written again within the last
     * minute with the same outcome and amount. A pending line is never
     * matched this way: it is written by the core before a call, and two calls are two.
     */
    private function replayedReferenceLessLine(int $orderId, PaymentTransactionType $type, PaymentTransactionState $state, string $amount): ?OrderPaymentTransaction
    {
        if (!$state->isSettled()) {
            return null;
        }

        return OrderPaymentTransactionQuery::create()->findRecentWithoutReference(
            $orderId,
            $type,
            $state,
            $amount,
            new \DateTimeImmutable('-'.self::REPLAY_WINDOW_SECONDS.' seconds'),
        );
    }

    /**
     * The pending line a notification is about when the journal does not know its
     * reference: a call that timed out, or whose answer could not be recorded, left the
     * line without the reference the provider gave the movement. It is adopted when it is
     * the only pending line of that movement and amount without a reference; two of them
     * cannot be told apart, and neither is guessed at. A void has no amount of its own to
     * match on — it releases whatever is left — and is matched on the movement alone.
     */
    private function lineWaitingForItsReference(int $orderId, PaymentTransactionType $type, ?string $amount = null): ?OrderPaymentTransaction
    {
        $waiting = OrderPaymentTransactionQuery::create()->findPendingWithoutReference($orderId, $type, $amount);

        return 1 === \count($waiting) ? $waiting->getFirst() : null;
    }

    /**
     * An outcome is reported with the reference the provider gave the movement: without
     * it, the same notification replayed cannot be told from a second movement of the
     * same amount. A pending line, written before the provider is called, has none yet.
     */
    private function assertReferenceOfAnOutcome(Order $order, PaymentTransactionType $type, PaymentTransactionState $state, ?string $pspReference): void
    {
        if ($state->isSettled() && null === $this->cleanReference($pspReference)) {
            throw new MissingProviderReferenceException(\sprintf('Order %s: a %s is reported with the reference the provider gave it.', (string) $order->getRef(), $type->value));
        }
    }

    private function assertCaptureFitsAuthorization(Order $order, float|string $amount): null
    {
        $totals = $this->totalsReader->forOrder((int) $order->getId());

        // Without an authorization the capture is the payment itself: the module took
        // the price at once, there is no reservation to stay within.
        if (!$totals->hasAuthorization()) {
            return null;
        }

        $normalizedAmount = PaymentAmount::normalize($amount);

        if (!$totals->allows($normalizedAmount)) {
            throw new CaptureExceedsAuthorizationException((string) $order->getRef(), $normalizedAmount, $totals->remainingToCapture);
        }

        return null;
    }

    /**
     * Runs $work under the lock of the order's journal, then announces the lines it wrote
     * once the outermost lock of this recorder is released.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    private function locked(int $orderId, callable $work): mixed
    {
        $this->announcements->enter();

        try {
            $result = $this->journalLock->withOrder($orderId, $work);
        } catch (\Throwable $failure) {
            // Lines written before the failure stay written, and are announced all the same;
            // the failure is what the caller has to see.
            $this->announceAll($this->announcements->leave(), $failure);

            throw $failure;
        }

        $this->announceAll($this->announcements->leave());

        return $result;
    }

    private function announce(Order $order, OrderPaymentTransaction $transaction, ?string $moduleCode, bool $replay = false): void
    {
        $this->announcements->push($order, $transaction, $moduleCode, $replay);
    }

    /**
     * @param list<array{Order, OrderPaymentTransaction, ?string, bool}> $lines
     */
    private function announceAll(array $lines, ?\Throwable $pendingFailure = null): void
    {
        $firstFailure = null;

        foreach ($lines as [$order, $transaction, $moduleCode, $replay]) {
            try {
                // Read afresh, in an object of its own: a listener of an earlier line, or
                // another worker once the lock was released, may have moved it, and the
                // caller's object may hold changes it has not saved yet.
                OrderTableMap::removeInstanceFromPool($order);
                $order = OrderQuery::create()->findPk($order->getId()) ?? $order;

                $this->eventDispatcher->dispatch(
                    new OrderPaymentTransactionEvent($order, $transaction, $moduleCode, $replay),
                    TheliaEvents::ORDER_PAYMENT_TRANSACTION_RECORDED,
                );
            } catch (\Throwable $failure) {
                Tlog::getInstance()->error(\sprintf(
                    'Payment transaction #%d of order %s is recorded, but a listener of its announcement failed: %s',
                    (int) $transaction->getId(),
                    (string) $order->getRef(),
                    $failure->getMessage(),
                ));

                $firstFailure ??= new PaymentAnnouncementFailedException($transaction, $failure);
            }
        }

        if (null !== $firstFailure && null === $pendingFailure) {
            throw $firstFailure;
        }
    }

    /**
     * The journal knows three authors: the provider through its module, an
     * administrator, or the shop itself. A customer in session is the shop acting on
     * the provider's return, never the author of a money movement.
     */
    private function actorOf(?string $moduleCode): OrderHistoryActor
    {
        $actor = $this->actorResolver->resolve($moduleCode);

        return OrderHistoryActorType::CUSTOMER === $actor->actorType ? OrderHistoryActor::system() : $actor;
    }

    /**
     * Under the lock a duplicate key can only mean a reference another line of the same
     * movement already carries: settling or naming a line with it is refused.
     */
    private function save(OrderPaymentTransaction $transaction): void
    {
        try {
            $transaction->save();
        } catch (\Throwable $exception) {
            // Propel keeps an object whose save failed flagged as being saved, and silently
            // ignores any later save of it, whatever the failure: it leaves the pool, and
            // whoever has to write the line again reads it afresh.
            OrderPaymentTransactionTableMap::removeInstanceFromPool($transaction);

            // Propel raises an insert or an update the server refused as a
            // QueryExecutionException, which is not a PropelException.
            if (!$this->isDuplicateKey($exception)) {
                throw $exception;
            }

            throw new ConflictingPaymentReferenceException(\sprintf('The reference %s is already carried by another %s of this order.', (string) $transaction->getPspReference(), (string) $transaction->getType()), 0, $exception);
        }
    }

    /**
     * The line as the database holds it, in a new object: one whose save failed cannot be
     * saved again.
     */
    private function freshCopyOf(OrderPaymentTransaction $transaction): OrderPaymentTransaction
    {
        OrderPaymentTransactionTableMap::removeInstanceFromPool($transaction);

        return OrderPaymentTransactionQuery::create()->findPk($transaction->getId())
            ?? throw new PaymentException(\sprintf('Payment transaction #%d no longer exists.', (int) $transaction->getId()));
    }

    private function cleanReference(?string $pspReference): ?string
    {
        if (null === $pspReference) {
            return null;
        }

        $pspReference = trim($pspReference);

        // A reference is written to the journal, the logs and the order sheet: a line break or a
        // character that reorders text would forge a log line or hide what the sheet shows. No
        // provider gives one, so the reference is refused rather than altered, and not repeated.
        if (TerminalText::singleLine($pspReference) !== $pspReference) {
            throw new InvalidProviderReferenceException('A provider reference holds no line break, control or formatting character, nor any byte outside UTF-8.');
        }

        if (mb_strlen($pspReference) > self::PSP_REFERENCE_MAX_LENGTH) {
            throw new InvalidProviderReferenceException(\sprintf('A provider reference holds at most %d characters, %d given.', self::PSP_REFERENCE_MAX_LENGTH, mb_strlen($pspReference)));
        }

        return '' === $pspReference ? null : $pspReference;
    }

    private function isDuplicateKey(\Throwable $exception): bool
    {
        $previous = $exception;

        while (null !== $previous) {
            if ($previous instanceof \PDOException && self::DUPLICATE_KEY_SQLSTATE === (string) $previous->getCode()) {
                return true;
            }

            $previous = $previous->getPrevious();
        }

        return false;
    }
}
