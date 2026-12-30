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

namespace Thelia\Domain\Sales\Impersonation\EventListener;

use Propel\Runtime\ActiveQuery\Criteria;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Thelia\Core\Event\Cart\CartCreateEvent;
use Thelia\Core\Event\Cart\CartRestoreEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Core\Security\SecurityContext;
use Thelia\Domain\Sales\Impersonation\ImpersonationMarker;
use Thelia\Domain\Sales\Impersonation\ImpersonationService;
use Thelia\Domain\Sales\Service\PortfolioResolver;
use Thelia\Model\Admin;
use Thelia\Model\AdminLog;
use Thelia\Model\Customer;
use Thelia\Model\CustomerQuery;

/**
 * The one place that holds an impersonation to its limits, whatever page or button asked.
 *
 * On every request of an impersonating session it checks again that the administrator is still
 * there, still holds the right and still has the customer in their portfolio, and ends the
 * impersonation otherwise; then it refuses the actions an administrator may never take on behalf
 * of a customer, by the route that serves them, before any controller runs. The front API needs
 * no guard: it is stateless and never reads this session.
 *
 * What is left to them is written in the administration log under their name: a quote accepted or
 * a return asked for carries the customer as its author, and nothing else would tell who did it.
 *
 * It also keeps the visit of the impersonation apart from the browser's own: the cart cookie is
 * neither read nor written while it runs, so the customer starts on an empty cart and the cart of
 * the browser is found again afterwards.
 */
