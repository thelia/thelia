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

use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Exception\PropelException;
use Propel\Runtime\Propel;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Domain\Checkout\DTO\OrderPaymentOutcome;
use Thelia\Domain\Checkout\Exception\OrderApprovalRequestedException;
use Thelia\Domain\Order\OrderFacade;
use Thelia\Domain\Order\Service\OrderFingerprint;
use Thelia\Domain\OrderApproval\OrderApprovalStatus;
use Thelia\Domain\Payment\Exception\PaymentCompositionRefusedException;
use Thelia\Domain\Payment\OrderPaymentComposer;
use Thelia\Model\Cart;
use Thelia\Model\CartItemQuery;
use Thelia\Model\CartQuery;
use Thelia\Model\OrderApprovalRequest;
use Thelia\Model\OrderApprovalRequestQuery;

/**
 * The order button clicked twice: the browser drops the answer to the first request and shows
 * the one to the second, which finds a cart already ordered and its consents used up.
 *
 * The second request is given the answer of the first. It is the same request when the order of
 * the first still waits for its payment, the cart says what it said, no consent was answered
 * since, and it comes within a minute: later, the buyer is back from the payment page and pays again.
 * A page the module answered itself, rather than a redirection, is given again for a few seconds only.
 *
 * The cart of a quote paid on the spot leaves the session to the cart set aside for it: the second
 * request then comes with that other cart, and is answered for a few seconds too.
 */
