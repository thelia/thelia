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

namespace Thelia\Core\HttpFoundation\Session;

use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Thelia\Core\Event\Customer\CustomerLoginEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\HttpFoundation\Request as TheliaRequest;
use Thelia\Core\HttpFoundation\RequestPath;
use Thelia\Core\Security\Authentication\AdminTokenAuthenticator;
use Thelia\Core\Security\Authentication\CustomerTokenAuthenticator;
use Thelia\Core\Security\Exception\TokenAuthenticationException;
use Thelia\Core\Security\Token\CookieTokenProvider;
use Thelia\Core\Security\Token\TokenProvider;
use Thelia\Core\Security\User\UserInterface;
use Thelia\Domain\Admin\TwoFactor\AdminTwoFactorManager;
use Thelia\Domain\Admin\TwoFactor\TwoFactorChallenge;
use Thelia\Model\Admin;
use Thelia\Model\AdminLog;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Customer;
use Thelia\Model\Lang;
use Thelia\Model\LangQuery;
use Thelia\Tools\RememberMeTrait;

class SessionManager
{
    use RememberMeTrait;

    public function __construct(
        private readonly SessionFactory $sessionFactory,
        private readonly AdminTwoFactorManager $twoFactorManager,
        private readonly TwoFactorChallenge $twoFactorChallenge,
        private readonly CookieTokenProvider $cookieTokenProvider = new CookieTokenProvider(),
    ) {
    }

    public function sessionIsStartable(RequestEvent $event): bool
    {
        if (!$event->isMainRequest()) {
            return false;
        }

        $request = $event->getRequest();
        $path = RequestPath::decoded($request);

        if (
            str_starts_with($path, '/api/')
            || str_starts_with($path, '/_wdt/')
            || str_starts_with($path, '/_profiler')
            || $request->attributes->get('_stateless', false)
            || 'OPTIONS' === $request->getMethod()
        ) {
            return false;
        }

        if (headers_sent()) {
            return false;
        }

        if (!$request instanceof TheliaRequest) {
            return false;
        }

        return true;
    }

    public function getRememberMeCustomer(Request $request, Session $session, EventDispatcherInterface $dispatcher): void
    {
        // try to get the remember me cookie
        $cookieCustomerName = ConfigQuery::read('customer_remember_me_cookie_name', 'crmcn');
        $cookie = $this->getRememberMeKeyFromCookie(
            $request,
            $cookieCustomerName,
        );
        if (null === $cookie) {
            return;
        }
        // try to log
        $authenticator = new CustomerTokenAuthenticator($cookie);

        try {
            // If have found a user, store it in the security context
            $user = $authenticator->getAuthentifiedUser();

            if (!$user instanceof Customer) {
                throw new TokenAuthenticationException('No user found for this token');
            }

            $this->replaceTokenIssuedBefore350($user, $cookie, (string) $cookieCustomerName);

            $session->setCustomerUser($user);

            $dispatcher->dispatch(
                new CustomerLoginEvent($user),
                TheliaEvents::CUSTOMER_LOGIN,
            );
        } catch (\Exception) {
            // Clear the cookie
            $this->cookieTokenProvider->clearCookie($cookieCustomerName);
        }
    }

    /**
     * A cookie issued before 3.5.0 carries a uniqid(), which a read of the database can
     * find again from its fingerprint: it is accepted this once, then the account gets a
     * random token and the browser a new cookie, so the old one opens nothing any more.
     */
    private function replaceTokenIssuedBefore350(Customer $customer, string $cookie, string $cookieName): void
    {
        $tokenProvider = new TokenProvider();

        if ($tokenProvider->isCurrentToken($tokenProvider->decodeKey($cookie)['token'])) {
            return;
        }

        $this->cookieTokenProvider->createCookie(
            $customer,
            $cookieName,
            (int) ConfigQuery::read('customer_remember_me_cookie_expiration', 2592000),
        );
    }

    public function getRememberMeAdmin(Request $request, Session $session): void
    {
        // try to get the remember me cookie
        $cookieAdminName = ConfigQuery::read('admin_remember_me_cookie_name', 'armcn');
        $cookie = $this->getRememberMeKeyFromCookie(
            $request,
            $cookieAdminName,
        );
        if (null === $cookie) {
            return;
        }
        // try to log
        $authenticator = new AdminTokenAuthenticator($cookie);

        try {
            // If have found a user, store it in the security context
            $user = $authenticator->getAuthentifiedUser();
            if (null === $user) {
                throw new TokenAuthenticationException('No user found for this token');
            }

            if ($user instanceof Admin && $this->twoFactorManager->isEnabledFor($user)) {
                $path = RequestPath::decoded($request);
                $isBackOfficeRequest = '/admin' === $path || str_starts_with($path, '/admin/');

                if ($isBackOfficeRequest && !$this->twoFactorChallenge->pendingAdmin($session) instanceof Admin) {
                    $this->twoFactorChallenge->start($session, $user, false, null, true);
                    AdminLog::append('admin', 'LOGIN', 'Remember-me cookie accepted, second factor required', $request, $user, false);
                }

                return;
            }

            $session->setAdminUser($user);

            $this->applyUserLocale($user, $session);

            AdminLog::append('admin', 'LOGIN', 'Authentication successful', $request, $user, false);
        } catch (\Exception) {
            AdminLog::append('admin', 'LOGIN', 'Token based authentication failed.', $request, null, false);

            // Clear the cookie
            $this->clearRememberMeCookie($cookieAdminName);
        }
    }

    /**
     * Give the session the interface language of the administrator a remember-me
     * cookie just signed in. Only ever called for an administrator, so it writes the
     * admin language: writing the shop one, as it used to, left the back-office in
     * whatever language the anonymous request had settled on and switched the
     * storefront of the same browser instead.
     */
    protected function applyUserLocale(UserInterface $user, Session $session): void
    {
        // Set the current language according to locale preference
        $locale = $user->getLocale();

        if (null === $lang = LangQuery::create()
                ->filterByActive(true)
                ->filterByLocale($locale)
                ->findOne()) {
            $lang = Lang::getDefaultLanguage();
        }

        $session->setAdminLang($lang);
    }
}
