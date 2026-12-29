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

use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Exception\PropelException;
use Symfony\Contracts\EventDispatcher\Event;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Action\Coupon as CouponAction;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Checkout\Exception\OrderApprovalRequestedException;
use Thelia\Domain\Company\Checkout\Service\CompanyBillingAddressImposer;
use Thelia\Domain\OrderApproval\OrderApprovalStatus;
use Thelia\Domain\Quote\Exception\QuoteAlreadyOrderedException;
use Thelia\Model\Cart;
use Thelia\Model\CartQuery;
use Thelia\Model\OrderApprovalRequest;
use Thelia\Model\OrderApprovalRequestQuery;
use Thelia\Model\OrderQuery;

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
        private ?CouponAction $couponAction = null,
        private ?EventDispatcherInterface $dispatcher = null,
        private ?CompanyBillingAddressImposer $companyBillingAddress = null,
        private ?OrderApprovalExpiry $expiry = null,
    ) {
    }

    /**
     * Before the prices of the cart are settled.
     *
     * @return bool whether the cart lost its request: its lines may still be in the currency of the
     *              approval, whatever the currency the buyer pays in
     *
     * @throws PropelException
     */
    public function releaseAChangedCart(Cart $cart): bool
    {
        if (null === $cart->getOrderApprovalRequestId()) {
            return false;
        }

        // The order is invoiced to the billing address of the company as it is now: whether the buyer
        // is still under the VAT regime of the request is read off that one.
        $this->companyBillingAddress?->imposeOn($cart, (int) $cart->getCustomerId());

        if ($this->placement->isStillApproved($cart)) {
            return false;
        }

        $this->placement->release($cart);
        // The promotions that still apply give their discount and their gifts back before any amount is read off the cart.
        $this->repriceThePromotions($cart);
        $cart->clearCartItems();

        return true;
    }

    /**
     * Once the prices of the cart are settled, before anything is written for the order.
     *
     * @param int|null $replacedOrderId the unpaid order of this cart, which the order about to be placed
     *                                  replaces: the limits of the buyer do not count it again
     *
     * @throws OrderApprovalRequestedException when a rule triggered: the cart is frozen in a request and emptied
     * @throws QuoteAlreadyOrderedException
     * @throws PropelException
     */
    public function stopIfApprovalIsRequired(Cart $cart, ?int $replacedOrderId = null): void
    {
        if (null !== $cart->getOrderApprovalRequestId()) {
            return;
        }

        $triggers = $this->evaluator->evaluate($cart, $replacedOrderId);

        if ([] === $triggers) {
            return;
        }

        // A quote another order already holds has nothing left to approve.
        $this->refuseAQuoteAlreadyOrdered($cart, $replacedOrderId);

        // The request is frozen under the VAT regime of the address the order is invoiced to, as the order is.
        $wasVatExempted = $cart->isVatExempted();
        $this->companyBillingAddress?->imposeOn($cart, (int) $cart->getCustomerId());

        // A quote is sent to the approvers once: whoever pays it again is answered with the request that stands for it.
        $openRequest = $this->openRequestOfTheQuoteOf($cart);

        if (null !== $openRequest) {
            $this->submitter->letGoOfTheCart($cart);

            throw new OrderApprovalRequestedException($openRequest);
        }

        // Before the cart is frozen, the last pricing of the promotions the order would get on
        // ORDER_PAY: a coupon used up, expired or disabled since the cart was priced gives no
        // discount to the request, and the rules judge again the amount the order would have.
        // Asked only once a rule triggered: any other cart is priced on ORDER_PAY as before.
        if ($this->repriceThePromotions($cart) || $wasVatExempted !== $cart->isVatExempted()) {
            $triggers = $this->evaluator->evaluate($cart, $replacedOrderId);

            if ([] === $triggers) {
                return;
            }
        }

        throw new OrderApprovalRequestedException($this->submitter->submit($cart, $triggers));
    }

    /**
     * The unpaid order of this cart holds its own quote until the request takes its place.
     *
     * @throws QuoteAlreadyOrderedException
     * @throws PropelException
     */
    private function refuseAQuoteAlreadyOrdered(Cart $cart, ?int $replacedOrderId): void
    {
        if (null === $cart->getQuoteId()) {
            return;
        }

        foreach (OrderQuery::create()->filterByQuoteId($cart->getQuoteId())->find() as $order) {
            if ((int) $order->getId() !== $replacedOrderId && !$order->isCancelled()) {
                throw new QuoteAlreadyOrderedException();
            }
        }
    }

    /**
     * The request of the buyer that still waits for a decision, or was accepted and is not ordered yet,
     * for the revision of the quote the cart pays. An accepted one the cart no longer matches (another
     * address, another VAT regime) could not be paid: the cart is sent to the approvers again.
     *
     * @throws PropelException
     */
    private function openRequestOfTheQuoteOf(Cart $cart): ?OrderApprovalRequest
    {
        if (null === $cart->getQuoteId()) {
            return null;
        }

        $requests = OrderApprovalRequestQuery::create()
            ->filterByQuoteId($cart->getQuoteId())
            ->filterByQuoteRevision($cart->getQuoteRevision())
            ->filterByCustomerId($cart->getCustomerId())
            ->filterByOrderId(null, Criteria::ISNULL)
            ->filterByStatus([OrderApprovalStatus::Pending->value, OrderApprovalStatus::Accepted->value], Criteria::IN)
            ->orderById(Criteria::DESC)
            ->find();

        foreach ($requests as $request) {
            $status = $this->expiry?->statusOf($request) ?? OrderApprovalStatus::from((string) $request->getStatus());

            if (OrderApprovalStatus::Pending === $status
                || (OrderApprovalStatus::Accepted === $status && $this->placement->holdsWhatWasFrozen($cart, $request))
            ) {
                return $request;
            }
        }

        return null;
    }

    /**
     * The pricing writes the discount on the cart of the session, which may be another instance
     * of this cart: only the discount is read back, the rest of the cart as the checkout left it.
     *
     * @return bool whether the discount of the cart changed
     *
     * @throws PropelException
     */
    private function repriceThePromotions(Cart $cart): bool
    {
        if (null === $this->couponAction || null === $this->dispatcher) {
            return false;
        }

        $this->couponAction->reconcileBeforeOrder(new Event(), TheliaEvents::ORDER_PAY, $this->dispatcher);

        $discount = CartQuery::create()->filterById((int) $cart->getId())->select(['Discount'])->findOne();

        if (null === $discount || OrderApprovalAmount::normalize((string) $discount) === OrderApprovalAmount::normalize($cart->getDiscount())) {
            return false;
        }

        $cart->setDiscount((string) $discount);

        return true;
    }
}
