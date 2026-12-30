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

namespace Thelia\Tests\Integration\OrderApproval;

use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\RequestStack;
use Thelia\Core\Event\Cart\CartRestoreEvent;
use Thelia\Core\Event\DefaultActionEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Domain\Quote\Cart\QuoteCartSwitcher;
use Thelia\Model\Cart;
use Thelia\Model\CartItemQuery;
use Thelia\Model\CartQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Customer;
use Thelia\Model\Map\CartTableMap;
use Thelia\Model\OrderStatus;

/**
 * The cart rebuilt from an accepted request takes the place of the cart of the buyer in the session,
 * in the currency it was approved in, and gives it back once it is paid.
 */
final class OrderApprovalCartInSessionTest extends OrderApprovalTestCase
{
    public function testTheSessionFollowsTheCurrencyTheOrderWasApprovedIn(): void
    {
        $dollar = $this->fixtures->currency(['code' => 'XTS', 'symbol' => 'X', 'rate' => 1.2, 'byDefault' => 0]);
        [$buyer, $approver] = $this->buyerAndApprover();
        $request = $this->submit($this->readyCart($buyer, '300', $dollar), $buyer);
        $this->accept($request, $approver);
        $session = $this->sessionOf($buyer);
        $session->setCurrency($this->fixtures->currency());

        self::assertTrue($this->switcher()->putInSession($this->resume($request, $buyer), $session));

        self::assertSame($dollar->getId(), $session->getCurrency()?->getId());
    }

    public function testTheCartTheBuyerFilledWhileWaitingComesBackOnceTheApprovedOrderIsPaid(): void
    {
        [$buyer, $rebuilt, $own, $session] = $this->rebuiltCartOverTheCartOfTheBuyer();

        self::assertTrue($this->switcher()->putInSession($rebuilt, $session));
        self::assertSame($rebuilt->getId(), $session->get(Session::SESSION_CART_ID_NAME));

        $this->fixtures->order($buyer, ['statusCode' => OrderStatus::CODE_PAID])->setCartId($rebuilt->getId())->save($this->getPropelConnection());

        self::assertSame($own->getId(), $session->getSessionCart($this->dispatcher)->getId());
    }

    public function testTheCartOfTheBuyerComesBackEvenAfterTheRebuiltCartWasChanged(): void
    {
        [, $rebuilt, $own, $session] = $this->rebuiltCartOverTheCartOfTheBuyer();
        $this->switcher()->putInSession($rebuilt, $session);
        // A cart that is changed no longer stands for its request.
        $this->reread($rebuilt)->setOrderApprovalRequestId(null)->save($this->getPropelConnection());

        $session->clearSessionCart($this->dispatcher);

        self::assertSame($own->getId(), $session->get(Session::SESSION_CART_ID_NAME));
    }

    public function testTheCartOfTheBuyerIsBackInTheSessionWhenTheySignOut(): void
    {
        [$buyer, $rebuilt, $own, $session] = $this->rebuiltCartOverTheCartOfTheBuyer();
        $this->switcher()->putInSession($rebuilt, $session);

        // Without the cart cookie, what the session holds is all the visitor keeps once signed out.
        $this->dispatcher->dispatch(new DefaultActionEvent(), TheliaEvents::CUSTOMER_LOGOUT);

        self::assertSame($own->getId(), $session->get(Session::SESSION_CART_ID_NAME));
        self::assertNull($session->getCustomerUser(), 'Signed out all the same.');
        self::assertNull($this->reread($rebuilt)->getSetAsideCartId());
    }

    /**
     * A new visit: the cookie names the approved cart, whose copy would be an ordinary cart at the prices
     * of the catalog.
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testTheApprovedCartNamedByTheCookieIsNeitherCopiedNorLost(bool $hasACartSetAside): void
    {
        [$buyer, $rebuilt, $own, $session] = $this->rebuiltCartOverTheCartOfTheBuyer();
        $lines = CartItemQuery::create()->filterByCartId($rebuilt->getId())->count();

        if ($hasACartSetAside) {
            $this->switcher()->putInSession($rebuilt, $session);
        }

        $session->remove(Session::SESSION_CART_ID_NAME);
        $this->getService(RequestStack::class)->getMainRequest()?->cookies->set(ConfigQuery::read('cart.cookie_name', 'thelia_cart'), (string) $rebuilt->getToken());
        $event = new CartRestoreEvent();
        $this->dispatcher->dispatch($event, TheliaEvents::CART_RESTORE_CURRENT);
        $restored = $event->getCart() ?? self::fail('No cart was restored.');

        self::assertNotNull(CartQuery::create()->findPk($rebuilt->getId()), 'The approved cart is still there.');
        self::assertSame($lines, CartItemQuery::create()->filterByCartId($rebuilt->getId())->count());
        self::assertNotNull($this->reread($rebuilt)->getOrderApprovalRequestId());
        self::assertNotSame($rebuilt->getId(), $restored->getId());
        self::assertSame($buyer->getId(), $restored->getCustomerId());

        if ($hasACartSetAside) {
            self::assertSame($own->getId(), $restored->getId());
        } else {
            self::assertSame(0, $restored->countCartItems(), 'No copy at the prices of the catalog.');
        }
    }

    public function testTheCartOfAnApprovedOrderIsNeverTheOneSetAside(): void
    {
        [$buyer, $rebuilt, , $session] = $this->rebuiltCartOverTheCartOfTheBuyer();
        $request = $this->submit($this->readyCart($buyer, '400'), $buyer);
        $this->accept($request, $this->buyerOf($request->getCompany(), 'approver'));
        $session->setSessionCart($rebuilt);

        $other = $this->resume($request, $buyer);
        $this->switcher()->putInSession($other, $session);

        self::assertNull($this->reread($other)->getSetAsideCartId());
    }

    /**
     * @return array{0: Customer, 1: Cart, 2: Cart, 3: Session} the buyer, the cart rebuilt from the request, their own cart, the session holding it
     */
    private function rebuiltCartOverTheCartOfTheBuyer(): array
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $request = $this->submit($this->readyCart($buyer, '300'), $buyer);
        $this->accept($request, $approver);
        $session = $this->sessionOf($buyer);
        $own = $this->cartOf($buyer, '15');
        $session->setSessionCart($own);

        return [$buyer, $this->resume($request, $buyer), $own, $session];
    }

    private function sessionOf(Customer $buyer): Session
    {
        $session = $this->getService(RequestStack::class)->getMainRequest()?->getSession();
        self::assertInstanceOf(Session::class, $session);
        $session->setCustomerUser($buyer);

        return $session;
    }

    private function switcher(): QuoteCartSwitcher
    {
        return $this->getService(QuoteCartSwitcher::class);
    }

    private function reread(Cart $cart): Cart
    {
        CartTableMap::clearInstancePool();

        return CartQuery::create()->findPk($cart->getId()) ?? self::fail('The cart is gone.');
    }
}
