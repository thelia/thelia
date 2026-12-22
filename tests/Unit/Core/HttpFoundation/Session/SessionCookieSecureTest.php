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

namespace Thelia\Tests\Unit\Core\HttpFoundation\Session;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorage;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\EventListener\SessionListener;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Thelia\Core\HttpFoundation\Request;
use Thelia\Core\HttpFoundation\Session\SessionFactory;
use Thelia\Core\HttpFoundation\Session\SessionStorageFactory;
use Thelia\Model\ConfigQuery;

/**
 * The session cookie a browser receives, from the storage of the shop to the session listener of
 * Symfony that writes it on the response. The test environment replaces the storage by a mock
 * that sets no cookie option, so these tests ask for the one of production, each in a process of
 * its own: the options are php settings, and php refuses them once some output is sent.
 */
#[RunTestsInSeparateProcesses]
final class SessionCookieSecureTest extends TestCase
{
    private const PROXY = '10.0.0.1';

    private string $savePath;

    protected function setUp(): void
    {
        $_SERVER['APP_ENV'] = 'prod';
        ini_set('session.cookie_secure', '0');
        ConfigQuery::initCache(['session_config.lifetime' => '0', 'session_config.save_path' => '']);

        $this->savePath = sys_get_temp_dir().'/'.uniqid('thelia-session-', true);
        mkdir($this->savePath);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->savePath);
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: string, 2: bool}>
     */
    public static function shops(): iterable
    {
        yield 'auto, over https' => [['cookie_secure' => 'auto'], 'https://shop.example.com/', true];
        yield 'auto, over http' => [['cookie_secure' => 'auto'], 'http://shop.example.com/', false];
        yield 'nothing set, over https' => [[], 'https://shop.example.com/', true];
        yield 'nothing set, over http' => [[], 'http://shop.example.com/', false];
        yield 'always, over http' => [['cookie_secure' => true], 'http://shop.example.com/', true];
        yield 'never, over https' => [['cookie_secure' => false], 'https://shop.example.com/', false];
    }

    /**
     * @param array<string, mixed> $sessionOptions
     */
    #[DataProvider('shops')]
    public function testTheSessionCookieIsSecureWhenTheShopAnswersOverHttps(array $sessionOptions, string $uri, bool $expected): void
    {
        $cookie = $this->sessionCookieOf(Request::create($uri), $sessionOptions);

        self::assertSame($expected, $cookie->isSecure());
        self::assertSame($expected, session_get_cookie_params()['secure'], 'a session saved after the response is written by php itself');
        self::assertTrue($cookie->isHttpOnly());
        self::assertSame(Cookie::SAMESITE_LAX, $cookie->getSameSite());
    }

    public function testHttpsEndedAtATrustedProxyCounts(): void
    {
        SymfonyRequest::setTrustedProxies([self::PROXY], SymfonyRequest::HEADER_X_FORWARDED_PROTO);

        self::assertTrue($this->sessionCookieOf($this->forwardedRequest(), ['cookie_secure' => 'auto'])->isSecure());
    }

    public function testTheHeaderOfAProxyNobodyDeclaredDoesNot(): void
    {
        SymfonyRequest::setTrustedProxies([], SymfonyRequest::HEADER_X_FORWARDED_PROTO);

        self::assertFalse($this->sessionCookieOf($this->forwardedRequest(), ['cookie_secure' => 'auto'])->isSecure());
    }

    public function testOverHttpTheSettingOfPhpIsKept(): void
    {
        ini_set('session.cookie_secure', '1');

        self::assertTrue($this->sessionCookieOf(Request::create('http://shop.example.com/'), ['cookie_secure' => 'auto'])->isSecure());
    }

    public function testAStorageIsBuiltWithoutARequest(): void
    {
        $storage = (new SessionStorageFactory($this->savePath, ['cookie_secure' => 'auto']))->createStorage(null);

        self::assertInstanceOf(NativeSessionStorage::class, $storage);
        self::assertFalse(session_get_cookie_params()['secure']);
    }

    private function forwardedRequest(): Request
    {
        return Request::create('http://shop.example.com/', server: [
            'REMOTE_ADDR' => self::PROXY,
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ]);
    }

    /**
     * @param array<string, mixed> $sessionOptions
     */
    private function sessionCookieOf(Request $request, array $sessionOptions): Cookie
    {
        $requestStack = new RequestStack();
        $requestStack->push($request);

        $session = (new SessionFactory(new SessionStorageFactory($this->savePath, $sessionOptions), $requestStack))->createSession();
        $request->setSession($session);
        $session->set('cart.id', 42);

        $response = new Response();
        $listener = new SessionListener(new Container(), false, $sessionOptions + ['cookie_httponly' => true, 'cookie_samesite' => Cookie::SAMESITE_LAX]);
        $listener->onKernelResponse(new ResponseEvent(
            $this->createStub(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            $response,
        ));

        $cookies = $response->headers->getCookies();
        self::assertCount(1, $cookies);
        self::assertSame($session->getName(), $cookies[0]->getName());

        return $cookies[0];
    }
}
