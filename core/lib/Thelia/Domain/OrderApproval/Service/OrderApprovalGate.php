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
use Thelia\Domain\Checkout\Exception\OrderApprovalRequestedException;
use Thelia\Model\Cart;

/**
 * Where the payment of a cart stops when the company of its buyer wants an approver to see the
 * order first. Asked by the payment of the checkout, which every way of placing an order from the
 * front office goes through (a theme, the front API, an express payment button), once per attempt.
 *
 * A cart rebuilt from an accepted request, still holding what was approved, is paid without
 * asking the rules again. A cart that changed since loses its request first, before its prices
 * are settled: it is then priced and judged like any other.
 */
final readonly class OrderApprovalGate
{
    public function __construct(
        private OrderApprovalRuleEvaluator $evaluator,
        private OrderApprovalSubmitter $submitter,
        private OrderApprovalPlacement $placement,
    ) {
    }

    /**
     * Before the prices of the cart are settled.
     *
     * @throws PropelException
     */
    public function releaseAChangedCart(Cart $cart): void
    {
        if (null !== $cart->getOrderApprovalRequestId() && !$this->placement->isStillApproved($cart)) {
            $this->placement->release($cart);
        }
    }

    /**
     * Once the prices of the cart are settled, before anything is written for the order.
     *
     * @throws OrderApprovalRequestedException when a rule triggered: the cart is frozen in a request and emptied
     * @throws PropelException
     */
    public function stopIfApprovalIsRequired(Cart $cart): void
    {
        if (null !== $cart->getOrderApprovalRequestId()) {
            return;
        }

        $triggers = $this->evaluator->evaluate($cart);

        if ([] === $triggers) {
            return;
        }

        throw new OrderApprovalRequestedException($this->submitter->submit($cart, $triggers));
    }
}
