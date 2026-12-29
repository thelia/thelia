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
use Thelia\Domain\Checkout\DTO\OrderPaymentOutcome;
use Thelia\Domain\Checkout\Exception\OrderApprovalRequestedException;
use Thelia\Domain\Order\OrderFacade;
use Thelia\Domain\Order\Service\OrderFingerprint;
use Thelia\Domain\OrderApproval\OrderApprovalStatus;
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
 */
final readonly class RepeatedPlacement
{
    private const string SESSION_KEY = 'thelia.checkout.last_placement';

    private const int LIFETIME_SECONDS = 60;

    public function __construct(
        private RequestStack $requestStack,
        private ConsentAnswerStoreInterface $consentAnswers,
        private OrderFacade $orderFacade,
        private OrderFingerprint $orderFingerprint,
        private ClockInterface $clock,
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
     * @throws PropelException
     */
    public function isRepeated(Cart $cart): bool
    {
        return null !== $this->placementOf($cart) || null !== $this->approvalRequestOf($cart);
    }

    /**
     * What the payment module answered the first time, null when it had no page to show.
     *
     * @throws OrderApprovalRequestedException when the first request sent the order to an approver
     * @throws PropelException
     */
    public function answerTo(Cart $cart): ?Response
    {
        $approvalRequest = $this->approvalRequestOf($cart);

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
     * @return array{cart: string, order_id: int, at: int, response: array{status: int, location: string|null, content_type: string|null, content: string}|null}|null
     *
     * @throws PropelException
     */
    private function placementOf(Cart $cart): ?array
    {
        $placement = $this->session()?->get(self::SESSION_KEY);

        if (!\is_array($placement)
            || $this->clock->now()->getTimestamp() - $placement['at'] > self::LIFETIME_SECONDS
            || [] !== $this->consentAnswers->answers()
            || $this->orderFacade->findUnpaidOrderOf($cart)?->getId() !== $placement['order_id']
            || $this->stateOf($cart) !== $placement['cart']
        ) {
            return null;
        }

        return $placement;
    }

    /**
     * Read off the rows: the placement leaves behind a cart, and lines, it changed through
     * other instances.
     *
     * @throws PropelException
     */
    private function stateOf(Cart $cart): string
    {
        $wasPooling = Propel::disableInstancePooling();

        try {
            $stored = CartQuery::create()->findPk($cart->getId()) ?? $cart;

            return $this->orderFingerprint->of(
                $stored,
                (int) $stored->getDeliveryModuleId(),
                (int) $stored->getPaymentModuleId(),
                null,
                $stored->getCustomerPaymentMethodId(),
            );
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
