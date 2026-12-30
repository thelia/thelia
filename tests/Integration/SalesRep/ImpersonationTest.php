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

namespace Thelia\Tests\Integration\SalesRep;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Mime\Email;
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Core\Security\SecurityContext;
use Thelia\Core\Template\TemplateHelperInterface;
use Thelia\Domain\Checkout\Service\ConsentAcceptanceStore;
use Thelia\Domain\Customer\Service\CustomerGroupPaymentPolicy;
use Thelia\Domain\Sales\Impersonation\Event\ImpersonationEndedEvent;
use Thelia\Domain\Sales\Impersonation\Event\ImpersonationStartedEvent;
use Thelia\Domain\Sales\Impersonation\EventListener\ImpersonatedOrderListener;
use Thelia\Domain\Sales\Impersonation\EventListener\ImpersonationGuardListener;
use Thelia\Domain\Sales\Impersonation\Exception\ImpersonationRefusedException;
use Thelia\Domain\Sales\Impersonation\ImpersonationPaymentGate;
use Thelia\Domain\Sales\Impersonation\ImpersonationService;
use Thelia\Domain\Sales\Service\PortfolioResolver;
use Thelia\Domain\Sales\Service\SalesRepPortfolioService;
use Thelia\Domain\Shipping\Service\DeliverySessionStorage;
use Thelia\Mailer\MailerFactory;
use Thelia\Model\Admin;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Customer;
use Thelia\Model\ImpersonationLog;
use Thelia\Model\ImpersonationLogQuery;
use Thelia\Test\ActionIntegrationTestCase;
use Thelia\Tests\Support\SalesRep\DeferredPaymentFixture;

/**
 * An administrator acting on behalf of a customer of their portfolio: allowed with the right and
 * the portfolio both, entered through a link good once, logged when it starts and when it ends,
 * held to its limits on every request, and never left without a way out.
 */
final class ImpersonationTest extends ActionIntegrationTestCase
{
    private ImpersonationService $impersonation;

    private SecurityContext $securityContext;

    private Session $session;

    /** @var list<Request> */
    private array $requestsOfTheCase = [];

    protected function setUp(): void
    {
        parent::setUp();

        $requestStack = $this->requestStack();

        while (null !== $request = $requestStack->pop()) {
            $this->requestsOfTheCase[] = $request;
        }

        $this->session = new Session(new MockArraySessionStorage());
        $this->session->start();
        $this->pushRequest(Request::create('http://localhost/'));

        $this->impersonation = $this->getService(ImpersonationService::class);
        $this->securityContext = $this->getService(SecurityContext::class);
    }

    protected function tearDown(): void
    {
        $requestStack = $this->requestStack();

        while (null !== $requestStack->pop()) {
            // The requests this case pushed are dropped, the ones of the run are put back.
        }

        foreach (array_reverse($this->requestsOfTheCase) as $request) {
            $requestStack->push($request);
        }

        $this->getService(PortfolioResolver::class)->reset();
        ConfigQuery::write('impersonation_payment_mode', 'forbidden');
        ConfigQuery::write(ImpersonatedOrderListener::NOTIFY_CONFIG_KEY, '1');

        parent::tearDown();
    }

    public function testAnAuthorisedRepEntersAsTheCustomerAndStaysSignedInToTheBackOffice(): void
    {
        [$rep, $customer] = $this->repAndCustomer();

        $marker = $this->enter($this->impersonation->entryUrl((int) $customer->getId()));

        self::assertSame((int) $customer->getId(), (int) $this->securityContext->getCustomerUser()?->getId());
        self::assertSame((int) $rep->getId(), (int) $this->securityContext->getAdminUser()?->getId(), 'The representative is still signed in.');
        self::assertSame((int) $customer->getId(), $this->impersonation->current()?->customerId);

        $log = ImpersonationLogQuery::create()->findPk($marker->logId);
        self::assertInstanceOf(ImpersonationLog::class, $log);
        self::assertSame((int) $rep->getId(), (int) $log->getAdminId());
        self::assertSame((int) $customer->getId(), (int) $log->getCustomerId());
        self::assertSame('10.0.0.7', $log->getIpAddress());
        self::assertNull($log->getEndedAt());
    }

