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

use Propel\Runtime\Exception\PropelException;
use Psr\Clock\ClockInterface;
use Thelia\Domain\Checkout\Service\ExpressCheckoutTotal;
use Thelia\Domain\Company\Checkout\Service\CompanySpendingReader;
use Thelia\Domain\Company\Checkout\Service\SpendingAmount;
use Thelia\Domain\Company\Checkout\Service\SpendingPeriod;
use Thelia\Domain\Company\Service\CompanyMembershipReader;
use Thelia\Domain\OrderApproval\Rule\OrderApprovalContext;
use Thelia\Domain\OrderApproval\Rule\OrderApprovalRuleInterface;
use Thelia\Domain\OrderApproval\Rule\OrderApprovalTrigger;
use Thelia\Model\Cart;

/**
 * Asks every rule whether the order of a cart waits for an approver.
 *
 * A cart of a customer who belongs to no company is answered at once, by the membership lookup
 * the tunnel already made for the same request: nothing else is read. The rules are the services
 * tagged `thelia.order_approval.rule`, handed over by
 * {@see \Thelia\Core\DependencyInjection\Compiler\RegisterOrderApprovalRulePass}; all of them
 * are asked, so that the request says every reason at once.
 */
final readonly class OrderApprovalRuleEvaluator
{
    /**
     * @param iterable<OrderApprovalRuleInterface> $rules
     */
    public function __construct(
        private CompanyMembershipReader $membershipReader,
        private CompanySpendingReader $spending,
        private ExpressCheckoutTotal $checkoutTotal,
        private ClockInterface $clock,
        private iterable $rules = [],
    ) {
    }

    /**
     * @param int|null $replacedOrderId an order the one of this cart replaces, left out of what the buyer spent
     *
     * @return list<OrderApprovalTrigger> empty when the order may be paid at once
     *
     * @throws PropelException
     */
    public function evaluate(Cart $cart, ?int $replacedOrderId = null): array
    {
        $customerId = $cart->getCustomerId();
        $membership = null === $customerId ? null : $this->membershipReader->membershipOf((int) $customerId);

        if (null === $membership) {
            return [];
        }

        $context = new OrderApprovalContext(
            $cart,
            $membership,
            $this->totalInDefaultCurrency($cart),
            fn (): string => null === $membership->period ? '0.000000' : $this->spending->spentSince(
                $membership->companyId,
                $membership->customerId,
                SpendingPeriod::from($membership->period)->startAt($this->clock->now()),
                $replacedOrderId,
            ),
        );

        $triggers = [];

        foreach ($this->rules as $rule) {
            $trigger = $rule->evaluate($context);

            if (null !== $trigger) {
                $triggers[] = $trigger;
            }
        }

        return $triggers;
    }

    /**
     * What the tunnel charges, postage and gift wrapping included, in the default currency: the
     * one the limits and the threshold are written in. Null while no carrier or address is known.
     *
     * @throws PropelException
     */
    public function totalInDefaultCurrency(Cart $cart): ?string
    {
        $total = $this->checkoutTotal->of($cart);

        return null === $total ? null : $this->inDefaultCurrency($cart, $total);
    }

    /**
     * An amount in the currency of the cart, in the default one.
     */
    public function inDefaultCurrency(Cart $cart, float $total): string
    {
        $rate = $cart->getCurrency()?->getRate() ?? 1.0;

        return SpendingAmount::fromFloat($total / ($rate > 0 ? $rate : 1.0));
    }
}
