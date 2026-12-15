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

namespace Thelia\Tests\Http\Flexy;

use Symfony\Component\BrowserKit\Cookie;
use Thelia\Core\HttpFoundation\Session\SessionFactory;
use Thelia\Core\Security\Token\TokenProvider;
use Thelia\Model\ConfigQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;

/**
 * A visitor who only reads pages gets no session: no cookie is sent back, and the next page
 * is asked for without one, as the first was. A shared cache can serve both. The session
 * comes with the first thing worth keeping: a cart, a login.
 */
final class AnonymousVisitorSessionTest extends WebIntegrationTestCase
{
    public function testReadingPagesSendsNoCookie(): void
    {
        $this->assertPageRenders('/');

        self::assertSame([], $this->cookieNamesSentBack(), 'reading the home page must not hand the visitor a cookie');

        $this->assertPageRenders('/');

        self::assertSame([], $this->client->getRequest()->cookies->all(), 'the next page is asked for without a cookie');
        self::assertSame([], $this->cookieNamesSentBack());
    }

    public function testTheCartPageOpensTheSession(): void
    {
        $this->client->request('GET', '/checkout/cart');

        self::assertContains($this->sessionName(), $this->cookieNamesSentBack(), 'a cart is kept in a session');
    }

    public function testTheRememberMeCookieAloneStillSignsTheCustomerIn(): void
    {
        // Not createFixtureFactory(): the request it pushes would become the main request of
        // the page, the one the session is read from.
        $factory = new FixtureFactory($this->getPropelConnection());
        $customer = $factory->customer($factory->customerTitle());
        $cookieName = ConfigQuery::read('customer_remember_me_cookie_name', 'crmcn');

        $this->client->getCookieJar()->set(new Cookie($cookieName, (new TokenProvider())->encodeKey($customer)));
        $this->assertPageRenders('/');

        self::assertContains($this->sessionName(), $this->cookieNamesSentBack(), 'the customer the cookie names is signed in, in a session');
    }

    /**
     * @return list<string>
     */
    private function cookieNamesSentBack(): array
    {
        return array_values(array_unique(array_map(
            static fn ($cookie): string => $cookie->getName(),
            $this->client->getResponse()->headers->getCookies(),
        )));
    }

    private function sessionName(): string
    {
        return $this->getService(SessionFactory::class)->createSession()->getName();
    }
}