    public function testTheRightAloneIsNotEnoughTheCustomerMustBeInThePortfolio(): void
    {
        [, $customer] = $this->repAndCustomer();
        $outsider = $this->customer();

        $this->expectException(ImpersonationRefusedException::class);

        $this->impersonation->entryUrl((int) $outsider->getId());
    }

    public function testThePortfolioAloneIsNotEnoughTheRightIsNeeded(): void
    {
        [, $customer] = $this->repAndCustomer(withTheRight: false);

        $this->expectException(ImpersonationRefusedException::class);

        $this->impersonation->entryUrl((int) $customer->getId());
    }

    public function testALinkIsGoodOnce(): void
    {
        [, $customer] = $this->repAndCustomer();
        $url = $this->impersonation->entryUrl((int) $customer->getId());
        $this->enter($url);
        $this->impersonation->end(ImpersonationService::REASON_RESUMED);

        $this->expectException(ImpersonationRefusedException::class);

        $this->enter($url);
    }

    public function testALinkTakenToAnotherSessionOpensNothing(): void
    {
        [$rep, $customer] = $this->repAndCustomer();
        $url = $this->impersonation->entryUrl((int) $customer->getId());

        // The same administrator in another browser: the link names no customer by itself.
        $this->session = new Session(new MockArraySessionStorage());
        $this->session->start();
        $this->pushRequest(Request::create('http://localhost/'));
        $this->securityContext->setAdminUser($rep);

        $this->expectException(ImpersonationRefusedException::class);

        $this->enter($url);
    }

    public function testAnAlteredLinkIsRefused(): void
    {
        [, $customer] = $this->repAndCustomer();
        $url = $this->impersonation->entryUrl((int) $customer->getId());

        $this->expectException(ImpersonationRefusedException::class);

        $this->enter(preg_replace('/token=[^&]+/', 'token=forged', $url) ?? $url);
    }

    public function testAnExpiredLinkIsRefused(): void
    {
        [, $customer] = $this->repAndCustomer();
        $url = $this->impersonation->entryUrl((int) $customer->getId());
        $pending = $this->session->get('thelia.impersonation.pending');
        $this->session->set('thelia.impersonation.pending', array_map(static fn (array $entry): array => ['expiresAt' => time() - 1] + $entry, $pending));

        $this->expectException(ImpersonationRefusedException::class);

        $this->enter($url);
    }

    public function testTheLinkCarriesNoReadableReusableCustomerId(): void
    {
        [, $customer] = $this->repAndCustomer();
        $customerId = (string) $customer->getId();

        $first = $this->impersonation->entryUrl((int) $customer->getId());
        $second = $this->impersonation->entryUrl((int) $customer->getId());

        foreach ([$first, $second] as $url) {
            parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);
            $names = array_keys($query);
            sort($names);

            self::assertSame(['_expiration', '_hash', 'token'], $names, 'The link holds a token and its signature, nothing else.');
            self::assertSame('/impersonation/start', parse_url($url, \PHP_URL_PATH));
            self::assertNotSame($customerId, $query['token']);
        }

