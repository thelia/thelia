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

namespace Thelia\Domain\Checkout\Service;

use Propel\Runtime\Exception\PropelException;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\Event\Order\OrderPaymentEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Core\Security\SecurityContext;
use Thelia\Core\Translation\Translator;
use Thelia\Domain\Cart\Exception\CartLineUnavailableException;
use Thelia\Domain\Cart\Exception\CartPostageChangedException;
use Thelia\Domain\Cart\Exception\CartPricesChangedException;
use Thelia\Domain\Cart\Service\CartGuard;
use Thelia\Domain\Cart\Service\CartPostageGuard;
use Thelia\Domain\Cart\Service\CartPriceGuard;
use Thelia\Domain\Checkout\DTO\OrderPaymentOutcome;
use Thelia\Domain\Checkout\DTO\OrderPaymentRequest;
use Thelia\Domain\Checkout\Exception\GuestCheckoutNotAllowedException;
use Thelia\Domain\Checkout\Exception\InvalidPaymentException;
use Thelia\Domain\Checkout\Exception\OrderApprovalRequestedException;
use Thelia\Domain\Checkout\Exception\OrderTotalRaisedException;
use Thelia\Domain\Checkout\Exception\QuoteDeliveryImposedException;
use Thelia\Domain\Checkout\Exception\QuoteRequiredException;
use Thelia\Domain\Customer\Service\CustomerGroupPaymentPolicy;
use Thelia\Domain\Module\Payment\PaymentCartContext;
use Thelia\Domain\Order\Enum\OrderHistoryEventType;
use Thelia\Domain\Order\Exception\CartAlreadyOrderedException;
use Thelia\Domain\Order\OrderFacade;
use Thelia\Domain\Order\Service\GuestOrderAccessLimiter;
use Thelia\Domain\Order\Service\GuestOrderAccessService;
use Thelia\Domain\Order\Service\OrderFingerprint;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalException;
use Thelia\Domain\OrderApproval\OrderApprovalActor;
use Thelia\Domain\OrderApproval\Service\OrderApprovalDecider;
use Thelia\Domain\OrderApproval\Service\OrderApprovalGate;
use Thelia\Domain\Payment\DTO\PaymentComposition;
use Thelia\Domain\Payment\Exception\PaymentCompositionRefusedException;
use Thelia\Domain\Payment\Exception\StoredMethodPaymentRateLimitedException;
use Thelia\Domain\Payment\OrderPaymentComposer;
use Thelia\Domain\Payment\Service\OrderPaymentPartSettlement;
use Thelia\Domain\Payment\StoredPaymentMethodPayment;
use Thelia\Domain\Quote\Cart\QuoteCartDeliveryGuard;
use Thelia\Domain\Quote\Cart\QuoteCartGuard;
use Thelia\Domain\Quote\Cart\QuoteOrderSlot;
use Thelia\Domain\Subscription\SubscriptionCartGuard;
use Thelia\Exception\TheliaProcessException;
use Thelia\Log\Tlog;
use Thelia\Model\Cart;
use Thelia\Model\Currency;
use Thelia\Model\Customer;
use Thelia\Model\Lang;
use Thelia\Model\ModuleQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderHistoryQuery;
use Thelia\Model\OrderQuery;
use Thelia\Module\PaymentModuleInterface;

