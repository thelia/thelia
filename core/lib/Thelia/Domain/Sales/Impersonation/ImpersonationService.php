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

namespace Thelia\Domain\Sales\Impersonation;

use Propel\Runtime\ActiveQuery\Criteria;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Core\Security\SecurityContext;
use Thelia\Domain\Checkout\Service\ConsentAcceptanceStore;
use Thelia\Domain\Promotion\Coupon\Type\FreeProduct;
use Thelia\Domain\Sales\Impersonation\Event\ImpersonationEndedEvent;
use Thelia\Domain\Sales\Impersonation\Event\ImpersonationStartedEvent;
use Thelia\Domain\Sales\Impersonation\Exception\ImpersonationRefusedException;
use Thelia\Domain\Sales\Service\PortfolioResolver;
use Thelia\Domain\Shipping\Service\DeliverySessionStorage;
use Thelia\Model\Admin;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Customer;
use Thelia\Model\CustomerQuery;
use Thelia\Model\ImpersonationLog;
use Thelia\Model\ImpersonationLogQuery;

/**
 * An administrator acting on behalf of a customer of their portfolio, in the same browser.
 *
 * The session already holds the two identities side by side: the administrator stays signed in
 * to the back office, the customer is put in the session the way a sign-in would, without the
 * sign-in itself (no CUSTOMER_LOGIN, no remember-me, no cart taken along), and a marker says who
 * acts for whom. Symfony's switch_user is not used: it needs one firewall and one user provider
 * for administrators and customers, which Thelia keeps apart.
 *
 * The entry goes through a signed link that expires within minutes and carries a random token
 * only: the customer it opens is kept in the session of the administrator who asked for it, and
 * the token is spent on first use, the unique key of the log refusing a second one. Every
 * impersonation is logged when it starts and when it ends; one that cannot be logged does not
 * start. The end always succeeds, whatever state the marker is in, so that nobody is ever locked
 * into a borrowed identity.
 *
 * The impersonation opens its own visit: an empty cart for the customer, the cart and the customer
 * the session held before given back at the end, and the cart cookie of the browser left alone.
 * The promotion codes, the order under way, the consents and the delivery and payment choices of
 * the visit do not cross it either.
 * A session the customer opened elsewhere is not touched.
 */