        parse_str((string) parse_url($first, \PHP_URL_QUERY), $firstQuery);
        parse_str((string) parse_url($second, \PHP_URL_QUERY), $secondQuery);
        self::assertNotSame($firstQuery['token'], $secondQuery['token'], 'Each link has a token of its own.');
    }

    public function testOnlyACustomerAccountCanBeTargeted(): void
    {
        [$rep] = $this->repAndCustomer();
        $guest = $this->customer();
        $guest->setIsGuest(1)->save($this->getPropelConnection());
        $this->getService(SalesRepPortfolioService::class)->assignCustomers((int) $rep->getId(), [(int) $guest->getId()]);

        $this->expectException(ImpersonationRefusedException::class);

        $this->impersonation->entryUrl((int) $guest->getId());
    }

    public function testAnAnonymisedCustomerIsRefusedLikeAnyOtherWhoCannotBeTargeted(): void
    {
        [, $customer] = $this->repAndCustomer();
        $url = $this->impersonation->entryUrl((int) $customer->getId());
        $customer->setAnonymizedAt(new \DateTime())->save($this->getPropelConnection());

        // The link asked for before the anonymization opens nothing either.
        foreach ([fn (): string => $this->impersonation->entryUrl((int) $customer->getId()), fn (): object => $this->enter($url)] as $attempt) {
            try {
                $attempt();
                self::fail('An anonymised customer was impersonated.');
            } catch (ImpersonationRefusedException $refusal) {
                self::assertSame('You may not act on behalf of this customer.', $refusal->getMessage());
            }
        }

        self::assertNull($this->impersonation->current());
    }

    public function testAnImpersonationInsideAnotherIsRefused(): void
    {
        [$rep, $customer] = $this->repAndCustomer();
        $other = $this->customer();
        $this->getService(SalesRepPortfolioService::class)->assignCustomers((int) $rep->getId(), [(int) $other->getId()]);
        $this->enter($this->impersonation->entryUrl((int) $customer->getId()));

        $this->expectException(ImpersonationRefusedException::class);

        $this->impersonation->entryUrl((int) $other->getId());
    }

    public function testTheEndLogsItAndGivesTheSessionBackWhatItHeld(): void
    {
        [$rep, $customer] = $this->repAndCustomer();
        $ownAccount = $this->customer();
        $this->securityContext->setCustomerUser($ownAccount);
        $this->session->set(Session::SESSION_CART_ID_NAME, 424242);

        $marker = $this->enter($this->impersonation->entryUrl((int) $customer->getId()));
        self::assertNull($this->session->get(Session::SESSION_CART_ID_NAME), 'The impersonation starts on a cart of its own.');

        $this->impersonation->end(ImpersonationService::REASON_RESUMED);

        self::assertNull($this->impersonation->current());
        self::assertSame((int) $ownAccount->getId(), (int) $this->securityContext->getCustomerUser()?->getId());
        self::assertSame(424242, $this->session->get(Session::SESSION_CART_ID_NAME));
        self::assertSame((int) $rep->getId(), (int) $this->securityContext->getAdminUser()?->getId());

        $log = ImpersonationLogQuery::create()->findPk($marker->logId);
        self::assertNotNull($log?->getEndedAt());
        self::assertSame('resumed', $log->getEndReason());
    }

    public function testTheCodesOfOneVisitDoNotFollowTheRepToTheNextCustomer(): void
    {
        [, $customer] = $this->repAndCustomer();
        $this->session->setConsumedCoupons(['OWNCODE']);
        $this->session->set(ConsentAcceptanceStore::SESSION_KEY, ['terms' => ['accepted' => true]]);

        $this->enter($this->impersonation->entryUrl((int) $customer->getId()));
        self::assertSame([], $this->session->getConsumedCoupons(), 'The customer visit starts without codes.');
        self::assertFalse($this->session->has(ConsentAcceptanceStore::SESSION_KEY));

        $this->session->setConsumedCoupons(['FORTHISCUSTOMER']);
        $this->impersonation->end(ImpersonationService::REASON_RESUMED);

        self::assertSame(['OWNCODE'], $this->session->getConsumedCoupons());
        self::assertSame(['terms' => ['accepted' => true]], $this->session->get(ConsentAcceptanceStore::SESSION_KEY));
    }

    public function testTheDeliveryAndPaymentChoicesOfOneVisitDoNotFollowTheRepToTheNextCustomer(): void
    {
        [$rep, $customer] = $this->repAndCustomer();
        $next = $this->customer();
        $this->getService(SalesRepPortfolioService::class)->assignCustomers((int) $rep->getId(), [(int) $next->getId()]);
        $delivery = new DeliverySessionStorage($this->session);
        $choose = function (string $whose) use ($delivery): void {
            $delivery->setDeliveryData('address', $whose);

            foreach (['pickup', 'pickup_address', 'payment_module_option_choices', 'flexy.placed_order_id', 'coupon.free_product.cart_items.GIFT'] as $key) {
                $this->session->set($key, [$whose]);
            }
        };
        $held = fn (): array => array_filter([
            $delivery->getDeliveryData('address'),
            ...array_map(fn (string $key): mixed => $this->session->get($key)[0] ?? null, ['pickup', 'pickup_address', 'payment_module_option_choices', 'flexy.placed_order_id', 'coupon.free_product.cart_items.GIFT']),
        ]);

        $choose('own');
        $this->enter($this->impersonation->entryUrl((int) $customer->getId()));
        self::assertSame([], $held(), 'The customer visit starts without the choices of the administrator.');

        $choose('first customer');
        $this->impersonation->end(ImpersonationService::REASON_RESUMED);
        self::assertSame(array_fill(0, 6, 'own'), $held());

        $this->enter($this->impersonation->entryUrl((int) $next->getId()));
        self::assertSame([], $held(), 'The next customer starts without the choices of the first.');
    }

    public function testTheStartAndTheEndAreLoggedAndToldToTheModules(): void
    {
        [$rep, $customer] = $this->repAndCustomer();
        $told = [];
        $onStarted = static function (ImpersonationStartedEvent $event) use (&$told): void {
            $told[] = ['started', $event->marker->logId, $event->marker->customerId];
        };
        $onEnded = static function (ImpersonationEndedEvent $event) use (&$told): void {
            $told[] = ['ended', $event->marker->logId, $event->reason];
        };
        $this->dispatcher->addListener(ImpersonationStartedEvent::class, $onStarted);
        $this->dispatcher->addListener(ImpersonationEndedEvent::class, $onEnded);

        try {
            $marker = $this->enter($this->impersonation->entryUrl((int) $customer->getId()));
            $this->impersonation->end(ImpersonationService::REASON_RESUMED);
        } finally {
            $this->dispatcher->removeListener(ImpersonationStartedEvent::class, $onStarted);
            $this->dispatcher->removeListener(ImpersonationEndedEvent::class, $onEnded);
        }

        self::assertSame([
            ['started', $marker->logId, (int) $customer->getId()],
            ['ended', $marker->logId, ImpersonationService::REASON_RESUMED],
        ], $told);

        $log = ImpersonationLogQuery::create()->findPk($marker->logId);
        self::assertInstanceOf(ImpersonationLog::class, $log);
        self::assertSame((int) $rep->getId(), (int) $log->getAdminId());
        self::assertSame((int) $customer->getId(), (int) $log->getCustomerId());
        self::assertSame('10.0.0.7', $log->getIpAddress());
        self::assertNotNull($log->getStartedAt());
        self::assertNotNull($log->getEndedAt());
        self::assertSame(0, $log->getOrdersCount());
    }

    public function testTheEndIsReachableWhateverStateTheMarkerIsIn(): void
    {
        [, $customer] = $this->repAndCustomer();
        $this->enter($this->impersonation->entryUrl((int) $customer->getId()));
        $this->session->set('thelia.impersonation', ['nonsense' => true]);

        $this->impersonation->end(ImpersonationService::REASON_RESUMED);

        self::assertNull($this->securityContext->getCustomerUser());
        self::assertFalse($this->session->has('thelia.impersonation'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function forbiddenRoutes(): iterable
    {
        foreach (ImpersonationGuardListener::FORBIDDEN_ROUTES as $route) {
            yield $route => [$route];
        }
    }

    #[DataProvider('forbiddenRoutes')]
    public function testEachForbiddenActionIsRefusedWhateverAskedForIt(string $route): void
    {
        [, $customer] = $this->repAndCustomer();
        $this->enter($this->impersonation->entryUrl((int) $customer->getId()));

        $event = $this->requestEventFor($route);

        self::assertSame(Response::HTTP_FORBIDDEN, $event->getResponse()?->getStatusCode());
        self::assertNotNull($this->impersonation->current(), 'A refused action does not end the impersonation.');
    }

    public function testTheSameRoutesAreLeftAloneOutsideAnImpersonation(): void
    {
        self::assertNull($this->requestEventFor('account_password')->getResponse());
    }

    public function testACustomerTakenOutOfThePortfolioEndsTheImpersonation(): void
    {
        [$rep, $customer] = $this->repAndCustomer();
        $marker = $this->enter($this->impersonation->entryUrl((int) $customer->getId()));
        $manager = $this->getService(SalesRepPortfolioService::class);
        $manager->unassign((int) $rep->getId(), (int) $manager->assignments((int) $rep->getId())[0]->getId());

        $this->requestEventFor('index');

        self::assertNull($this->impersonation->current());
        self::assertNull($this->securityContext->getCustomerUser());
        self::assertSame('out_of_portfolio', ImpersonationLogQuery::create()->findPk($marker->logId)?->getEndReason());
    }

    public function testAnonymisingTheCustomerEndsTheImpersonationUnderWay(): void
    {
        [, $customer] = $this->repAndCustomer();
        $marker = $this->enter($this->impersonation->entryUrl((int) $customer->getId()));

        $this->requestEventFor('index');
        self::assertNotNull($this->impersonation->current(), 'An ordinary customer is still impersonated.');

        // Written elsewhere: the session keeps its copy of the customer.
        $this->getPropelConnection()->exec('UPDATE `customer` SET `anonymized_at` = NOW() WHERE `id` = '.(int) $customer->getId());

        $this->requestEventFor('index');

        self::assertNull($this->impersonation->current());
        self::assertNull($this->securityContext->getCustomerUser());
        self::assertSame(ImpersonationService::REASON_REVOKED, ImpersonationLogQuery::create()->findPk($marker->logId)?->getEndReason());
    }

    public function testTheAdministratorLeavingEndsTheImpersonation(): void
    {
        [, $customer] = $this->repAndCustomer();
        $marker = $this->enter($this->impersonation->entryUrl((int) $customer->getId()));
        $this->securityContext->clearAdminUser();

        $this->requestEventFor('index');

        self::assertNull($this->securityContext->getCustomerUser(), 'The customer does not outlive the administrator.');
        self::assertSame('admin_logout', ImpersonationLogQuery::create()->findPk($marker->logId)?->getEndReason());
    }

    /**
     * The logout of the theme must not run: it would sign out the account of the browser that the
     * end has just given back, and clear its remember-me cookie.
     */
    public function testSigningTheCustomerOutEndsTheImpersonationInsteadAndKeepsTheOwnAccount(): void
    {
        [$rep, $customer] = $this->repAndCustomer();
        $ownAccount = $this->customer();
        $this->securityContext->setCustomerUser($ownAccount);
        $marker = $this->enter($this->impersonation->entryUrl((int) $customer->getId()));

        $event = $this->requestEventFor('customer_logout');

        self::assertNull($this->impersonation->current());
        self::assertSame('resumed', ImpersonationLogQuery::create()->findPk($marker->logId)?->getEndReason());
        self::assertSame((int) $rep->getId(), (int) $this->securityContext->getAdminUser()?->getId());
        self::assertSame((int) $ownAccount->getId(), (int) $this->securityContext->getCustomerUser()?->getId());
        $response = $event->getResponse();
        self::assertInstanceOf(RedirectResponse::class, $response, 'Answered before the logout of the theme.');
        self::assertSame($this->impersonation->backOfficeUrl((int) $customer->getId()), $response->getTargetUrl());
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    /**
     * Named one by one: the list of the guard is the source of the data provider above, and a route
     * dropped from it would drop its case too.
     */
    public function testTheInvitationsOfACompanyAreRefused(): void
    {
        [, $customer] = $this->repAndCustomer();
        $this->enter($this->impersonation->entryUrl((int) $customer->getId()));

        foreach (['account_company_invite', 'account_company_invitation_accept', 'account_company_invitation_register'] as $route) {
            self::assertSame(Response::HTTP_FORBIDDEN, $this->requestEventFor($route)->getResponse()?->getStatusCode(), $route);
        }
    }

    public function testThePaymentFollowsTheSettingAndOnlyDuringAnImpersonation(): void
    {
        $deferred = $this->factory->paymentModule();
        $deferred->setFullNamespace(DeferredPaymentFixture::class)->save($this->getPropelConnection());
        $card = $this->factory->paymentModule();
        $policy = $this->getService(CustomerGroupPaymentPolicy::class);
        [, $customer] = $this->repAndCustomer();

        self::assertTrue($policy->isAllowed((int) $card->getId(), $customer), 'No impersonation: nothing changes.');

        $this->enter($this->impersonation->entryUrl((int) $customer->getId()));

        foreach ([
            'forbidden' => [false, false],
            'not a mode' => [false, false],
            'deferred' => [true, false],
            'allowed' => [true, true],
        ] as $mode => [$deferredAllowed, $cardAllowed]) {
            ConfigQuery::write('impersonation_payment_mode', $mode);
            $this->getService(ImpersonationPaymentGate::class)->reset();

            self::assertSame($deferredAllowed, $policy->isAllowed((int) $deferred->getId(), $customer), $mode.': deferred module');
            self::assertSame($cardAllowed, $policy->isAllowed((int) $card->getId(), $customer), $mode.': card module');
        }
    }

    public function testAnOrderPlacedDuringTheImpersonationIsCountedAndToldToTheCustomer(): void
    {
        [$rep, $customer] = $this->repAndCustomer();
        $marker = $this->enter($this->impersonation->entryUrl((int) $customer->getId()));
        $order = $this->factory->order($customer);
        $order->setPlacedByAdminId($rep->getId())->save($this->getPropelConnection());

        $mailer = $this->createMock(MailerFactory::class);
        $mailer->expects(self::once())->method('sendEmailToCustomer')->with(
            'order_placed_by_sales_rep',
            self::callback(static fn (Customer $to): bool => (int) $to->getId() === (int) $customer->getId()),
            self::callback(static fn (array $parameters): bool => (int) $parameters['order_id'] === (int) $order->getId()),
        );

        (new ImpersonatedOrderListener($this->impersonation, $mailer))->onOrderPlaced(new OrderEvent($order));

        self::assertSame(1, ImpersonationLogQuery::create()->findPk($marker->logId)?->getOrdersCount());
    }

    public function testTheCustomerIsToldWhoPlacedTheOrderInTheirLanguageOfTheShop(): void
    {
        $emailTemplate = $this->getService(TemplateHelperInterface::class)->getActiveMailTemplate()->getAbsolutePath();

        if (!is_file($emailTemplate.\DIRECTORY_SEPARATOR.'order_placed_by_sales_rep.html.twig')) {
            self::markTestSkipped('The installed e-mail template has no order_placed_by_sales_rep message yet.');
        }

        ConfigQuery::write('store_email', 'shop@example.com');
        ConfigQuery::resetCache();

        [$rep, $customer] = $this->repAndCustomer();
        $rep->setFirstname('Rita')->setLastname('Sales')->save($this->getPropelConnection());
        $this->enter($this->impersonation->entryUrl((int) $customer->getId()));
        $order = $this->factory->order($customer);
        $order->setPlacedByAdminId($rep->getId())->save($this->getPropelConnection());

        (new ImpersonatedOrderListener($this->impersonation, $this->getService(MailerFactory::class)))->onOrderPlaced(new OrderEvent($order));

        $mails = array_values(array_filter(
            self::getMailerMessages(),
            static fn ($message): bool => $message instanceof Email && \in_array((string) $customer->getEmail(), array_map(static fn ($address) => $address->getAddress(), $message->getTo()), true),
        ));
        self::assertCount(1, $mails);
        $mail = $mails[0];
        self::assertInstanceOf(Email::class, $mail);
        self::assertStringContainsString((string) $order->getRef(), (string) $mail->getSubject());

        foreach (['html' => (string) $mail->getHtmlBody(), 'text' => (string) $mail->getTextBody()] as $part => $body) {
            self::assertStringContainsString('Rita Sales', $body, $part.': the representative is named.');
            self::assertStringContainsString((string) $order->getRef(), $body, $part.': the order is named.');
            self::assertStringContainsString('shop@example.com', $body, $part.': the customer knows whom to ask.');
        }
    }

    public function testNoEmailIsSentWhenTheShopTurnedTheNotificationOff(): void
    {
        ConfigQuery::write(ImpersonatedOrderListener::NOTIFY_CONFIG_KEY, '0');
        [$rep, $customer] = $this->repAndCustomer();
        $marker = $this->enter($this->impersonation->entryUrl((int) $customer->getId()));
        $order = $this->factory->order($customer);
        $order->setPlacedByAdminId($rep->getId())->save($this->getPropelConnection());

        $mailer = $this->createMock(MailerFactory::class);
        $mailer->expects(self::never())->method('sendEmailToCustomer');

        (new ImpersonatedOrderListener($this->impersonation, $mailer))->onOrderPlaced(new OrderEvent($order));

        self::assertSame(1, ImpersonationLogQuery::create()->findPk($marker->logId)?->getOrdersCount(), 'The order is still counted.');
    }

    public function testAnOrderOfTheCustomerAloneIsNeitherCountedNorTold(): void
    {
        [, $customer] = $this->repAndCustomer();
        $marker = $this->enter($this->impersonation->entryUrl((int) $customer->getId()));
        $order = $this->factory->order($customer);

        $mailer = $this->createMock(MailerFactory::class);
        $mailer->expects(self::never())->method('sendEmailToCustomer');

        (new ImpersonatedOrderListener($this->impersonation, $mailer))->onOrderPlaced(new OrderEvent($order));

        self::assertSame(0, ImpersonationLogQuery::create()->findPk($marker->logId)?->getOrdersCount());
    }

    /**
     * @return array{Admin, Customer}
     */
    private function repAndCustomer(bool $withTheRight = true): array
    {
        $rep = $this->factory->restrictedAdmin(
            $withTheRight
                ? [AdminResources::CUSTOMER => [AccessManager::VIEW], AdminResources::CUSTOMER_IMPERSONATION => [AccessManager::VIEW]]
                : [AdminResources::CUSTOMER => [AccessManager::VIEW]],
        );
        $rep->setIsSalesRep(1)->save($this->getPropelConnection());
        $customer = $this->customer();
        $this->getService(SalesRepPortfolioService::class)->assignCustomers((int) $rep->getId(), [(int) $customer->getId()]);
        $this->securityContext->setAdminUser($rep);

        return [$rep, $customer];
    }

    private function customer(): Customer
    {
        return $this->factory->customer($this->factory->customerTitle());
    }

    private function enter(string $url): \Thelia\Domain\Sales\Impersonation\ImpersonationMarker
    {
        $request = Request::create($url, 'GET', [], [], [], ['REMOTE_ADDR' => '10.0.0.7']);
        $this->pushRequest($request);

        return $this->impersonation->start($request);
    }

    private function requestEventFor(string $route): RequestEvent
    {
        $request = Request::create('http://localhost/whatever');
        $request->attributes->set('_route', $route);
        $this->pushRequest($request);
        $event = new RequestEvent($this->createMock(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);

        $this->getService(ImpersonationGuardListener::class)->onRequest($event);

        return $event;
    }

    /**
     * Every request of the case is the main one, on the session of the case.
     */
    private function pushRequest(Request $request): void
    {
        $requestStack = $this->requestStack();

        while (null !== $requestStack->pop()) {
            // One request at a time.
        }

        $request->setSession($this->session);
        $requestStack->push($request);
    }

    private function requestStack(): RequestStack
    {
        return $this->getService('request_stack');
    }
}
