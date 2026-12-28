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

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\Customer\CustomerLoginEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Core\Security\Token\TokenProvider;
use Thelia\Domain\Customer\Service\PasswordResetService;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Customer;
use Thelia\Model\CustomerQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Tests\Support\RowsKeptInMemory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\Http\SeveralBrowsers;

/**
 * A customer who chooses a new password locks out whoever signed in with the old one: the
 * sessions open in other browsers end at their next request. The browser that makes the
 * change stays signed in.
 */
final class PasswordChangeEndsSessionsTest extends WebIntegrationTestCase
{
    use SeveralBrowsers;

    private const OLD_PASSWORD = 'The-old-password-1';
    private const NEW_PASSWORD = 'The-new-password-2';

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $factory = new FixtureFactory($this->getPropelConnection());
        $this->customer = $factory->customer($factory->customerTitle(), ['password' => self::OLD_PASSWORD]);
    }

    public function testTheOtherBrowserIsSignedOutAndTheOneThatChangesThePasswordIsNot(): void
    {
        $owner = $this->signedInBrowser();
        $other = $this->signedInBrowser();

        $this->changePasswordOnTheAccountPage($owner);

        self::assertFalse($this->isSignedIn($other), 'The session opened with the former password ends.');
        self::assertTrue($this->isSignedIn($owner));
        self::assertTrue($this->isSignedIn($owner), 'And still is on the page after.');
    }

    /**
     * The account page saves the customer the session keeps since the sign-in, which knows
     * nothing of a remember-me cookie another browser got meanwhile.
     */
    public function testTheRememberMeCookieAnotherBrowserGotSinceTheSignInOpensNothing(): void
    {
        $owner = $this->signedInBrowser();
        $cookie = new Cookie(ConfigQuery::read('customer_remember_me_cookie_name', 'crmcn'), (new TokenProvider())->encodeKey($this->reload()));
        self::assertTrue($this->isSignedIn($this->browserWithCookie($cookie)), 'Control: the cookie signs in while the password is the same.');

        $this->changePasswordOnTheAccountPage($owner);

        self::assertFalse($this->isSignedIn($this->browserWithCookie($cookie)));
    }

    public function testTheResetLinkEndsTheSessions(): void
    {
        $other = $this->signedInBrowser();

        RowsKeptInMemory::forget();
        $reset = $this->getService(PasswordResetService::class);
        $reset->resetPassword($reset->createToken($this->reload()), self::NEW_PASSWORD);

        self::assertFalse($this->isSignedIn($other));
    }

    public function testTheSignedOutBrowserSignsInAtOnceWithTheNewPassword(): void
    {
        $browser = $this->signedInBrowser();
        $this->reload()->setPassword(self::NEW_PASSWORD)->save();

        $this->signIn($browser, self::NEW_PASSWORD);

        self::assertTrue($this->isSignedIn($browser));
    }

    public function testAnotherChangeOfTheAccountKeepsTheSessions(): void
    {
        $browser = $this->signedInBrowser();
        $this->reload()->setFirstname('Renamed')->setPassword('')->save();

        self::assertTrue($this->isSignedIn($browser));
    }

    /**
     * A session opened before the update, or a customer a module puts in the session itself.
     */
    public function testASessionWithoutMarkIsKeptThenHeldToThePassword(): void
    {
        $browser = $this->signedInBrowser();
        $forget = static function ($event): void {
            $event->getRequest()->getSession()->remove(Session::CUSTOMER_CREDENTIAL);
        };
        $dispatcher = $this->getService(EventDispatcherInterface::class);
        $dispatcher->addListener('kernel.response', $forget, 1000);
        $this->ask($browser, 'GET', '/contact');
        $dispatcher->removeListener('kernel.response', $forget);

        self::assertTrue($this->isSignedIn($browser), 'The update signs nobody out.');

        $this->reload()->setPassword(self::NEW_PASSWORD)->save();

        self::assertFalse($this->isSignedIn($browser));
    }

    /**
     * What a module does that brings the stored hash to a stronger algorithm at the sign-in.
     */
    public function testAPasswordHashedAgainAtTheSignInDoesNotSignTheCustomerOut(): void
    {
        $rehash = static function (CustomerLoginEvent $event): void {
            CustomerQuery::create()->findPk($event->getCustomer()->getId())->setPassword(self::OLD_PASSWORD)->save();
        };
        $dispatcher = $this->getService(EventDispatcherInterface::class);
        $dispatcher->addListener(TheliaEvents::CUSTOMER_LOGIN, $rehash, -10);

        try {
            $browser = $this->signedInBrowser();
        } finally {
            $dispatcher->removeListener(TheliaEvents::CUSTOMER_LOGIN, $rehash);
        }

        self::assertTrue($this->isSignedIn($browser));
    }

    /**
     * Another visitor who turns the row of a guest into an account gives it a password.
     */
    public function testAGuestKeepsTheSessionOfTheCheckout(): void
    {
        $factory = new FixtureFactory($this->getPropelConnection());
        $guest = $factory->guestCustomer($factory->customerTitle());
        $browser = $this->newBrowser();
        $seen = null;
        $dispatcher = $this->getService(EventDispatcherInterface::class);
        $signIn = static function ($event) use ($guest): void {
            $event->getRequest()->getSession()->setCustomerUser($guest);
        };
        $dispatcher->addListener('kernel.request', $signIn, 200);
        $this->ask($browser, 'GET', '/contact');
        $dispatcher->removeListener('kernel.request', $signIn);
        $this->ask($browser, 'GET', '/contact');

        $this->reload($guest)->setPassword(self::NEW_PASSWORD)->save();
        $look = static function ($event) use (&$seen): void {
            $seen = $event->getRequest()->getSession()->getCustomerUser()?->getId();
        };
        $dispatcher->addListener('kernel.request', $look, 10);
        $this->ask($browser, 'GET', '/contact');
        $dispatcher->removeListener('kernel.request', $look);

        self::assertSame($guest->getId(), $seen);
    }

    public function testAnApiCallWithTheCookieOfTheSessionEndsItToo(): void
    {
        $browser = $this->signedInBrowser();
        $this->reload()->setPassword(self::NEW_PASSWORD)->save();

        $customerSeen = 'nothing asked';
        $look = static function ($event) use (&$customerSeen): void {
            $customerSeen = $event->getRequest()->getSession()->getCustomerUser();
        };
        $dispatcher = $this->getService(EventDispatcherInterface::class);
        $dispatcher->addListener('kernel.request', $look, 10);
        $this->ask($browser, 'GET', '/api/front/products?itemsPerPage=1');
        $dispatcher->removeListener('kernel.request', $look);

        self::assertSame(200, $browser->getResponse()->getStatusCode());
        self::assertNull($customerSeen);
    }

    private function signedInBrowser(): KernelBrowser
    {
        $browser = $this->newBrowser();
        $this->signIn($browser, self::OLD_PASSWORD);
        self::assertTrue($this->isSignedIn($browser), 'The customer signs in.');

        return $browser;
    }

    private function signIn(KernelBrowser $browser, string $password): void
    {
        $this->sendForm($browser, '/customer/login', 'thelia_customer_login', [
            'email' => (string) $this->customer->getEmail(),
            'password' => $password,
            'account' => '1',
        ]);
    }

    private function changePasswordOnTheAccountPage(KernelBrowser $browser): void
    {
        $this->sendForm($browser, '/account', 'thelia_customer_password_update', [
            'password_old' => self::OLD_PASSWORD,
            'password' => self::NEW_PASSWORD,
            'password_confirm' => self::NEW_PASSWORD,
        ]);

        self::assertTrue($this->reload()->checkPassword(self::NEW_PASSWORD), 'The password is changed.');
    }

    private function isSignedIn(KernelBrowser $browser): bool
    {
        $this->ask($browser, 'GET', '/account');

        return 200 === $browser->getResponse()->getStatusCode();
    }

    private function reload(?Customer $customer = null): Customer
    {
        RowsKeptInMemory::forget();

        return CustomerQuery::create()->findPk(($customer ?? $this->customer)->getId());
    }
}
