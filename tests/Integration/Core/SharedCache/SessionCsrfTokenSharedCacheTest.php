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

namespace Thelia\Tests\Integration\Core\SharedCache;

use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManager;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Csrf\SameOriginCsrfTokenManager;
use Symfony\Component\Security\Csrf\TokenStorage\ClearableTokenStorageInterface;
use Symfony\Component\Security\Csrf\TokenStorage\SessionTokenStorage;
use Symfony\Component\Security\Csrf\TokenStorage\TokenStorageInterface;
use Thelia\Core\HttpFoundation\Request as TheliaRequest;
use Thelia\Core\SharedCache\SessionCsrfTokens;
use Thelia\Core\SharedCache\SessionCsrfTokenStorage;
use Thelia\Core\SharedCache\SharedCacheKeyCollector;
use Thelia\Core\SharedCache\SharedCacheListener;
use Thelia\Core\SharedCache\SharedCacheMode;
use Thelia\Core\SharedCache\SharedCachePolicy;
use Thelia\Domain\Pricing\CatalogActivity;
use Thelia\Domain\Pricing\CatalogActivityProbe;
use Thelia\Model\ConfigQuery;
use Thelia\Test\IntegrationTestCase;

/**
 * A page that holds the CSRF token of a form kept in the session of the visitor is never shared:
 * every other visitor would get a token their session does not know, and their form would be
 * refused. A token whose id is stateless is the same for everyone and keeps the page shared.
 */
final class SessionCsrfTokenSharedCacheTest extends IntegrationTestCase
{
    protected function tearDown(): void
    {
        ConfigQuery::resetCache();

        parent::tearDown();
    }

    public function testAPageThatHoldsASessionBoundTokenKeepsItsPersonalAnswer(): void
    {
        ConfigQuery::write(SharedCacheMode::CONFIG_KEY, SharedCacheMode::ENABLED->value);
        $tokens = new SessionCsrfTokens();
        $this->managerOver($tokens)->getToken('thelia_newsletter');
        $response = $this->sessionResponse();

        $this->handle($response, $tokens);

        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertFalse($response->headers->hasCacheControlDirective('public'));
        self::assertNotSame([], $response->headers->getCookies());
    }

    public function testAPageThatHoldsAStatelessTokenIsStillShared(): void
    {
        ConfigQuery::write(SharedCacheMode::CONFIG_KEY, SharedCacheMode::ENABLED->value);
        $tokens = new SessionCsrfTokens();
        $this->managerOver($tokens)->getToken('thelia_cart_add');
        $response = $this->sessionResponse();

        $this->handle($response, $tokens);

        self::assertFalse($tokens->wereHandedOut());
        self::assertTrue($response->headers->hasCacheControlDirective('public'));
        self::assertSame([], $response->headers->getCookies());
    }

    public function testAnnouncingStaysSilentOnAPageThatHoldsASessionBoundToken(): void
    {
        ConfigQuery::write(SharedCacheMode::CONFIG_KEY, SharedCacheMode::ANNOUNCE->value);
        $tokens = new SessionCsrfTokens();
        $this->managerOver($tokens)->refreshToken('thelia_contact');
        $response = $this->sessionResponse();

        $this->handle($response, $tokens);

        self::assertFalse($response->headers->has('Surrogate-Control'));
    }

    public function testOnlyATokenPutInThePageCounts(): void
    {
        $tokens = new SessionCsrfTokens();
        $inner = $this->createMock(ClearableTokenStorageInterface::class);
        $inner->expects(self::once())->method('hasToken')->with('thelia_newsletter')->willReturn(true);
        $inner->expects(self::once())->method('removeToken')->with('thelia_newsletter')->willReturn('abc');
        $inner->expects(self::once())->method('clear');
        $storage = new SessionCsrfTokenStorage($inner, $tokens);

        self::assertTrue($storage->hasToken('thelia_newsletter'));
        self::assertSame('abc', $storage->removeToken('thelia_newsletter'));
        $storage->clear();

        self::assertFalse($tokens->wereHandedOut());
    }

    public function testTheStateIsForgottenBetweenTwoRequests(): void
    {
        $tokens = new SessionCsrfTokens();
        $tokens->handOut();

        $tokens->reset();

        self::assertFalse($tokens->wereHandedOut());
    }

    public function testTheFormsOfTheShopTellThePolicyOfTheTokensTheyKeepInTheSession(): void
    {
        $storage = static::getContainer()->get(TokenStorageInterface::class);
        /** @var SessionCsrfTokens $tokens */
        $tokens = $this->getService(SessionCsrfTokens::class);
        /** @var CsrfTokenManagerInterface $manager */
        $manager = $this->getService('security.csrf.token_manager');
        /** @var SharedCachePolicy $policy */
        $policy = $this->getService(SharedCachePolicy::class);
        /** @var SharedCacheKeyCollector $collector */
        $collector = $this->getService(SharedCacheKeyCollector::class);
        $collector->reset();
        $tokens->reset();
        $request = $this->request();

        try {
            self::assertInstanceOf(SessionCsrfTokenStorage::class, $storage);
            self::assertTrue($policy->isShareable($request, new Response()));

            $manager->getToken('thelia_newsletter_'.bin2hex(random_bytes(4)));

            self::assertTrue($tokens->wereHandedOut());
            self::assertFalse($policy->isShareable($request, new Response()));
        } finally {
            $tokens->reset();
            $collector->reset();
        }
    }

    private function managerOver(SessionCsrfTokens $tokens): CsrfTokenManagerInterface
    {
        $requestStack = new RequestStack();
        $request = $this->request();
        $request->setSession(new Session(new MockArraySessionStorage()));
        $requestStack->push($request);

        return new SameOriginCsrfTokenManager(
            $requestStack,
            null,
            new CsrfTokenManager(null, new SessionCsrfTokenStorage(new SessionTokenStorage($requestStack), $tokens)),
            ['submit', 'thelia_cart_add'],
        );
    }

    private function handle(Response $response, SessionCsrfTokens $tokens): void
    {
        $probe = $this->createStub(CatalogActivityProbe::class);
        $probe->method('read')->willReturn(new CatalogActivity(
            hasActivePublicRule: false,
            hasActiveNamedRule: false,
            hasActiveReservedSale: false,
            hasCustomerGroupPrices: false,
            hasDiscountedCustomerGroup: false,
            hasCategoryRestrictions: false,
            defaultCustomerGroupId: null,
        ));
        $collector = new SharedCacheKeyCollector(SharedCacheKeyCollector::READABLE_PREFIXES);
        $policy = new SharedCachePolicy($probe, $collector, SharedCachePolicy::SENSITIVE_PREFIXES, [], $tokens);

        (new SharedCacheListener($policy, $collector))
            ->onKernelResponse(new ResponseEvent(self::$kernel, $this->request(), HttpKernelInterface::MAIN_REQUEST, $response));
    }

    private function request(): Request
    {
        $request = TheliaRequest::create('/');
        $request->attributes->set('_view', 'index');

        return $request;
    }

    private function sessionResponse(): Response
    {
        $response = new Response('<html></html>');
        $response->setPrivate();
        $response->setMaxAge(0);
        $response->headers->addCacheControlDirective('must-revalidate');
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');
        $response->headers->setCookie(Cookie::create('PHPSESSID', 'abc', 0, '/', null, false, true, false, 'lax'));

        return $response;
    }
}
