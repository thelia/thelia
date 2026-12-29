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

namespace Thelia\Tests\Integration\Domain\Cart;

use Symfony\Component\HttpFoundation\RequestStack;
use Thelia\Core\Event\Customer\CustomerLoginEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Model\CartItemQuery;
use Thelia\Model\CartQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Tests\Integration\Domain\Promotion\ActionIntegrationPromotionTestCase;

/**
 * A customer who signs in with an empty cart, fills it, signs out and signs in again finds
 * what they put in it: the cart written at the sign-in carries the token of its cookie.
 */
final class CartOfASignedInCustomerTest extends ActionIntegrationPromotionTestCase
{
    private string $cookieName;

    protected function setUp(): void
    {
        parent::setUp();

        ConfigQuery::write('cart.use_persistent_cookie', '1');
        $this->cookieName = (string) ConfigQuery::read('cart.cookie_name', 'thelia_cart');
        $this->session()->setSessionCart(null);
        $this->session()->remove('cart_use_cookie');
        $this->getService(RequestStack::class)->getMainRequest()?->cookies->remove($this->cookieName);
    }

    protected function tearDown(): void
    {
        $this->session()->setCustomerUser(null);
        $this->session()->setSessionCart(null);
        $this->session()->remove('cart_use_cookie');
        $this->getService(RequestStack::class)->getMainRequest()?->cookies->remove($this->cookieName);

        parent::tearDown();
    }

    public function testTheCartWrittenAtTheSignInCarriesTheTokenOfItsCookie(): void
    {
        $customer = $this->factory->customer($this->factory->customerTitle());

        $this->dispatch(new CustomerLoginEvent($customer), TheliaEvents::CUSTOMER_LOGIN);

        $cart = CartQuery::create()->filterByCustomerId($customer->getId())->findOne();
        self::assertNotNull($cart, 'the sign-in writes the cart of the customer');
        self::assertNotEmpty($cart->getToken(), 'a cart with no token is found by no cookie');
        self::assertSame($cart->getToken(), $this->session()->get('cart_use_cookie'), 'the response gives the browser the cookie of this cart');
    }

    public function testACustomerWhoSignsOutAndBackInFindsTheProductTheyAdded(): void
    {
        $customer = $this->factory->customer($this->factory->customerTitle());
        $product = $this->product(['basePrice' => 20.0]);

        $this->dispatch(new CustomerLoginEvent($customer), TheliaEvents::CUSTOMER_LOGIN);
        $this->addItem($this->session()->getSessionCart($this->dispatcher), $product);
        $token = (string) CartQuery::create()->filterByCustomerId($customer->getId())->findOne()?->getToken();

        // Sign out: the session forgets the customer and the cart, the browser keeps the cookie.
        $this->session()->setCustomerUser(null);
        $this->session()->setSessionCart(null);
        $this->session()->remove('cart_use_cookie');
        $this->getService(RequestStack::class)->getMainRequest()?->cookies->set($this->cookieName, $token);

        $this->dispatch(new CustomerLoginEvent($customer), TheliaEvents::CUSTOMER_LOGIN);

        $cart = $this->session()->getSessionCart($this->dispatcher);
        self::assertSame(
            [(int) $product->getId()],
            array_map(intval(...), CartItemQuery::create()->filterByCartId($cart->getId())->select(['ProductId'])->find()->getData()),
            'the cart of the customer holds the product added before signing out',
        );
    }
}
