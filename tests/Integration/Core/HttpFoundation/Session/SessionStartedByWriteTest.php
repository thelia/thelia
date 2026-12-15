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

namespace Thelia\Tests\Integration\Core\HttpFoundation\Session;

use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Thelia\Core\HttpFoundation\Request as TheliaRequest;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Core\HttpFoundation\Session\SessionFactory;
use Thelia\Core\HttpFoundation\Session\SessionStorageFactory;
use Thelia\Model\Currency;
use Thelia\Model\CurrencyQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;

/**
 * A visitor who came without a session cookie has nothing in a session to read: reading
 * one must not start it, since a started session is a file on the server and a cookie
 * sent back. The first write starts it.
 */
final class SessionStartedByWriteTest extends IntegrationTestCase
{
    public function testReadingTheSessionOfAVisitorWithoutCookieStartsNothing(): void
    {
        $session = $this->sessionOfAVisitor(sentCookie: false);

        self::assertNull($session->get('anything'));
        self::assertSame('fallback', $session->get('anything', 'fallback'));
        self::assertFalse($session->has('anything'));
        self::assertSame([], $session->all());
        self::assertCount(0, $session);
        self::assertSame([], iterator_to_array($session));
        self::assertNull($session->remove('anything'));
        $session->clear();
        self::assertSame([], $session->getFlashBag()->all());
        self::assertSame([], $session->getFlashBag()->get('error'));
        self::assertSame([], $session->getFlashBag()->peekAll());
        self::assertFalse($session->getFlashBag()->has('error'));
        self::assertNull($session->getCustomerUser());
        self::assertNull($session->getAdminUser());

        self::assertFalse($session->isStarted(), 'only reads were made: the session must still be unstarted');
        self::assertFalse($session->exists());
    }

    public function testTheFirstWriteStartsTheSession(): void
    {
        $session = $this->sessionOfAVisitor(sentCookie: false);

        $session->set('cart.id', 42);

        self::assertTrue($session->isStarted());
        self::assertTrue($session->exists());
        self::assertSame(42, $session->get('cart.id'));
    }

    public function testASessionStartedInTheRequestIsStillReadAfterItIsSaved(): void
    {
        $session = $this->sessionOfAVisitor(sentCookie: false);
        $session->set('cart.id', 42);

        // What the session listener does before the response is sent.
        $session->save();

        self::assertFalse($session->isStarted());
        self::assertSame(42, $session->get('cart.id'), 'a terminate listener, a streamed response, still reads what the request wrote');
    }

    public function testAFlashMessageAddedBeforeTheSessionExistsStartsItAndIsReadBack(): void
    {
        $session = $this->sessionOfAVisitor(sentCookie: false);
        $flashBag = $session->getFlashBag();

        $flashBag->add('error', 'Out of stock');

        self::assertTrue($session->isStarted(), 'a flash message is a write');
        self::assertSame(['Out of stock'], $flashBag->peek('error'), 'the bag handed out before the start reads the session once it exists');
        self::assertSame(['Out of stock'], $session->getFlashBag()->get('error'));
    }

    public function testAVisitorWhoCameWithACookieReadsTheSessionAsBefore(): void
    {
        $session = $this->sessionOfAVisitor(sentCookie: true);

        $session->get('anything');

        self::assertTrue($session->isStarted(), 'a session the browser came back with is read');
    }

    public function testASessionNobodyToldAboutTheCookieStartsOnReadAsItAlwaysDid(): void
    {
        $session = new Session(new MockArraySessionStorage());

        $session->get('anything');

        self::assertTrue($session->isStarted());
    }

    public function testTheFactoryTellsTheSessionWhetherTheBrowserSentItsCookie(): void
    {
        $requestStack = new RequestStack();
        $factory = new SessionFactory($this->getService(SessionStorageFactory::class), $requestStack);
        $sessionName = $factory->createSession()->getName();

        $requestStack->push(TheliaRequest::create('/'));
        $withoutCookie = $factory->createSession();
        $requestStack->pop();

        $requestStack->push(TheliaRequest::create('/', cookies: [$sessionName => 'abc123']));
        $withCookie = $factory->createSession();
        $requestStack->pop();

        self::assertInstanceOf(Session::class, $withoutCookie);
        self::assertInstanceOf(Session::class, $withCookie);
        self::assertFalse($withoutCookie->exists());
        self::assertTrue($withCookie->exists());
    }

    public function testTheSessionServiceReadsThroughTheSessionOfTheRequestWithoutStartingIt(): void
    {
        [$requestSession, $service, $requestStack] = $this->sessionServiceBesideTheSessionOfARequest();

        self::assertNull($service->get('anything'));
        self::assertSame([], $service->getFlashBag()->all());

        self::assertFalse($requestSession->isStarted(), 'a read through the session service must not start the session of the request');
        self::assertFalse($service->isStarted());

        $requestStack->pop();
    }

