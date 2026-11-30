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
use Thelia\Domain\TradeTerms\PaymentDelayStart;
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
        $delayStart = PaymentDelayStart::from((string) $applicable->terms->getPaymentDelayStart());
        $position = $this->creditAccount->positionOf($customer, $now);

        if ($position->blocked) {
            return new OnAccountDecision(OnAccountStatus::Blocked, $delayDays, $delayStart);
        }

        if (!$position->overrideActive && null !== $position->available
            && CreditAmount::compare(CreditAmount::normalize($amount ?? '0'), $position->available) > 0) {
            return new OnAccountDecision(OnAccountStatus::OverLimit, $delayDays, $delayStart);
        }

        return new OnAccountDecision(OnAccountStatus::Available, $delayDays, $delayStart);
    }

    /**
     * The decision for what a cart costs once placed: the total the checkout charges, postage and
     * gift wrapping included, brought back to the default currency. A cart not priced yet (no
     * carrier, no address) is judged on the customer alone.
     *
     * @throws PropelException
     */
    public function decideForCart(Cart $cart, ?\DateTimeImmutable $now = null): OnAccountDecision
    {
        return $this->decide($cart->getCustomer(), $this->amountOf($cart), $now);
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

        $rate = $cart->getCurrency()?->getRate() ?? 1.0;

        return number_format($total / ($rate > 0 ? $rate : 1.0), 6, '.', '');
    }
}
