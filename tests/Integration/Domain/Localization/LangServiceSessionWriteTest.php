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

namespace Thelia\Tests\Integration\Domain\Localization;

use Propel\Runtime\ActiveQuery\Criteria;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Thelia\Core\HttpFoundation\Request;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Domain\Localization\Service\LangService;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Lang;
use Thelia\Model\LangQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;

/**
 * The language a request gives anyway - the default one, or the language of the domain - is
 * not written to the session: a visitor who only reads pages keeps none. A language the
 * request alone would not give is written, as it always was.
 */
final class LangServiceSessionWriteTest extends IntegrationTestCase
{
    private const FRENCH_DOMAIN = 'http://fr.example.com';

    private RequestStack $requestStack;
    private LangService $langService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->requestStack = new RequestStack();
        $this->langService = new LangService($this->requestStack, new NullLogger());
        Request::$isAdminEnv = false;
    }

    protected function tearDown(): void
    {
        ConfigQuery::resetCache();

        parent::tearDown();
    }

    public function testTheDefaultLanguageIsNotWrittenButAnsweredForTheRequest(): void
    {
        $session = $this->sessionOfARequestTo('http://shop.example.com/');
        $default = Lang::getDefaultLanguage();

        $this->langService->setLang($default);

        self::assertFalse($session->isStarted(), 'the default language must not start a session');
        self::assertSame($default->getId(), $session->getLang()->getId());
        self::assertSame($default->getId(), $session->getLang(false)?->getId(), 'the language of the request is the session language for the rest of the request');
        self::assertSame($default->getLocale(), $this->requestStack->getMainRequest()?->getLocale());
    }

    public function testTheLanguageKeptForTheRequestIsACopyOfItsOwn(): void
    {
        $session = $this->sessionOfARequestTo('http://shop.example.com/');
        $default = Lang::getDefaultLanguage();

        $this->langService->setLang($default);

        self::assertNotSame($default, $session->getLang(), 'the default language is one object for the whole process');
        self::assertSame($default->getId(), $session->getLang()->getId());
        self::assertFalse($session->getLang()->isNew());
        self::assertSame($default->getLocale(), $session->getLang()->getLocale());
    }

    public function testAnotherLanguageIsWritten(): void
    {
        $session = $this->sessionOfARequestTo('http://shop.example.com/');
        $other = $this->aLanguageOtherThanTheDefault();

        $this->langService->setLang($other);

        self::assertTrue($session->isStarted());
        self::assertSame($other->getId(), $session->get('thelia.current.lang')?->getId());
    }

    public function testTheDefaultLanguageReplacesAnotherOneChosenBefore(): void
    {
        $session = $this->sessionOfARequestTo('http://shop.example.com/');
        $this->langService->setLang($this->aLanguageOtherThanTheDefault());
        $default = Lang::getDefaultLanguage();

        $this->langService->setLang($default);

        self::assertSame($default->getId(), $session->get('thelia.current.lang')?->getId(), 'a visitor back on the default language must not be answered the one chosen before');
    }

    public function testTheLanguageOfTheDomainIsNotWritten(): void
    {
        ConfigQuery::write('one_domain_foreach_lang', '1');
        $french = $this->aLanguageOtherThanTheDefault();
        $french->setUrl(self::FRENCH_DOMAIN)->save();
        $session = $this->sessionOfARequestTo(self::FRENCH_DOMAIN.'/');

        $this->langService->setLang($french);

        self::assertFalse($session->isStarted(), 'the domain gives this language on every request');
        self::assertSame($french->getId(), $session->getLang()->getId());
    }

    public function testTheDefaultLanguageOnTheDomainOfAnotherIsWritten(): void
    {
        ConfigQuery::write('one_domain_foreach_lang', '1');
        $french = $this->aLanguageOtherThanTheDefault();
        $french->setUrl(self::FRENCH_DOMAIN)->save();
        $session = $this->sessionOfARequestTo(self::FRENCH_DOMAIN.'/');

        $this->langService->setLang(Lang::getDefaultLanguage());

        self::assertTrue($session->isStarted(), 'this domain gives French: another language is a choice to remember');
    }

    private function sessionOfARequestTo(string $url): Session
    {
        $session = new Session(new MockArraySessionStorage());
        $session->setBrowserSentCookie(false);

        $request = Request::create($url);
        $request->setSession($session);
        $this->requestStack->push($request);

        return $session;
    }

    private function aLanguageOtherThanTheDefault(): Lang
    {
        $other = LangQuery::create()
            ->filterByActive(true)
            ->filterById(Lang::getDefaultLanguage()->getId(), Criteria::NOT_EQUAL)
            ->findOne();

        return $other ?? (new FixtureFactory($this->getPropelConnection()))->lang(['title' => 'Deutsch', 'code' => 'de', 'locale' => 'de_DE']);
    }
}
