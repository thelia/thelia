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

namespace Thelia\Tests\Integration\Core\EventListener;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Thelia\Core\EventListener\KernelListener;
use Thelia\Core\EventListener\RequestListener;
use Thelia\Core\EventListener\ResponseListener;
use Thelia\Core\HttpFoundation\Request as TheliaRequest;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Test\IntegrationTestCase;

/**
 * What runs on every request of the front office must leave a visitor who only reads pages
 * without a session: no session started up front, nothing written for them on the way out.
 */
final class AnonymousVisitorSessionTest extends IntegrationTestCase
{
    public function testASessionIsNotStartedUpFrontForAVisitorWithoutCookie(): void
    {
        [$request, $session] = $this->requestOfAVisitor(sentCookie: false);

        $this->getService(KernelListener::class)->warmupSession($this->requestEvent($request));

        self::assertFalse($session->isStarted());
        self::assertTrue($session->isUsable(), 'the listeners of the request may still read it, and write it: the first write starts it');
    }

    public function testTheSessionABrowserCameBackWithIsStartedUpFront(): void
    {
        [$request, $session] = $this->requestOfAVisitor(sentCookie: true);

        $this->getService(KernelListener::class)->warmupSession($this->requestEvent($request));

        self::assertTrue($session->isStarted());
    }

    public function testThePageReadIsNotRememberedForAVisitorWithoutSession(): void
    {
        [$request, $session] = $this->requestOfAVisitorOnAPageOfTheShop(sentCookie: false);

        $this->getService(RequestListener::class)->registerPreviousUrl($this->responseEvent($request));

        self::assertFalse($session->isStarted(), 'remembering the page read must not open a session');
    }

    public function testThePageReadIsRememberedForAVisitorWithASession(): void
    {
        [$request, $session] = $this->requestOfAVisitorOnAPageOfTheShop(sentCookie: true);

        $this->getService(RequestListener::class)->registerPreviousUrl($this->responseEvent($request));

        self::assertSame('http://localhost/', $session->getReturnToUrl());
    }

    public function testTheCartCookieInstructionIsRemovedOnceApplied(): void
    {
        [$request, $session] = $this->requestOfAVisitor(sentCookie: true);
        $session->set('cart_use_cookie', '');

        (new ResponseListener())->beforeResponse($this->responseEvent($request));

        self::assertFalse($session->has('cart_use_cookie'), 'a key left with a null value keeps the session non-empty, so written');
    }

    /**
     * @return array{TheliaRequest, Session}
     */
    private function requestOfAVisitor(bool $sentCookie): array
    {
        $session = new Session(new MockArraySessionStorage());
        $session->setBrowserSentCookie($sentCookie);

        $request = TheliaRequest::create('http://localhost/', cookies: $sentCookie ? [$session->getName() => 'abc123'] : []);
        $request->setSession($session);

        return [$request, $session];
    }

    /**
     * @return array{TheliaRequest, Session}
     */
    private function requestOfAVisitorOnAPageOfTheShop(bool $sentCookie): array
    {
        [$request, $session] = $this->requestOfAVisitor($sentCookie);
        $session->markUsable();

        return [$request, $session];
    }

    private function requestEvent(TheliaRequest $request): RequestEvent
    {
        return new RequestEvent(self::$kernel, $request, HttpKernelInterface::MAIN_REQUEST);
    }

    private function responseEvent(TheliaRequest $request): ResponseEvent
    {
        return new ResponseEvent(self::$kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response());
    }
}