final readonly class ImpersonationService
{
    public const string START_ROUTE = 'impersonation.start';
    public const string STOP_ROUTE = 'impersonation.stop';
    public const string STOP_CSRF_TOKEN_ID = 'impersonation_stop';

    public const string REASON_RESUMED = 'resumed';
    public const string REASON_OUT_OF_PORTFOLIO = 'out_of_portfolio';
    public const string REASON_REVOKED = 'revoked';
    public const string REASON_ADMIN_LOGOUT = 'admin_logout';

    /** The sheet of a customer in the back office, when the theme declares it. */
    private const string CUSTOMER_SHEET_ROUTE = 'admin.customer.update.view';

    private const string MARKER_KEY = 'thelia.impersonation';
    private const string PENDING_KEY = 'thelia.impersonation.pending';
    private const string SET_ASIDE_KEY = 'thelia.impersonation.set_aside';

    /**
     * What one visit typed or chose and the next must not inherit: the codes, the order under way, the
     * consents, then the pickup point and the payment options picked in the default front-office theme.
     */
    private const array VISIT_KEYS = [
        'thelia.consumed_coupons',
        'thelia.order',
        ConsentAcceptanceStore::SESSION_KEY,
        'pickup',
        'pickup_address',
        'payment_module_option_choices',
    ];

    /** The same, for the keys built on a name: delivery choices, offered products, order placed in the theme. */
    private const array VISIT_KEY_PREFIXES = [DeliverySessionStorage::SESSION_PREFIX, FreeProduct::SESSION_VAR_PREFIX, 'flexy.'];

    /** How long an entry link stays valid: it is opened by a redirect, at once. */
    private const int ENTRY_LIFETIME_SECONDS = 120;

    public function __construct(
        private RequestStack $requestStack,
        private SecurityContext $securityContext,
        private PortfolioResolver $portfolioResolver,
        private UriSigner $uriSigner,
        private UrlGeneratorInterface $urlGenerator,
        private EventDispatcherInterface $dispatcher,
    ) {
    }

    /**
     * Whether the administrator may act on behalf of this customer: the dedicated right and the
     * portfolio, both. Asked again at the entry and on every request of the impersonation.
     */
    public function mayImpersonate(Admin $admin, int $customerId): bool
    {
        return $this->securityContext->isUserGranted(['ADMIN'], [AdminResources::CUSTOMER_IMPERSONATION], [], [AccessManager::VIEW], $admin)
            && $this->portfolioResolver->reaches($customerId, $admin);
    }

    /**
     * The signed link that opens the shop as the customer, for the administrator of the session.
     *
     * @throws ImpersonationRefusedException
     */
    public function entryUrl(int $customerId): string
    {
        $admin = $this->securityContext->getAdminUser();

        if (!$admin instanceof Admin) {
            throw new ImpersonationRefusedException('No administrator is signed in.');
        }

        if (null !== $this->current()) {
            throw new ImpersonationRefusedException('An impersonation is already running in this session.');
        }

        $this->eligibleCustomer($admin, $customerId);

        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $session = $this->session();
        $pending = $session->get(self::PENDING_KEY, []);
        $pending = \is_array($pending) ? array_filter($pending, static fn (mixed $entry): bool => \is_array($entry) && ($entry['expiresAt'] ?? 0) > time()) : [];
        $pending[self::fingerprint($token)] = [
            'adminId' => (int) $admin->getId(),
            'customerId' => $customerId,
            'expiresAt' => time() + self::ENTRY_LIFETIME_SECONDS,
        ];
        $session->set(self::PENDING_KEY, $pending);

        return $this->uriSigner->sign(
            $this->urlGenerator->generate(self::START_ROUTE, ['token' => $token], UrlGeneratorInterface::ABSOLUTE_URL),
            new \DateTimeImmutable('+'.self::ENTRY_LIFETIME_SECONDS.' seconds'),
        );
    }

    /**
     * Opens the impersonation the signed link of the request names.
     *
     * @throws ImpersonationRefusedException
     */
    public function start(Request $request): ImpersonationMarker
    {
        if (!$this->uriSigner->checkRequest($request)) {
            throw new ImpersonationRefusedException('The link is not valid or has expired.');
        }

        $token = $request->query->getString('token');
        $fingerprint = self::fingerprint($token);
        $session = $this->session();
        $pending = $session->get(self::PENDING_KEY, []);
        $entry = \is_array($pending) ? ($pending[$fingerprint] ?? null) : null;

        // Spent whatever happens next: a link is good for one attempt.
        if (\is_array($pending)) {
            unset($pending[$fingerprint]);
            $session->set(self::PENDING_KEY, $pending);
        }

        if (!\is_array($entry) || ($entry['expiresAt'] ?? 0) <= time()) {
            throw new ImpersonationRefusedException('The link is not valid or has expired.');
        }

        $admin = $this->securityContext->getAdminUser();

        if (!$admin instanceof Admin || (int) $admin->getId() !== (int) $entry['adminId']) {
            throw new ImpersonationRefusedException('The link belongs to another administrator.');
        }

        if (null !== $this->current()) {
            throw new ImpersonationRefusedException('An impersonation is already running in this session.');
        }

        $customer = $this->eligibleCustomer($admin, (int) $entry['customerId']);
        $previousCustomer = $this->securityContext->getCustomerUser();
        $previousCartId = $session->get(Session::SESSION_CART_ID_NAME);

        // Written first: an impersonation that cannot be logged does not start. The unique key
        // on the fingerprint refuses a token that was already spent, in any session.
        $log = (new ImpersonationLog())
            ->setAdminId((int) $admin->getId())
            ->setAdminLogin((string) $admin->getLogin())
            ->setCustomerId((int) $customer->getId())
            ->setTokenFingerprint($fingerprint)
            ->setStartedAt(new \DateTimeImmutable())
            ->setIpAddress($request->getClientIp());

        try {
            $log->save();
        } catch (\Throwable $e) {
            throw new ImpersonationRefusedException('The link was already used.', previous: $e);
        }

        $marker = new ImpersonationMarker(
            (int) $log->getId(),
            (int) $admin->getId(),
            (int) $customer->getId(),
            $previousCustomer instanceof Customer ? (int) $previousCustomer->getId() : null,
            null === $previousCartId ? null : (int) $previousCartId,
            trim($customer->getFirstname().' '.$customer->getLastname()),
        );

        // The customer goes in before the marker: setCustomerUser() gives the session a new id,
        // which keeps every attribute, the administrator included.
        $this->securityContext->setCustomerUser($customer);
        $session->setSessionCart(null);
        $this->setTheVisitAside($session);
        $session->set(self::MARKER_KEY, $marker->toSession());

        $this->dispatcher->dispatch(new ImpersonationStartedEvent($marker));

        return $marker;
    }

    /**
     * Ends the impersonation of the session, whatever state its marker is in, and gives the session
     * back what it held before. Does nothing when no impersonation runs.
     */
    public function end(string $reason): void
    {
        $session = $this->existingSessionOrNull();

        if (null === $session || !$session->has(self::MARKER_KEY)) {
            return;
        }

        $marker = ImpersonationMarker::fromSession($session->get(self::MARKER_KEY));
        $session->remove(self::MARKER_KEY);

        // Whoever the session holds as its customer was put there by the impersonation.
        $this->securityContext->clearCustomerUser();
        $session->setSessionCart(null);
        $this->giveTheVisitBack($session);

        if (null === $marker) {
            return;
        }

        ImpersonationLogQuery::create()
            ->filterById($marker->logId)
            ->filterByEndedAt(null, Criteria::ISNULL)
            ->update(['EndedAt' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'), 'EndReason' => $reason]);

        if (null !== $marker->previousCustomerId && null !== $previous = CustomerQuery::create()->findPk($marker->previousCustomerId)) {
            $this->securityContext->setCustomerUser($previous);
        }

        if (null !== $marker->previousCartId) {
            $session->set(Session::SESSION_CART_ID_NAME, $marker->previousCartId);
        }

        $this->dispatcher->dispatch(new ImpersonationEndedEvent($marker, $reason));
    }

    /**
     * Where the administrator lands once they have taken their identity back: the sheet of the
     * customer when the back office has one, its home otherwise. Built by the router, the back
     * office may live under another path than /admin.
     */
    public function backOfficeUrl(?int $customerId): string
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

    /**
     * The impersonation the session runs, read from the session only.
     */
    public function current(): ?ImpersonationMarker
    {
        return ImpersonationMarker::fromSession($this->existingSessionOrNull()?->get(self::MARKER_KEY));
    }

    /**
     * Whether an impersonation runs on behalf of this customer, for whoever stamps what it does.
     */
    public function isActingFor(int $customerId): bool
    {
        return $this->current()?->customerId === $customerId;
    }

    public function paymentMode(): ImpersonationPaymentMode
    {
        return ImpersonationPaymentMode::fromConfig(ConfigQuery::read(ImpersonationPaymentMode::CONFIG_KEY, ImpersonationPaymentMode::Forbidden->value));
    }

    /**
     * @throws ImpersonationRefusedException
     */
    private function eligibleCustomer(Admin $admin, int $customerId): Customer
    {
        $customer = CustomerQuery::create()->findPk($customerId);

        // One refusal for every case, so that the message tells nothing of a customer the
        // administrator may not see.
        if (null === $customer
            || $customer->isGuest()
            || null !== $customer->getAnonymizedAt()
            || (ConfigQuery::isCustomerEmailConfirmationEnable() && !$customer->getEnable())
            || !$this->mayImpersonate($admin, $customerId)) {
            throw new ImpersonationRefusedException('You may not act on behalf of this customer.');
        }

        return $customer;
    }

    private function setTheVisitAside(Session $session): void
    {
        $session->set(self::SET_ASIDE_KEY, $this->takeTheVisitOut($session));
    }

    private function giveTheVisitBack(Session $session): void
    {
        $visit = $session->remove(self::SET_ASIDE_KEY);
        $this->takeTheVisitOut($session);

        foreach (\is_array($visit) ? $visit : [] as $key => $value) {
            $session->set($key, $value);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function takeTheVisitOut(Session $session): array
    {
        $visit = [];

        foreach ($session->all() as $key => $value) {
            if ($this->belongsToTheVisit((string) $key)) {
                $visit[$key] = $value;
                $session->remove($key);
            }
        }

        return $visit;
    }

    private function belongsToTheVisit(string $key): bool
    {
        foreach (self::VISIT_KEY_PREFIXES as $prefix) {
            if (str_starts_with($key, $prefix)) {
                return true;
            }
        }

        return \in_array($key, self::VISIT_KEYS, true);
    }

    private static function fingerprint(string $token): string
    {
        return hash('sha256', $token);
    }

    private function session(): Session
    {
        return $this->sessionOrNull() ?? throw new ImpersonationRefusedException('An impersonation needs a session.');
    }

    /**
     * The session of the request only when one already exists (started, or named by the cookie of
     * the browser): reading the marker never starts one, so a stateless request such as the API's
     * gets no session cookie.
     */
    private function existingSessionOrNull(): ?Session
    {
        $request = $this->requestStack->getMainRequest();

        if (null === $request || !$request->hasSession()) {
            return null;
        }

        $session = $request->getSession();

        if (!$session->isStarted() && !$request->hasPreviousSession()) {
            return null;
        }

        return $session instanceof Session ? $session : null;
    }

    private function sessionOrNull(): ?Session
    {
        $request = $this->requestStack->getMainRequest();
        $session = null !== $request && $request->hasSession() ? $request->getSession() : null;

        return $session instanceof Session ? $session : null;
    }
}
