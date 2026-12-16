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

namespace Thelia\Tests\Integration\Core\Security;

use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Thelia\Core\HttpFoundation\Request;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Core\HttpFoundation\Session\SessionFactory;
use Thelia\Core\HttpFoundation\Session\SessionManager;
use Thelia\Core\Security\Authentication\CustomerTokenAuthenticator;
use Thelia\Core\Security\Token\CookieTokenProvider;
use Thelia\Core\Security\Token\TokenFingerprint;
use Thelia\Core\Security\Token\TokenProvider;
use Thelia\Domain\Admin\TwoFactor\AdminTwoFactorManager;
use Thelia\Domain\Admin\TwoFactor\TwoFactorChallenge;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Customer;
use Thelia\Model\CustomerQuery;
use Thelia\Model\Map\CustomerTableMap;
use Thelia\Test\IntegrationTestCase;

/**
 * The remember-me cookie of a customer issued before 3.5.0 carries a uniqid(), and the
 * 3.5.0 update keeps its fingerprint so the customer stays signed in. Such a token can be
 * found again from its fingerprint, so it opens the account once and is then replaced.
 */
final class RememberMeCookieIssuedBefore350Test extends IntegrationTestCase
{
    /** @var list<array{name: string, value: string}> */
    private array $sentCookies = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->sentCookies = [];
    }

    public function testACookieIssuedBefore350OpensTheAccountOnceAndIsReplaced(): void
    {
        $customer = $this->customer();
        $oldToken = uniqid('', true);
        // What the 3.5.0 update leaves in the row: the fingerprint of the token of the cookie.
        $customer->setRememberMeToken(TokenFingerprint::of($oldToken))->save();
        $oldCookie = $this->cookieFor($customer, $oldToken);

        $session = $this->signInWithCookie($oldCookie);

        self::assertSame($customer->getId(), $session->getCustomerUser()?->getId(), 'The cookie issued before 3.5.0 must still open the account.');

        self::assertCount(1, $this->sentCookies, 'A new remember-me cookie must be sent.');
        self::assertSame($this->cookieName(), $this->sentCookies[0]['name']);
        $newToken = (new TokenProvider())->decodeKey($this->sentCookies[0]['value'])['token'];
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $newToken);
        self::assertSame(TokenFingerprint::of($newToken), $this->storedToken($customer), 'The account must keep the fingerprint of the new token.');
        self::assertSame($customer->getId(), (new CustomerTokenAuthenticator($this->sentCookies[0]['value']))->getAuthentifiedUser()?->getId());

        self::assertNull($this->signInWithCookie($oldCookie)->getCustomerUser(), 'The cookie issued before 3.5.0 must open nothing once replaced.');
        self::assertSame(['name' => $this->cookieName(), 'value' => ''], $this->sentCookies[1] ?? null, 'The refused cookie must be cleared.');

        $this->expectException(\InvalidArgumentException::class);
        (new CustomerTokenAuthenticator($oldCookie))->getAuthentifiedUser();
    }

    public function testACookieIssuedBy350IsKeptAsItIs(): void
    {
        $customer = $this->customer();
        $cookie = (new TokenProvider())->encodeKey($customer);
        $stored = $this->storedToken($customer);

        $session = $this->signInWithCookie($cookie);

        self::assertSame($customer->getId(), $session->getCustomerUser()?->getId());
        self::assertSame([], $this->sentCookies);
        self::assertSame($stored, $this->storedToken($customer));
    }

    private function signInWithCookie(string $cookie): Session
    {
        CustomerTableMap::clearInstancePool();

        $request = Request::create('/', 'GET', [], [$this->cookieName() => $cookie]);
        $session = new Session(new MockArraySessionStorage());

        $this->sessionManager()->getRememberMeCustomer($request, $session, new EventDispatcher());

        return $session;
    }

    private function sessionManager(): SessionManager
    {
        $sentCookies = &$this->sentCookies;
        $cookies = new class($sentCookies) extends CookieTokenProvider {
            /** @param list<array{name: string, value: string}> $sentCookies */
            public function __construct(private array &$sentCookies)
            {
            }

            protected function sendCookie(string $cookieName, string $value, array $options): void
            {
                $this->sentCookies[] = ['name' => $cookieName, 'value' => $value];
            }
        };

        return new SessionManager(
            $this->getService(SessionFactory::class),
            $this->getService(AdminTwoFactorManager::class),
            $this->getService(TwoFactorChallenge::class),
            $cookies,
        );
    }

    private function customer(): Customer
    {
        $factory = $this->createFixtureFactory();

        return $factory->customer($factory->customerTitle());
    }

    private function cookieFor(Customer $customer, string $token): string
    {
        return base64_encode(\sprintf("%s\0%s\0%s", $customer->getUsername(), $token, $customer->getSerial()));
    }

    private function cookieName(): string
    {
        return (string) ConfigQuery::read('customer_remember_me_cookie_name', 'crmcn');
    }

    private function storedToken(Customer $customer): string
    {
        CustomerTableMap::clearInstancePool();

        return (string) CustomerQuery::create()->findPk($customer->getId())?->getRememberMeToken();
    }
}