final readonly class ImpersonationGuardListener
{
    /**
     * The routes refused while an impersonation runs: the password, the e-mail address and the
     * identity of the account, the export of the personal data, anything that would open or sign
     * in another account, and the decisions kept under the name of the customer that bind them or
     * others beyond the visit: the company, its buyers and its invitations, the answer to an order
     * approval, the life of a subscription. Each of the latter has its screen in the back office,
     * where the administrator decides under their own name. Route names of the default front-office
     * theme: a test there asks for every new route that writes to be sorted.
     */
    public const array FORBIDDEN_ROUTES = [
        'account_password',
        'account_personal_data',
        'customer_update',
        'customer_login_action',
        'customer_register_create',
        'password_forgotten_send',
        'password_reset_action',
        'customer_group_register_create',
        'guest_order_account_create',
        'account_company_update',
        'account_company_buyer_update',
        'account_company_buyer_detach',
        'account_company_invite',
        'account_company_invitation_accept',
        'account_company_invitation_register',
        'account_approval_accept',
        'account_approval_reject',
        'account_approval_comment',
        'account_subscription_cancel_do',
        'account_subscription_pause',
        'account_subscription_resume',
        'account_subscription_payment_method',
    ];

    /** A step of the checkout, reached by a link: it places the order. */
    private const string PLACES_THE_ORDER = 'checkout_pay';

    /** The live components are read by POST too: these actions only draw one again. */
    private const array LIVE_COMPONENT_READS = ['get', 'getSummary', 'getChecked'];

    /**
     * Signing the customer out ends the impersonation instead, and answers at once: the logout of
     * the theme would otherwise sign out the account of the browser the end has just given back.
     */
    private const string CUSTOMER_LOGOUT_ROUTE = 'customer_logout';

    public function __construct(
        private ImpersonationService $impersonation,
        private SecurityContext $securityContext,
        private PortfolioResolver $portfolioResolver,
    ) {
    }

    /** After the router (32), so that the route is known. */
    #[AsEventListener(event: KernelEvents::REQUEST, priority: 16)]
    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || null === $marker = $this->impersonation->current()) {
            return;
        }

        $admin = $this->securityContext->getAdminUser();
        $customer = $this->securityContext->getCustomerUser();

        $reason = match (true) {
            !$admin instanceof Admin || (int) $admin->getId() !== $marker->adminId => ImpersonationService::REASON_ADMIN_LOGOUT,
            !$customer instanceof Customer || (int) $customer->getId() !== $marker->customerId,
            !$this->securityContext->isUserGranted(['ADMIN'], [AdminResources::CUSTOMER_IMPERSONATION], [], [AccessManager::VIEW], $admin) => ImpersonationService::REASON_REVOKED,
            // Read again: the session holds the customer as they were when it started.
            CustomerQuery::create()->filterById($marker->customerId)->filterByAnonymizedAt(null, Criteria::ISNOTNULL)->exists() => ImpersonationService::REASON_REVOKED,
            !$this->portfolioResolver->reaches($marker->customerId, $admin) => ImpersonationService::REASON_OUT_OF_PORTFOLIO,
            default => null,
        };

        if (null !== $reason) {
            $this->impersonation->end($reason);

            return;
        }

        $route = (string) $event->getRequest()->attributes->get('_route', '');

        if (self::CUSTOMER_LOGOUT_ROUTE === $route) {
            $this->impersonation->end(ImpersonationService::REASON_RESUMED);
            $event->setResponse(new RedirectResponse($this->impersonation->backOfficeUrl($marker->customerId), Response::HTTP_FOUND, [
                'Cache-Control' => 'no-store',
            ]));

            return;
        }

        if (\in_array($route, self::FORBIDDEN_ROUTES, true)) {
            $event->setResponse(new Response('This action is not allowed while acting on behalf of a customer.', Response::HTTP_FORBIDDEN, [
                'Content-Type' => 'text/plain; charset=UTF-8',
                'Cache-Control' => 'no-store',
            ]));
        }
    }

    /**
     * The administrator signs out of the back office: the customer they act for goes with them.
     * Dispatched before the administrator leaves the session.
     */
    #[AsEventListener(event: TheliaEvents::ADMIN_LOGOUT, priority: 128)]
    public function onAdminLogout(): void
    {
        $this->impersonation->end(ImpersonationService::REASON_ADMIN_LOGOUT);
    }

    /**
     * Before the cart cookie is read (Action\Cart, 128): the cart the browser carries is not the
     * customer's, and taking it along would give it to them. The impersonation starts on an empty
     * cart of the customer instead.
     */
    #[AsEventListener(event: TheliaEvents::CART_RESTORE_CURRENT, priority: 256)]
    public function onCartRestore(CartRestoreEvent $event, string $eventName, EventDispatcherInterface $dispatcher): void
    {
        if (null === $this->impersonation->current()) {
            return;
        }

        $created = new CartCreateEvent();
        $dispatcher->dispatch($created, TheliaEvents::CART_CREATE_NEW);
        $event->setCart($created->getCart());
        $event->stopPropagation();
    }

    /**
     * Before the cart cookie is written (ResponseListener, 128): it keeps pointing at the cart of
     * the browser, never at the customer's.
     */
    #[AsEventListener(event: KernelEvents::RESPONSE, priority: 129)]
    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();

        if (!$event->isMainRequest() || !$request->hasSession(true) || !$request->getSession()->isStarted() || null === $marker = $this->impersonation->current()) {
            return;
        }

        $request->getSession()->remove('cart_use_cookie');
        $this->log($request, $event->getResponse(), $marker);
    }

    /**
     * Whatever wrote on behalf of the customer, a new page as much as a known one.
     */
    private function log(Request $request, Response $response, ImpersonationMarker $marker): void
    {
        $route = (string) $request->attributes->get('_route', '');
        $liveAction = $request->attributes->get('_live_action');

        if (($request->isMethodSafe() && self::PLACES_THE_ORDER !== $route)
            || $response->getStatusCode() >= Response::HTTP_BAD_REQUEST
            || \in_array($liveAction, self::LIVE_COMPONENT_READS, true)
        ) {
            return;
        }

        AdminLog::append(
            AdminResources::CUSTOMER_IMPERSONATION,
            AccessManager::UPDATE,
            \sprintf('On behalf of customer ID %d: %s', $marker->customerId, null === $liveAction ? $route : $request->attributes->get('_live_component').' '.$liveAction),
            $request,
            $this->securityContext->getAdminUser(),
            true,
            $marker->customerId,
        );
    }
}