readonly class CheckoutPaymentService
{
    public function __construct(
        private EventDispatcherInterface $dispatcher,
        private SecurityContext $securityContext,
        private GuestOrderAccessLimiter $guestOrderAccessLimiter,
        private GuestOrderAccessService $guestOrderAccessService,
        private GuestCheckoutPolicy $guestCheckoutPolicy,
        private OrderFacade $orderFacade,
        private OrderFingerprint $orderFingerprint,
        private PaymentCartContext $paymentCartContext,
        private StoredPaymentMethodPayment $storedPaymentMethodPayment,
        private OrderPaymentComposer $orderPaymentComposer,
        private OrderPaymentPartSettlement $orderPaymentPartSettlement,
        private ContainerInterface $container,
        private CustomerGroupPaymentPolicy $customerGroupPaymentPolicy,
        private CartPriceGuard $cartPriceGuard,
        private RequestStack $requestStack,
        private CartGuard $cartGuard,
        private ?SubscriptionCartGuard $subscriptionCartGuard = null,
        private ?QuoteCartGuard $quoteCartGuard = null,
        private ?QuoteOrderSlot $quoteOrderSlot = null,
        private ?QuoteCartDeliveryGuard $quoteDeliveryGuard = null,
        private ?CartPostageGuard $cartPostageGuard = null,
        private ?OrderApprovalGate $approvalGate = null,
        private ?UnpaidOrderCoupons $unpaidOrderCoupons = null,
        private ?RaisedOrderTotalGuard $raisedOrderTotalGuard = null,
        private ?OrderApprovalDecider $approvalDecider = null,
    ) {
    }

    /**
     * @throws OrderTotalRaisedException               when the shop raised the total of the unpaid order above what the cart shows: the same call goes through next
     * @throws CartPostageChangedException             when the free delivery a coupon offered is gone: the postage is quoted again, nothing else is written, and the same call goes through next
     * @throws GuestCheckoutNotAllowedException        when the shop stopped allowing this cart to be ordered without an account
     * @throws StoredMethodPaymentRateLimitedException when the customer already paid with a stored method too often this hour
     * @throws \Exception
     */
    public function pay(
        Cart $cart,
        int $deliveryAddressId,
        int $invoiceAddressId,
        int $deliveryModuleId,
        int $paymentModuleId,
    ): ?Response {
        return $this->payAndReturnOutcome(new OrderPaymentRequest(
            $cart,
            $deliveryAddressId,
            $invoiceAddressId,
            $deliveryModuleId,
            $paymentModuleId,
            customerPaymentMethodId: $cart->getCustomerPaymentMethodId(),
        ))->paymentResponse;
    }

    /**
     * The same placement, with the order it produced handed back next to the answer of
     * the payment module.
     *
     * `pay()` only ever returned the response, because the caller it was written for read
     * the order back out of the session afterwards. A caller with no session has nowhere
     * to read it from, so it comes back here — and the two go down the same path, ORDER_PAY,
     * so there is no second way to place an order to keep in step with the first.
     *
     * @throws GuestCheckoutNotAllowedException        when the shop stopped allowing this cart to be ordered without an account, or the cart holds a subscription
     * @throws CartLineUnavailableException            when the cart holds a product the buyer no longer sees (a restriction written since, a sign-in as a customer of another group)
     * @throws CartPostageChangedException             when the free delivery a coupon offered is gone: the postage is quoted again, nothing else is written, and the same call goes through next
     * @throws CartPricesChangedException              when a line of the cart is no longer at the price its buyer is owed: the lines are priced again, nothing else is written, and the same call goes through next
     * @throws OrderTotalRaisedException               when the unpaid order would be charged above what the cart shows: nothing is charged or written, and the same call goes through next
     * @throws InvalidPaymentException                 when an unpaid order is presented again to a payment module its customer's group is now shut out of, an order the shop edited cannot be presented again, or a subscription is paid with a module that cannot charge its installments
     * @throws StoredMethodPaymentRateLimitedException when the customer already paid with a stored method too often this hour
     * @throws PaymentCompositionRefusedException      when the instant payment means of the cart and the payment module chosen cannot make up one payment
     * @throws CartAlreadyOrderedException             when this very cart was turned into an order by another request
     * @throws QuoteRequiredException                  when the shop only sells through quotes and this cart is no quote
     * @throws QuoteDeliveryImposedException           when the cart of a quote ships with another carrier or to another address than its quote
     * @throws OrderApprovalRequestedException         when the company of the buyer sends the order to an approver: the cart is frozen in the request and emptied, nothing is placed
     * @throws TheliaProcessException                  when nothing answered ORDER_PAY with an order
     * @throws \Exception
     */
    public function payAndReturnOutcome(OrderPaymentRequest $request): OrderPaymentOutcome
    {
        $cart = $request->cart;

        // A shop that only sells through quotes places no ordinary cart, whatever the path to here.
        $this->quoteCartGuard?->refuseAnOrdinaryCartWhenQuotesAreRequired($cart);

        // The cart of a quote ships the way the quote says, whatever carrier the caller names and
        // whatever address the cart was left with.
        $this->quoteDeliveryGuard?->refuseAnotherDelivery(
            $cart,
            $request->deliveryModuleId,
            $cart->getCartAddressRelatedByAddressDeliveryId()?->getAddressId(),
        );

        $this->refuseAGuestTheShopNoLongerAllows($cart);

        // A subscription is ordered by a signed-in customer, with a module that can charge its
        // installments: asked here, where every path that places an order goes through.
        $this->subscriptionCartGuard?->refuseUnlessSubscribable($cart, $request->paymentModuleId);

        // The tunnel refuses a line the catalog hides from the buyer, but this method is also
        // called by those who pay without validating first: the order is never written for one.
        $this->cartGuard->checkLinesAreAvailable($cart);

        // A cart rebuilt from an accepted approval request keeps its frozen prices only while it
        // holds what was approved: one the buyer changed since is priced again below, like any other.
        $lostItsApproval = $this->approvalGate?->releaseAChangedCart($cart) ?? false;

        // The codes the unpaid order of the cart was placed with left the session with it: without them the
        // same purchase would be charged at its full price.
        $this->unpaidOrderCoupons?->giveBackTo($cart);

        // First of everything that reads an amount: the coupon, the postage the cart carries,
        // the fingerprint, the parts of a split payment and the order itself all start from
        // the lines. A line a group moved since the buyer filled the cart is priced again and
        // saved here, and the buyer is told: what they confirm next is calculated on the
        // final prices, not on a total that was true a moment ago.
        $this->cartPriceGuard->settleOrRefuse(
            $cart,
            $this->currencyOf($request),
            $this->cartPriceGuard->buyerOf($cart, $this->securityContext->getCustomerUser()),
            $lostItsApproval,
        );

        // The delivery a coupon offered and that expired since is not free any more: the postage is
        // quoted again and the buyer told, before the fingerprint and the order read it.
        $this->cartPostageGuard?->settleOrRefuse($cart);

        // Read once, here, because the fingerprint says what the order is paid with, and
        // refused here, before the unpaid order of the cart is looked at, let alone cancelled:
        // a composition the core refuses leaves the buyer with the order they had.
        $composition = $this->orderPaymentComposer->composeForCart($cart, $request->paymentModuleId);

        $unpaidOrder = $this->orderFacade->findUnpaidOrderOf($cart);

        if ($unpaidOrder instanceof Order && $this->mayBePresentedAgain($unpaidOrder, $cart, $request, $composition)) {
            return $this->payAgain($unpaidOrder, $cart, $composition);
        }

        if ($unpaidOrder instanceof Order && $this->wasEditedByTheShop($unpaidOrder) && $this->isTheSamePurchase($unpaidOrder, $cart, $request, $composition)) {
            if (!$this->mayAnEditedOrderBePresentedAgain($unpaidOrder, $request)) {
                throw new InvalidPaymentException(Translator::getInstance()->trans('The shop changed this order after it was placed, and it can no longer be paid here. Contact the shop to pay it.'));
            }

            return $this->payAgain($unpaidOrder, $cart, $composition);
        }

        // The company of the buyer may want an approver to see this order first: the cart, priced
        // above, is then frozen in an approval request and emptied, and nothing is placed or charged.
        // Asked after the payment retry above, whose order already exists, and before anything is
        // cancelled or written. The unpaid order of the cart is the one the new order replaces: it is
        // not counted next to it, and it is taken back too when the request takes its place, as it
        // would hold the stock, the coupon or the quote the request is about.
        try {
            $this->approvalGate?->stopIfApprovalIsRequired($cart, null === $unpaidOrder ? null : (int) $unpaidOrder->getId());
        } catch (OrderApprovalRequestedException $requested) {
            if ($unpaidOrder instanceof Order && $this->wasPaidBeforeItWasTakenBack($unpaidOrder)) {
                $this->closeTheApprovalRequest($requested);

                return new OrderPaymentOutcome($unpaidOrder, null);
            }

            throw $requested;
        }

        $this->refuseAStoredMethodPaymentOverTheAllowance($cart, $request->paymentModuleId, $composition);

        if ($unpaidOrder instanceof Order) {
            // Through the status flow, not written to the row: the stock the previous
            // order took is given back and the status listeners run. Done before the new
            // placement, which then finds a cart with no order standing on it.
            if ($this->wasPaidBeforeItWasTakenBack($unpaidOrder)) {
                return new OrderPaymentOutcome($unpaidOrder, null);
            }
        }

        // The cart of a quote that was ordered before and cancelled since (this very attempt, or a
        // payment that failed): the new order names the quote in its place.
        $this->quoteOrderSlot?->releaseFromCancelledOrders($cart);

        $newOrder = (new Order())
            ->setDeliveryOrderAddressId($request->deliveryAddressId)
            ->setInvoiceOrderAddressId($request->invoiceAddressId)
            ->setPaymentModuleId($request->paymentModuleId)
            ->setDeliveryModuleId($request->deliveryModuleId)
            // A coupon that offers the delivery leaves the cart with no postage (null): the order owes none.
            ->setPostage((string) ($cart->getPostage() ?? 0))
            ->setPostageTax((string) ($cart->getPostageTax() ?? 0))
            ->setPostageTaxRuleTitle($cart->getPostageTaxRuleTitle())
            ->setCustomerId($cart->getCustomerId())
            ->setCartId($cart->getId())
            // Frozen now, while the order still describes the cart it comes from: the delivery
            // module is about to be told about this order, and a pickup one rewrites its delivery
            // address to the store's.
            ->setCartFingerprint($this->orderFingerprint->of(
                $cart,
                $request->deliveryModuleId,
                $request->paymentModuleId,
                $request->currency?->getId(),
                $request->customerPaymentMethodId,
                $composition,
            ));

        if ($request->currency instanceof Currency) {
            $newOrder->setCurrency($request->currency);
        }

        if ($request->lang instanceof Lang) {
            $newOrder->setLang($request->lang);
        }

        $orderEvent = new OrderEvent($newOrder);

        $this->dispatcher->dispatch($orderEvent, TheliaEvents::ORDER_PAY);

        if (!$orderEvent->hasPlacedOrder()) {
            throw new TheliaProcessException('Nothing answered the order payment with an order.');
        }

        $placedOrder = $orderEvent->getPlacedOrder();

        $paymentResponse = (null !== $placedOrder->getId()) && $orderEvent->hasResponse()
            ? $orderEvent->getResponse()
            : null;

        return new OrderPaymentOutcome($placedOrder, $paymentResponse);
    }

    /**
     * Takes the unpaid order back, unless its payment was confirmed since it was read: that order
     * then stands and is the answer to the buyer, who must neither lose it nor pay the cart twice.
     *
     * @throws PropelException
     */
    private function wasPaidBeforeItWasTakenBack(Order $unpaidOrder): bool
    {
        $unpaidOrder->setCancelled($this->dispatcher);
        $unpaidOrder->reload();

        return !$unpaidOrder->isCancelled() && (!$unpaidOrder->isNotPaid() || $unpaidOrder->isPaymentSecured());
    }

    /**
     * The purchase the request was about is paid: nobody has anything left to approve.
     */
    private function closeTheApprovalRequest(OrderApprovalRequestedException $requested): void
    {
        try {
            $this->approvalDecider?->cancel((int) $requested->request->getId(), OrderApprovalActor::system(), Translator::getInstance()->trans('The order was paid.'), notify: false);
        } catch (OrderApprovalException $exception) {
            // Decided at the same moment: the order is paid all the same.
            Tlog::getInstance()->warning(\sprintf('Approval request #%d was left open although its order is paid: %s', (int) $requested->request->getId(), $exception->getMessage()));
        }
    }

    /**
     * The currency the order is written in, which the lines are priced in: the one the request
     * states, else the session's, else the shop's, as the order creation reads it.
     */
    private function currencyOf(OrderPaymentRequest $request): Currency
    {
        if ($request->currency instanceof Currency) {
            return $request->currency;
        }

        $mainRequest = $this->requestStack->getMainRequest();
        $session = true === $mainRequest?->hasSession() ? $mainRequest->getSession() : null;

        return $session instanceof Session ? $session->getCurrency() : Currency::getDefaultCurrency();
    }

    /**
     * Whether the unpaid order of the cart can carry this payment attempt.
     *
     * Two conditions, and both are needed. The order must still describe what the buyer
     * is paying for — the fingerprint. And the payment module must have said it can be
     * presented the same order twice: a module whose provider reference is one key on
     * the order, overwritten at each attempt, cannot, and gets a new order instead.
     *
     * A third one for an order with payment parts: it must not have been refunded while it
     * holds an instant part still marked settled. The module gave that part back with the
     * refund, and presenting the order again would charge the provider the balance alone and
     * pay the order with the part missing; the order is taken back and another is placed.
     */
    private function mayBePresentedAgain(Order $unpaidOrder, Cart $cart, OrderPaymentRequest $request, PaymentComposition $composition): bool
    {
        if (!$this->orderFingerprint->matches(
            $unpaidOrder,
            $cart,
            $request->deliveryModuleId,
            $request->paymentModuleId,
            $request->currency?->getId(),
            $request->customerPaymentMethodId,
            $composition,
        )) {
            return false;
        }

        if (!$unpaidOrder->getPaymentModuleInstance()->supportsPaymentRetry()) {
            return false;
        }

        return !$this->orderPaymentPartSettlement->wasRefundedWhileHoldingInstantParts($unpaidOrder);
    }

    private function wasEditedByTheShop(Order $order): bool
    {
        return OrderHistoryQuery::create()
            ->filterByOrderId($order->getId())
            ->filterByEventType(OrderHistoryEventType::ORDER_EDITED->value)
            ->exists();
    }

    /**
     * Whether the cart is still the one the order was placed from, paid another way or not.
     */
    private function isTheSamePurchase(Order $unpaidOrder, Cart $cart, OrderPaymentRequest $request, PaymentComposition $composition): bool
    {
        foreach (array_unique([$request->customerPaymentMethodId, null]) as $customerPaymentMethodId) {
            if ($this->orderFingerprint->matches(
                $unpaidOrder,
                $cart,
                $request->deliveryModuleId,
                (int) $unpaidOrder->getPaymentModuleId(),
                $request->currency?->getId(),
                $customerPaymentMethodId,
                $composition,
            )) {
                return true;
            }
        }

        return false;
    }

    /**
     * An order the shop edited is not replaced by a new one, which would take the prices of the cart
     * and lose the edit. Its module is asked again when it wrote no reference on the order: there is
     * then none a second attempt could overwrite, which is what supportsPaymentRetry() warns about.
     */
    private function mayAnEditedOrderBePresentedAgain(Order $unpaidOrder, OrderPaymentRequest $request): bool
    {
        return (int) $unpaidOrder->getPaymentModuleId() === $request->paymentModuleId
            && ($unpaidOrder->getPaymentModuleInstance()->supportsPaymentRetry() || '' === (string) $unpaidOrder->getTransactionRef())
            && !$this->orderPaymentPartSettlement->wasRefundedWhileHoldingInstantParts($unpaidOrder);
    }

    /**
     * The order exists and was announced: only the payment module is asked again.
     *
     * ORDER_PAY is not raised, so nothing is written and ORDER_BEFORE_PAYMENT — the
     * confirmation e-mail and the shop notification — does not go out a second time.
     * MODULE_PAY is the same event the placement raises, so a stored payment method
     * chosen on the cart pays this attempt the way it paid the first.
     */
    private function payAgain(Order $unpaidOrder, Cart $cart, PaymentComposition $composition): OrderPaymentOutcome
    {
        // ORDER_PAY is not raised, so the refusal Action\Order::create makes for a new
        // placement is not reached: a group shut out of the module since the order was
        // written is refused here, before the module is asked again.
        $this->customerGroupPaymentPolicy->refuseUnlessAllowedForCart((int) $unpaidOrder->getPaymentModuleId(), $cart);

        // The order may have moved since its buyer confirmed it, while the payment step shows the cart.
        $this->raisedOrderTotalGuard?->refuseToChargeMoreThanShown($unpaidOrder, $cart, $composition);

        $this->unpaidOrderCoupons?->takeAwayFrom($cart);

        $payEvent = new OrderPaymentEvent($unpaidOrder);

        $this->paymentCartContext->within(
            $cart,
            fn () => $this->dispatcher->dispatch($payEvent, TheliaEvents::MODULE_PAY),
        );

        return new OrderPaymentOutcome($unpaidOrder, $payEvent->hasResponse() ? $payEvent->getResponse() : null);
    }

    /**
     * The shop's answer to "may this cart be ordered without an account", asked again at
     * the last moment.
     *
     * It was asked once, when the buyer said they had no account, and the cart has been
     * open to changes ever since: a product that requires an account can be added after
     * the identification, and the shop can turn the setting off between the two. This is
     * the point every path goes through — the front controller, the API and anything a
     * module calls — because it is the one that raises ORDER_PAY. Asking in
     * CheckoutValidationService instead would leave out every caller that pays without
     * validating first.
     *
     * The customer comes from the cart rather than from the session: the API is
     * stateless, and the cart is what the order is about to be built from.
     *
     * @throws GuestCheckoutNotAllowedException
     * @throws PropelException
     */
    private function refuseAGuestTheShopNoLongerAllows(Cart $cart): void
    {
        $customer = $cart->getCustomer();

        if (!$customer instanceof Customer || !$customer->isGuest()) {
            return;
        }

        if ($this->guestCheckoutPolicy->isGuestCheckoutAllowedForCart($cart)) {
            return;
        }

        throw new GuestCheckoutNotAllowedException('This order can no longer be placed without an account. Please sign in or create one.');
    }

    /**
     * The hourly allowance of payments with a stored method, asked before anything is
     * written: MODULE_PAY only spends it once the order it pays exists, and a customer
     * over the limit refused there would be left with an unpaid order, and the previous
     * one cancelled, for nothing. Nothing is spent here — StoredPaymentMethodPayment::pay()
     * still spends the slot when the provider is actually asked.
     *
     * Asked here, when the buyer pays, and nowhere earlier: the steps of the tunnel are
     * read by every page that shows the progression and by the validation of the API,
     * and a limit on paying is not something the cart is missing. An attempt that
     * presents the unpaid order again is not asked either: it writes nothing, and pay()
     * refuses it before the provider is called.
     *
     * The method is read off the cart, not off the request: MODULE_PAY pays with the one
     * the cart names, and a caller that left it out of the request would otherwise get
     * its order written before being refused.
     *
     * Only a placement MODULE_PAY will pay with the stored method is asked: one the
     * instant means pay in full never reaches the module that keeps the method, and a
     * method that can no longer pay (expired, forgotten, of another module, or kept by a
     * module that no longer offers stored methods) leaves the order to be paid with a new
     * one. Neither spends a slot, so neither is refused.
     *
     * @throws StoredMethodPaymentRateLimitedException
     */
    private function refuseAStoredMethodPaymentOverTheAllowance(Cart $cart, int $paymentModuleId, PaymentComposition $composition): void
    {
        if ($this->isPaidByInstantPartsOnly($composition)) {
            return;
        }

        $paymentModule = $this->paymentModuleInstance($paymentModuleId);

        if (null === $paymentModule || null === $this->storedPaymentMethodPayment->usableMethodChosenOn($cart, $paymentModule, $paymentModuleId)) {
            return;
        }

        if ($this->storedPaymentMethodPayment->customerHasExhaustedTheirAllowance((int) $cart->getCustomerId())) {
            throw new StoredMethodPaymentRateLimitedException();
        }
    }

    /**
     * The instance MODULE_PAY calls (see Action\Module::pay()). A module that cannot be
     * resolved is not asked to pay with a stored method either: there is nothing to refuse.
     */
    private function paymentModuleInstance(int $paymentModuleId): ?PaymentModuleInterface
    {
        try {
            return ModuleQuery::create()->findPk($paymentModuleId)?->getPaymentModuleInstance($this->container);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    private function isPaidByInstantPartsOnly(PaymentComposition $composition): bool
    {
        if ($composition->isEmpty()) {
            return false;
        }

        foreach ($composition->parts as $part) {
            if (!$part->isInstant) {
                return false;
            }
        }

        return true;
    }

    /**
     * Take back an order whose payment did not go through.
     *
     * Two things entitle a caller to it, and the second one exists because of the first:
     * being the customer the order names, or holding a tracking token issued for that
     * very order. A guest is put out of the session the moment the order is placed —
     * before the payment module is even called, so that the next person on the browser
     * does not inherit an identity nobody signed into — so the buyer coming back from a
     * failed payment has no session left to be recognised by. The token is what they do
     * have, and it is signed, order-specific and expiring.
     *
     * @throws PropelException|\InvalidArgumentException
     */
    public function cancel(int $orderId, ?string $guestOrderToken = null): Order
    {
        $failedOrder = OrderQuery::create()->findPk($orderId);

        if (null === $failedOrder) {
            throw new \InvalidArgumentException('Order not found');
        }

        if (!$this->mayCancel($failedOrder, $guestOrderToken)) {
            throw new \InvalidArgumentException(Translator::getInstance()->trans('Received failed order id does not belong to the current customer'));
        }

        // Only an order still waiting for its payment is a failed payment. Past that,
        // "cancel" is a back-office decision with money already moved behind it, and this
        // entry point is reachable by whoever holds a tracking token — a guest coming
        // back from a payment page that did not go through. Without this, that token
        // cancelled a paid, or shipped, or already refunded order. An authorized order on
        // hold for capture reads as not paid, yet its payment went through.
        if (!$failedOrder->isNotPaid() || $failedOrder->isPaymentSecured()) {
            throw $this->noLongerWaitingForItsPayment();
        }

        $failedOrder->setCancelled($this->dispatcher);
        $failedOrder->reload();

        if (!$failedOrder->isCancelled()) {
            // Paid between the check above and the cancellation: the answer is the one above.
            throw $this->noLongerWaitingForItsPayment();
        }

        return $failedOrder;
    }

    private function noLongerWaitingForItsPayment(): \InvalidArgumentException
    {
        return new \InvalidArgumentException(Translator::getInstance()->trans('This order is no longer waiting for its payment and cannot be cancelled here.'));
    }

    private function mayCancel(Order $failedOrder, ?string $guestOrderToken): bool
    {
        $customer = $this->securityContext->getCustomerUser();

        if ($customer instanceof Customer) {
            return $failedOrder->getCustomerId() === $customer->getId();
        }

        if (null === $guestOrderToken || '' === $guestOrderToken) {
            return false;
        }

        // Spent before the token is checked, so a caller pays the same whether or not the
        // token it sent turns out to be one this shop issued.
        if (!$this->guestOrderAccessLimiter->allows($guestOrderToken)) {
            return false;
        }

        // The token has to name this order and no other: one issued for an order of the
        // caller's own would otherwise cancel anybody's.
        return $this->guestOrderAccessService->findOrderForToken($guestOrderToken)?->getId() === $failedOrder->getId();
    }
}
