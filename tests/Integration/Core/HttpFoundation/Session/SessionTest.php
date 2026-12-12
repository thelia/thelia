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

namespace Thelia\Tests\Integration\Core\HttpFoundation\Session;

use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Test\IntegrationTestCase;
use Thelia\Tools\TokenProvider;

final class SessionTest extends IntegrationTestCase
{
    public function testAuthenticatingACustomerRenewsTheSessionId(): void
    {
        $factory = $this->createFixtureFactory();
        $customer = $factory->customer($factory->customerTitle());

        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $session->set('cart.id', 42);
        $session->set(TokenProvider::SESSION_KEY, 'drawn-before-login');
        $anonymousId = $session->getId();

        $session->setCustomerUser($customer);

        self::assertNotSame($anonymousId, $session->getId(), 'the id the browser carried before login must not survive it');
        self::assertSame(42, $session->get('cart.id'), 'the session data follows the new id');
        self::assertNull($session->get(TokenProvider::SESSION_KEY), 'nor the form token drawn before it');

        $loggedInId = $session->getId();
        $session->set(TokenProvider::SESSION_KEY, 'drawn-after-login');
        $session->setCustomerUser($customer);

        self::assertSame($loggedInId, $session->getId(), 'refreshing the same user keeps the id');
        self::assertSame('drawn-after-login', $session->get(TokenProvider::SESSION_KEY), 'and the form token');
    }

    public function testAuthenticatingAnAdminRenewsTheSessionId(): void
    {
        $factory = $this->createFixtureFactory();
        $admin = $factory->admin();

        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $session->set(TokenProvider::SESSION_KEY, 'drawn-before-login');
        $anonymousId = $session->getId();

        $session->setAdminUser($admin);

        self::assertNotSame($anonymousId, $session->getId());
        self::assertNull($session->get(TokenProvider::SESSION_KEY), 'a form token known before the login signs nothing after it');

        $loggedInId = $session->getId();
        $session->set(TokenProvider::SESSION_KEY, 'drawn-after-login');
        $session->setAdminUser($admin);

        self::assertSame($loggedInId, $session->getId(), 'revalidating the same admin keeps the id');
        self::assertSame('drawn-after-login', $session->get(TokenProvider::SESSION_KEY), 'and the form tabs already open keep working');

        $session->clearAdminUser();
        $session->setAdminUser($factory->admin());

        self::assertNull($session->get(TokenProvider::SESSION_KEY), 'the next admin of the browser does not inherit the token of the previous one');
    }

    public function testACustomerLoggingInBesideASignedInAdminKeepsTheFormsOfTheBackOffice(): void
    {
        $factory = $this->createFixtureFactory();

        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $session->setAdminUser($factory->admin());
        $session->set(TokenProvider::SESSION_KEY, 'drawn-for-the-admin');

        $session->setCustomerUser($factory->customer($factory->customerTitle()));

        self::assertSame('drawn-for-the-admin', $session->get(TokenProvider::SESSION_KEY));
    }
}
