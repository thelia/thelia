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

namespace Thelia\Tests\Integration\Action;

use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Contracts\EventDispatcher\Event;
use Thelia\Action\Coupon as CouponAction;
use Thelia\Core\Event\Cart\CartCreateEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Model\ConfigQuery;
use Thelia\Test\ActionIntegrationTestCase;

/**
 * Every page that shows the cart hands an empty one to a visitor who has none. That cart
 * lives in memory until something is put in it: it must not open a session, nor drop a
 * cart cookie the browser never had.
 */
final class CartOfAVisitorWithoutSessionTest extends ActionIntegrationTestCase
{
    public function testAnEmptyCartOpensNoSessionAndDropsNoCookie(): void
    {
        $session = $this->sessionOfTheMainRequest();

        $this->dispatch(new CartCreateEvent(), TheliaEvents::CART_CREATE_NEW);

        self::assertFalse($session->isStarted(), 'an empty cart in memory must not open a session');
    }

    public function testAnEmptyCartDropsTheCartCookieTheBrowserSent(): void
    {
        $session = $this->sessionOfTheMainRequest();
        $this->mainRequest()->cookies->set(ConfigQuery::read('cart.cookie_name', 'thelia_cart'), 'token-of-a-cart-gone');

        $this->dispatch(new CartCreateEvent(), TheliaEvents::CART_CREATE_NEW);

        self::assertSame('', $session->get('cart_use_cookie'), 'the cookie of the cart replaced is dropped, as before');
    }

    public function testTheSessionCartOfAVisitorWithoutSessionIsAnEmptyCartInMemory(): void
    {
        $session = $this->sessionOfTheMainRequest();

        $cart = $session->getSessionCart($this->dispatcher);

        self::assertTrue($cart->isNew());
        self::assertFalse($session->isStarted(), 'reading the cart of a visitor who has none must not open a session');
    }

    /**
     * The coupon action used to skip a request whose session was not started, to leave API
     * calls and console commands alone. A page of the shop whose session is not started yet is
     * none of them: its promotions are priced as they were when every page started one.
     */
    public function testThePromotionsArePricedOnAPageWhoseSessionIsNotStartedYet(): void
    {
        $session = $this->sessionOfTheMainRequest();

        $this->getService(CouponAction::class)->updateOrderDiscount(new Event(), TheliaEvents::CART_ADDITEM, $this->dispatcher);

        self::assertTrue($session->has('thelia.coupon.discount_priced_for'), 'the discount of the cart must have been priced');
    }

    private function sessionOfTheMainRequest(): Session
    {
        $session = new Session(new MockArraySessionStorage());
        $session->setBrowserSentCookie(false);
        $session->markUsable();
        $this->mainRequest()->setSession($session);
        Session::forgetTransientCart();

        return $session;
    }

    private function mainRequest(): \Symfony\Component\HttpFoundation\Request
    {
        $request = $this->getService(RequestStack::class)->getMainRequest();
        self::assertNotNull($request);

        return $request;
    }
}