final readonly class RepeatedPlacement
{
    private const string SESSION_KEY = 'thelia.checkout.last_placement';

    private const string APPROVAL_SESSION_KEY = 'thelia.checkout.last_approval_request';

    private const int LIFETIME_SECONDS = 60;

    /**
     * A page of the payment module may be an error it had for a moment: it is only given again to a
     * request that was already on its way, and the module is asked again after that.
     */
    private const int PAGE_LIFETIME_SECONDS = 5;

    /**
     * A buyer who really orders the cart that was set aside has read the confirmation of the first
     * order and gone through the checkout again: only a request already on its way comes this soon.
     */
    private const int SET_ASIDE_LIFETIME_SECONDS = 5;

    public function __construct(
        private RequestStack $requestStack,
        private ConsentAnswerStoreInterface $consentAnswers,
        private OrderFacade $orderFacade,
        private OrderFingerprint $orderFingerprint,
        private ClockInterface $clock,
        private OrderPaymentComposer $orderPaymentComposer,
    ) {
    }

    /**
     * @throws PropelException
     */
    public function remember(Cart $cart, OrderPaymentOutcome $outcome): void
    {
        $response = $outcome->paymentResponse;
        $content = $response?->getContent();

        // A streamed answer cannot be given twice.
        if (null === $outcome->placedOrder->getId() || false === $content) {
            $this->session()?->remove(self::SESSION_KEY);

            return;
        }

        $this->session()?->set(self::SESSION_KEY, [
            'cart' => $this->stateOf($cart),
            'order_id' => (int) $outcome->placedOrder->getId(),
            'set_aside_cart_id' => $this->setAsideCartIdOf($cart),
            'at' => $this->clock->now()->getTimestamp(),
            'response' => null === $response ? null : [
                'status' => $response->getStatusCode(),
                'location' => $response->isRedirection() ? $response->headers->get('Location') : null,
                'content_type' => $response->headers->get('Content-Type'),
                'content' => $content,
            ],
        ]);
    }

    /**
     * The cart was sent to an approver, and when it took the place of another one (a quote), that
     * other cart is back in the session: the second click comes with it, and would order it.
     *
     * @throws PropelException
     */
    public function rememberApprovalRequest(OrderApprovalRequest $request): void
    {
        $session = $this->session();
        $cartId = $session?->get(Session::SESSION_CART_ID_NAME);
        $cart = null === $cartId ? null : CartQuery::create()->findPk($cartId);

        if (null === $cart) {
            return;
        }

        $session->set(self::APPROVAL_SESSION_KEY, [
            'request_id' => (int) $request->getId(),
            'cart_id' => (int) $cart->getId(),
            'cart' => $this->stateOf($cart),
            'consents' => $this->consentAnswers->all(),
            'at' => $this->clock->now()->getTimestamp(),
        ]);
    }

    /**
     * @throws PropelException
     */
    public function isRepeated(Cart $cart): bool
    {
        return null !== $this->placementOf($cart) || null !== $this->approvalRequestAnswering($cart);
    }

    /**
     * What the payment module answered the first time, null when it had no page to show.
     *
     * @throws OrderApprovalRequestedException when the first request sent the order to an approver
     * @throws PropelException
     */
    public function answerTo(Cart $cart): ?Response
    {
        $approvalRequest = $this->approvalRequestAnswering($cart);

        if (null !== $approvalRequest) {
            throw new OrderApprovalRequestedException($approvalRequest);
        }

        $response = $this->placementOf($cart)['response'] ?? null;

        if (null === $response) {
            return null;
        }

        if (null !== $response['location']) {
            return new RedirectResponse($response['location'], $response['status']);
        }

        return new Response($response['content'], $response['status'], array_filter(['Content-Type' => $response['content_type']]));
    }

    /**
     * The request for approval this cart was frozen in a moment ago. The cart was emptied then,
     * and the request does not name it: it is the last one of the buyer, made after the cart was.
     *
     * @throws PropelException
     */
    public function approvalRequestOf(Cart $cart): ?OrderApprovalRequest
    {
        if (null === $cart->getCustomerId() || null === $cart->getCreatedAt() || CartItemQuery::create()->filterByCartId($cart->getId())->exists()) {
            return null;
        }

        $aMomentAgo = $this->clock->now()->modify(\sprintf('-%d seconds', self::LIFETIME_SECONDS));

        return OrderApprovalRequestQuery::create()
            ->filterByCustomerId($cart->getCustomerId())
            ->filterByStatus(OrderApprovalStatus::Pending->value)
            ->filterByCreatedAt(max($aMomentAgo, $cart->getCreatedAt()), Criteria::GREATER_EQUAL)
            ->orderById(Criteria::DESC)
            ->findOne();
    }

    /**
     * @throws PropelException
     */
    private function approvalRequestAnswering(Cart $cart): ?OrderApprovalRequest
    {
        $frozenFromThisCart = $this->approvalRequestOf($cart);

        if (null !== $frozenFromThisCart) {
            return $frozenFromThisCart;
        }

        $remembered = $this->session()?->get(self::APPROVAL_SESSION_KEY);

        if (!\is_array($remembered)
            || $this->clock->now()->getTimestamp() - $remembered['at'] > self::LIFETIME_SECONDS
            || $remembered['cart_id'] !== (int) $cart->getId()
            || $remembered['consents'] !== $this->consentAnswers->all()
            || $this->stateOf($cart) !== $remembered['cart']
        ) {
            return null;
        }

        return OrderApprovalRequestQuery::create()
            ->filterById($remembered['request_id'])
            ->filterByStatus(OrderApprovalStatus::Pending->value)
            ->findOne();
    }

    /**
     * @return array{cart: string, order_id: int, set_aside_cart_id: int|null, at: int, response: array{status: int, location: string|null, content_type: string|null, content: string}|null}|null
     *
     * @throws PropelException
     */
    private function placementOf(Cart $cart): ?array
    {
        $placement = $this->session()?->get(self::SESSION_KEY);

        if (\is_array($placement) && $this->comesFromTheCartSetAside($cart, $placement)) {
            return $placement;
        }

        if (!\is_array($placement)
            || $this->clock->now()->getTimestamp() - $placement['at'] > (null === $placement['response'] || null !== $placement['response']['location'] ? self::LIFETIME_SECONDS : self::PAGE_LIFETIME_SECONDS)
            || [] !== $this->consentAnswers->answers()
            || $this->orderFacade->findUnpaidOrderOf($cart)?->getId() !== $placement['order_id']
            || $this->stateOf($cart) !== $placement['cart']
        ) {
            return null;
        }

        return $placement;
    }

    /**
     * @param array{set_aside_cart_id: int|null, at: int, ...} $placement
     */
    private function comesFromTheCartSetAside(Cart $cart, array $placement): bool
    {
        return null !== $placement['set_aside_cart_id']
            && $placement['set_aside_cart_id'] === (int) $cart->getId()
            && $this->clock->now()->getTimestamp() - $placement['at'] <= self::SET_ASIDE_LIFETIME_SECONDS
            && [] === $this->consentAnswers->answers();
    }

    /**
     * The cart the session goes back to once the ordered one is paid: still named by the ordered cart,
     * or already in the session when the payment had it read.
     *
     * @throws PropelException
     */
    private function setAsideCartIdOf(Cart $orderedCart): ?int
    {
        $sessionCartId = $this->session()?->get(Session::SESSION_CART_ID_NAME);

        if (null !== $sessionCartId && (int) $sessionCartId !== (int) $orderedCart->getId()) {
            return (int) $sessionCartId;
        }

        $setAsideCartId = CartQuery::create()->filterById($orderedCart->getId())->select(['SetAsideCartId'])->findOne();

        return null === $setAsideCartId ? null : (int) $setAsideCartId;
    }

    /**
     * Read off the rows: the placement leaves behind a cart, and lines, it changed through
     * other instances. A gift card taken since is another way to pay, so the split of the payment is
     * part of the state, one that cannot be made included.
     *
     * @throws PropelException
     */
    private function stateOf(Cart $cart): string
    {
        $wasPooling = Propel::disableInstancePooling();

        try {
            $stored = CartQuery::create()->findPk($cart->getId()) ?? $cart;

            try {
                $composition = $this->orderPaymentComposer->composeForCart($stored, (int) $stored->getPaymentModuleId());
                $refusal = '';
            } catch (PaymentCompositionRefusedException $refused) {
                $composition = null;
                $refusal = $refused->getMessage();
            }

            return $this->orderFingerprint->of(
                $stored,
                (int) $stored->getDeliveryModuleId(),
                (int) $stored->getPaymentModuleId(),
                null,
                $stored->getCustomerPaymentMethodId(),
                $composition,
            ).$refusal;
        } finally {
            if ($wasPooling) {
                Propel::enableInstancePooling();
            }
        }
    }

    private function session(): ?SessionInterface
    {
        $request = $this->requestStack->getMainRequest();

        return null !== $request && $request->hasSession() ? $request->getSession() : null;
    }
}
