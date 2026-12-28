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

use Propel\Runtime\Exception\PropelException;
use Thelia\Domain\Checkout\Service\ExpressCheckoutTotal;
use Thelia\Domain\Credit\DTO\OnAccountDecision;
use Thelia\Domain\Credit\DTO\OnAccountStatus;
use Thelia\Domain\Payment\Exception\PaymentCompositionRefusedException;
use Thelia\Domain\Payment\OrderPaymentComposer;
use Thelia\Domain\TradeTerms\TradeTermsResolver;
use Thelia\Model\Cart;
use Thelia\Model\Customer;

/**
 * Whether a customer may pay an amount on account, and why not when they may not.
 *
 * The one place that says so: the payment options offered at checkout, the step that judges the
 * cart and the front all read it. The order of the rules is the one of what the buyer is told:
 * no right to pay on account (nothing is said), a block by the shop, then the amount against
 * what is left of the limit, unless the shop granted a one-off overrun that is still running.
 * A block is stronger than an overrun.
 *
 * The answer carries no amount and no limit (see {@see OnAccountDecision}). It reads the
 * outstanding remembered for the request: the check made under the lock of the customer, when
 * the order is written, is {@see \Thelia\Domain\Credit\Checkout\Service\CreditPlacementGuard}.
 */
final readonly class OnAccountEligibility
{
    public function __construct(
        private TradeTermsResolver $tradeTermsResolver,
        private CreditAccountService $creditAccount,
        private ExpressCheckoutTotal $checkoutTotal,
        private OrderPaymentComposer $paymentComposer,
    ) {
    }

    /**
     * @param string|null $amount what the order costs, in the default currency of the shop, as a decimal string; null when it is not known yet, which judges the customer and not the amount
     */
    public function decide(?Customer $customer, ?string $amount, ?\DateTimeImmutable $now = null): OnAccountDecision
    {
        $applicable = $this->tradeTermsResolver->for($customer);

        if (null === $customer || null === $applicable || null === $applicable->terms->getCreditLimit()) {
            return new OnAccountDecision(OnAccountStatus::NotEntitled);
        }

        $delayDays = (int) $applicable->terms->getPaymentDelayDays();
        $delayStart = $applicable->terms->paymentDelayStart();
        $position = $this->creditAccount->positionOf($customer, $now);

        if ($position->blocked) {
            return new OnAccountDecision(OnAccountStatus::Blocked, $delayDays, $delayStart);
        }

        // Nothing added to the outstanding: a limit already exceeded is not a reason to refuse it.
        $addsNothing = null !== $amount && CreditAmount::compare($amount, '0') <= 0;

        if (!$addsNothing && !$position->overrideActive && null !== $position->available
            && CreditAmount::compare(CreditAmount::normalize($amount ?? '0'), $position->available) > 0) {
            return new OnAccountDecision(OnAccountStatus::OverLimit, $delayDays, $delayStart);
        }

        return new OnAccountDecision(OnAccountStatus::Available, $delayDays, $delayStart);
    }

    /**
     * The decision for what a cart costs once placed: the total the checkout charges, postage and
     * gift wrapping included, brought back to the default currency. A cart not priced yet (no
     * carrier, no address) is judged on the customer alone. When the total is over what is left of
     * the limit, only what a gift card or a credit note leaves to pay on account is judged.
     *
     * @param int|null $paymentModuleId the module on account asked about; the one of the cart by default
     *
     * @throws PropelException
     */
    public function decideForCart(Cart $cart, ?\DateTimeImmutable $now = null, ?int $paymentModuleId = null): OnAccountDecision
    {
        $decision = $this->decide($cart->getCustomer(), $this->amountOf($cart), $now);

        if (OnAccountStatus::OverLimit !== $decision->status) {
            return $decision;
        }

        $balance = $this->balanceLeftOnAccount($cart, $paymentModuleId ?? $cart->getPaymentModuleId());

        return null === $balance ? $decision : $this->decide($cart->getCustomer(), $balance, $now);
    }

    /**
     * What the instant means applied to the cart leave to the module, in the default currency; null
     * when there are none, or when the module cannot be combined with them.
     *
     * @throws PropelException
     */
    private function balanceLeftOnAccount(Cart $cart, ?int $paymentModuleId): ?string
    {
        if (null === $paymentModuleId) {
            return null;
        }

        try {
            $composition = $this->paymentComposer->composeForCart($cart, $paymentModuleId);
        } catch (PaymentCompositionRefusedException) {
            return null;
        }

        return $composition->isEmpty() ? null : $this->inDefaultCurrency((float) $composition->balance, $cart);
    }

    /**
     * @throws PropelException
     */
    public function amountOf(Cart $cart): ?string
    {
        $total = $this->checkoutTotal->of($cart);

        if (null === $total) {
            return null;
        }

        return $this->inDefaultCurrency($total, $cart);
    }

    /**
     * @throws PropelException
     */
    private function inDefaultCurrency(float $amount, Cart $cart): string
    {
        $rate = $cart->getCurrency()?->getRate() ?? 1.0;

        return number_format($amount / ($rate > 0 ? $rate : 1.0), 6, '.', '');
    }
}