    public function testAWriteThroughTheSessionServiceStartsTheSessionOfTheRequest(): void
    {
        [$requestSession, $service, $requestStack] = $this->sessionServiceBesideTheSessionOfARequest();

        $service->set('pickup', 'relay-1');

        self::assertTrue($requestSession->isStarted(), 'the session the browser will be sent the cookie of is the session of the request');

        $requestStack->pop();
    }

    public function testStartingTheSessionServiceStartsTheSessionOfTheRequest(): void
    {
        [$requestSession, $service, $requestStack] = $this->sessionServiceBesideTheSessionOfARequest();

        $service->start();

        self::assertTrue($requestSession->isStarted(), 'a login through the session service must land in the session of the request');

        $requestStack->pop();
    }

    public function testTheDefaultCurrencyIsNotWrittenButAnswered(): void
    {
        $session = $this->sessionOfAVisitor(sentCookie: false);
        $default = Currency::getDefaultCurrency();

        $session->setCurrency($default);

        self::assertFalse($session->isStarted(), 'the default currency is what a session without one answers anyway');
        self::assertSame($default->getId(), $session->getCurrency()->getId());
        self::assertSame($default->getId(), $session->getCurrency(false)->getId(), 'the currency of the request is the session currency for the rest of the request');
    }

    /**
     * The default currency is one object for the whole process: a cart created with the currency
     * of every request would be added to its carts until the process ends.
     */
    public function testTheCurrencyKeptForTheRequestIsACopyOfItsOwn(): void
    {
        $session = $this->sessionOfAVisitor(sentCookie: false);
        $default = Currency::getDefaultCurrency();

        $session->setCurrency($default);

        self::assertNotSame($default, $session->getCurrency());
        self::assertSame($default->getId(), $session->getCurrency()->getId());
        self::assertFalse($session->getCurrency()->isNew(), 'a cart saved with it must not insert a currency');
        self::assertSame($default->getCode(), $session->getCurrency()->getCode());
    }

    public function testAnotherCurrencyIsWritten(): void
    {
        $session = $this->sessionOfAVisitor(sentCookie: false);
        $other = $this->aCurrencyOtherThanTheDefault();

        $session->setCurrency($other);

        self::assertTrue($session->isStarted());
        self::assertSame($other->getId(), $session->getCurrency()->getId());
    }

    public function testTheDefaultCurrencyReplacesAnotherOneChosenBefore(): void
    {
        $session = $this->sessionOfAVisitor(sentCookie: false);
        $session->setCurrency($this->aCurrencyOtherThanTheDefault());
        $default = Currency::getDefaultCurrency();

        $session->setCurrency($default);

        self::assertSame($default->getId(), $session->get('thelia.current.currency')?->getId(), 'a visitor back on the default currency must not be answered the one chosen before');
    }

    /**
     * Two sessions, each of them the session of the main request of the other one's stack, as
     * after a kernel reboot leaves a session bound to the stack of the previous kernel: asking
     * the other one goes no further than that other one.
     */
    public function testTwoSessionsEachBoundToTheRequestOfTheOtherDoNotAskEachOtherForever(): void
    {
        $first = $this->sessionOfAVisitor(sentCookie: false);
        $second = $this->sessionOfAVisitor(sentCookie: false);
        foreach ([[$first, $second], [$second, $first]] as [$session, $sessionOfItsRequest]) {
            $request = TheliaRequest::create('/');
            $request->setSession($sessionOfItsRequest);
            $session->requestStack = new RequestStack();
            $session->requestStack->push($request);
        }

        self::assertNull($first->get('cart.id'));
        self::assertFalse($first->isStarted());

        $first->set('cart.id', 42);

        self::assertTrue($first->isStarted() || $second->isStarted());
        self::assertSame(42, $first->get('cart.id'));
    }

    private function sessionOfAVisitor(bool $sentCookie): Session
    {
        $session = new Session(new MockArraySessionStorage());
        $session->setBrowserSentCookie($sentCookie);

        return $session;
    }

    /**
     * @return array{Session, Session, RequestStack}
     */
    private function sessionServiceBesideTheSessionOfARequest(): array
    {
        $requestSession = $this->sessionOfAVisitor(sentCookie: false);
        $request = TheliaRequest::create('/');
        $request->setSession($requestSession);

        $requestStack = new RequestStack();
        $requestStack->push($request);

        $service = new Session(new MockArraySessionStorage());
        $service->requestStack = $requestStack;

        return [$requestSession, $service, $requestStack];
    }

    private function aCurrencyOtherThanTheDefault(): Currency
    {
        $other = CurrencyQuery::create()
            ->filterById(Currency::getDefaultCurrency()->getId(), \Propel\Runtime\ActiveQuery\Criteria::NOT_EQUAL)
            ->findOne();

        return $other ?? (new FixtureFactory($this->getPropelConnection()))->currency(['code' => 'CHF', 'symbol' => 'CHF']);
    }
}
