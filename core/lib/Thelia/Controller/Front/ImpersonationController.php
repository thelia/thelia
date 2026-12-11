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

namespace Thelia\Controller\Front;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Thelia\Domain\Sales\Impersonation\Exception\ImpersonationRefusedException;
use Thelia\Domain\Sales\Impersonation\ImpersonationService;

/**
 * `GET /impersonation/start`: the signed link the back office hands an administrator to open the
 * shop as a customer of their portfolio. `POST /impersonation/stop`: the administrator takes
 * their identity back and returns to the back office, on the sheet of the customer when the back
 * office has one, signed in as before.
 *
 * Neither answer is ever cached.
 */
#[AsController]
final readonly class ImpersonationController
{
    /** The sheet of a customer in the back office, when the theme declares it. */
    private const string CUSTOMER_SHEET_ROUTE = 'admin.customer.update.view';

    public function __construct(
        private ImpersonationService $impersonation,
        private UrlGeneratorInterface $urlGenerator,
        private CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    public function start(Request $request): RedirectResponse
    {
        try {
            $this->impersonation->start($request);
        } catch (ImpersonationRefusedException $refusal) {
            throw new AccessDeniedHttpException($refusal->getMessage(), $refusal);
        }

        return $this->noStore(new RedirectResponse($this->urlGenerator->generate('index')));
    }

    public function stop(Request $request): RedirectResponse
    {
        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken(ImpersonationService::STOP_CSRF_TOKEN_ID, $request->request->getString('_token')))) {
            throw new AccessDeniedHttpException('The form has expired, reload the page.');
        }

        $customerId = $this->impersonation->current()?->customerId;
        $this->impersonation->end(ImpersonationService::REASON_RESUMED);

        return $this->noStore(new RedirectResponse($this->backOfficeUrl($customerId)));
    }

    /**
     * Built by the router: the back office may live under another path than /admin.
     */
    private function backOfficeUrl(?int $customerId): string
    {
        if (null !== $customerId) {
            try {
                return $this->urlGenerator->generate(self::CUSTOMER_SHEET_ROUTE, ['customer_id' => $customerId]);
            } catch (RouteNotFoundException) {
                // A back office without that sheet: its home.
            }
        }

        return $this->urlGenerator->generate('admin');
    }

    private function noStore(RedirectResponse $response): RedirectResponse
    {
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
