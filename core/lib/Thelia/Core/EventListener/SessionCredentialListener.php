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

namespace Thelia\Core\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Core\Security\CredentialMark;
use Thelia\Domain\Sales\Impersonation\ImpersonationService;
use Thelia\Model\Admin;
use Thelia\Model\Customer;
use Thelia\Model\Event\AdminEvent;
use Thelia\Model\Event\CustomerEvent;
use Thelia\Model\Map\AdminTableMap;
use Thelia\Model\Map\CustomerTableMap;

/**
 * A new password ends the browser sessions opened under the old one. The browser that sets
 * the new password stays signed in.
 */
final readonly class SessionCredentialListener
{
    public function __construct(
        private RequestStack $requestStack,
        private ImpersonationService $impersonation,
    ) {
    }

    /**
     * Once the session of the browser is open (KernelListener::warmupSession), and before
     * anything reads the cart or the users it holds. A visitor who came without a session has
     * nothing to check, and gets none here.
     */
    #[AsEventListener(event: KernelEvents::REQUEST, priority: 2000)]
    public function endSessionOfAFormerPassword(RequestEvent $event): void
    {
        $session = $event->isMainRequest() ? $this->sessionOf($event->getRequest()) : null;

        if (null === $session) {
            return;
        }

        $admin = $session->getAdminUser();

        if ($admin instanceof Admin && !$this->isUpToDate($session, Session::ADMIN_CREDENTIAL, $admin)) {
            // The log of the impersonation says when it ended.
            $this->impersonation->end(ImpersonationService::REASON_REVOKED);
            $session->invalidate();

            return;
        }

        $customer = $session->getCustomerUser();

        // A guest signed in with no password. The customer of an impersonation did not sign in
        // either: the administrator answers for that session, and is checked above.
        if (!$customer instanceof Customer || $customer->isGuest() || null !== $this->impersonation->current()) {
            return;
        }

        if (!$this->isUpToDate($session, Session::CUSTOMER_CREDENTIAL, $customer)) {
            $session->invalidate();
        }
    }

    #[AsEventListener(event: AdminEvent::PRE_UPDATE)]
    public function keepAdminSignedIn(AdminEvent $event): void
    {
        $admin = $event->getModel();

        if ($admin instanceof Admin && $admin->isColumnModified(AdminTableMap::COL_PASSWORD)) {
            $this->renewMark(Session::ADMIN_CREDENTIAL, $admin);
        }
    }

    #[AsEventListener(event: CustomerEvent::PRE_UPDATE)]
    public function keepCustomerSignedIn(CustomerEvent $event): void
    {
        $customer = $event->getModel();

        if ($customer instanceof Customer && $customer->isColumnModified(CustomerTableMap::COL_PASSWORD)) {
            $this->renewMark(Session::CUSTOMER_CREDENTIAL, $customer);
        }
    }

    private function isUpToDate(Session $session, string $key, Admin|Customer $user): bool
    {
        $mark = CredentialMark::stored($user);
        $known = $session->get($key, [])[$user->getId()] ?? null;

        // A session opened before the update, or a user a module wrote into the session itself:
        // held to the password from now on.
        if (null === $known) {
            $session->set($key, [$user->getId() => $mark]);

            return true;
        }

        return hash_equals($mark, $known);
    }

    private function renewMark(string $key, Admin|Customer $changed): void
    {
        $request = $this->requestStack->getMainRequest();
        $session = null === $request ? null : $this->sessionOf($request);
        $user = $changed instanceof Admin ? $session?->getAdminUser() : $session?->getCustomerUser();

        if (null !== $session && $user instanceof $changed && $user->getId() === $changed->getId()) {
            $session->set($key, [$changed->getId() => CredentialMark::of($changed)]);
        }
    }

    /**
     * The session the browser came back with, or the one this request opened. Asked of an API
     * call too: its session is not opened up front, but what serves the call may read it.
     */
    private function sessionOf(Request $request): ?Session
    {
        if (!$request->hasSession(true) || $request->attributes->get('_stateless', false) || headers_sent()) {
            return null;
        }

        $session = $request->getSession();

        return $session instanceof Session && ($session->isStarted() || $request->cookies->has($session->getName())) ? $session : null;
    }
}
