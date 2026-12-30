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

use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\Cart\CartEvent;
use Thelia\Core\Event\Coupon\CouponConsumeEvent;
use Thelia\Core\Event\DefaultActionEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Domain\Order\OrderFacade;
use Thelia\Domain\Promotion\Coupon\Service\CouponManager;
use Thelia\Domain\Shipping\Service\PostageHandler;
use Thelia\Log\Tlog;
use Thelia\Model\Cart;
use Thelia\Model\OrderApprovalRequestQuery;
use Thelia\Model\OrderCouponQuery;

/**
 * The codes a buyer placed an order with, given back to their session when they come back to pay it.
 *
 * Placing an order takes the codes out of the session. The cart of an order left unpaid is still the
 * one the buyer pays, and without its codes it would be paid at the full price.
 */
final readonly class UnpaidOrderCoupons
{
    /** Session key: the order the codes were given back for and those codes, `{order_id: int, codes: list<string>}`. */
    public const string GIVEN_BACK_SESSION_KEY = 'thelia.checkout.coupons_given_back';

    public function __construct(
        private RequestStack $requestStack,
        private OrderFacade $orderFacade,
        private EventDispatcherInterface $dispatcher,
        private CouponManager $couponManager,
        private PostageHandler $postageHandler,
    ) {
    }

    /**
     * Once per order and per session, so that a buyer who takes a code off is not given it again. A code
     * that can no longer be used stays out, as it would if the buyer typed it.
     */
    public function giveBackTo(Cart $cart): void
    {
        $session = $this->sessionHolding($cart);

        if (null === $session || [] !== ($session->getConsumedCoupons() ?? [])) {
            return;
        }

        $order = $this->orderFacade->findUnpaidOrderOf($cart);

        // The discount of an approved order is frozen with its request, not priced from its codes.
        if (null === $order
            || ($session->get(self::GIVEN_BACK_SESSION_KEY)['order_id'] ?? null) === (int) $order->getId()
            || OrderApprovalRequestQuery::create()->filterByOrderId($order->getId())->exists()) {
            return;
        }

        $codes = array_values(array_filter(array_map(
            strval(...),
            OrderCouponQuery::create()->filterByOrderId($order->getId())->orderById()->select('Code')->find()->getData(),
        ), static fn (string $code): bool => '' !== $code));

        if ([] === $codes) {
            return;
        }

        $session->set(self::GIVEN_BACK_SESSION_KEY, ['order_id' => (int) $order->getId(), 'codes' => $codes]);

        foreach ($codes as $code) {
            try {
                $this->dispatcher->dispatch(new CouponConsumeEvent($code), TheliaEvents::COUPON_CONSUME);
            } catch (\Exception $refusal) {
                Tlog::getInstance()->info(\sprintf('Coupon %s of the unpaid order %s is not given back: %s', $code, $order->getRef(), $refusal->getMessage()));
            }
        }

        // A line a code offers left the cart with it: it is back before the cart is compared with its order.
        $this->dispatcher->dispatch(new CartEvent($cart), TheliaEvents::CART_LINES_REPRICED);
        $cart->clearCartItems();

        // The listeners write on the cart of the session, which may be another instance.
        $sessionCart = $session->getSessionCart($this->dispatcher);

        // The carrier may have been quoted again while the codes were out of the session.
        if ($this->couponManager->isCouponRemovingPostage($sessionCart)) {
            $this->postageHandler->handlePostageOnCart($sessionCart);
            $sessionCart = $session->getSessionCart($this->dispatcher);
            $cart
                ->setPostage($sessionCart->getPostage())
                ->setPostageTax($sessionCart->getPostageTax())
                ->setPostageTaxRuleTitle($sessionCart->getPostageTaxRuleTitle());
        }

        $cart->setDiscount($sessionCart->getDiscount());
    }

    /**
     * The order is about to be presented to its payment module again: its codes leave the session, as they
     * do when an order is placed, and are given back if the buyer has to try once more. Before the module
     * is asked, which may take the cart out of the session.
     *
     * The cart of a quote or of an approved request holds no code: those of the session wait there for
     * the ordinary cart that was set aside.
     */
    public function takeAwayFrom(Cart $cart): void
    {
        $session = $this->sessionHolding($cart);

        if (null === $session || [] === ($session->getConsumedCoupons() ?? [])
            || null !== $cart->getQuoteId() || null !== $cart->getOrderApprovalRequestId()) {
            return;
        }

        $this->dispatcher->dispatch(new DefaultActionEvent(), TheliaEvents::COUPON_CLEAR_ALL);
        $session->remove(self::GIVEN_BACK_SESSION_KEY);
    }

    private function sessionHolding(Cart $cart): ?Session
    {
        $request = $this->requestStack->getMainRequest();
        $session = true === $request?->hasSession() ? $request->getSession() : null;

        return $session instanceof Session && null !== $cart->getId() && (int) $session->get(Session::SESSION_CART_ID_NAME) === (int) $cart->getId()
            ? $session
            : null;
    }
}
