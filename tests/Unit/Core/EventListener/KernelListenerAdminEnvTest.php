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

namespace Thelia\Tests\Unit\Core\EventListener;

use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Thelia\Core\Event\IsAdminEnvEvent;
use Thelia\Core\EventListener\KernelListener;
use Thelia\Core\HttpFoundation\Request;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Core\HttpFoundation\Session\SessionFactory;
use Thelia\Core\HttpFoundation\Session\SessionManager;
use Thelia\Core\Translation\Translator;
use Thelia\Domain\Localization\Service\LangService;

/**
 * A module adjusts the detection of the back office by listening to IsAdminEnvEvent: what it
 * answers has to be what the rest of the request reads.
 */
final class KernelListenerAdminEnvTest extends TestCase
{
    private bool $isAdminEnv;

    protected function setUp(): void
    {
        $this->isAdminEnv = Request::$isAdminEnv;
    }

    protected function tearDown(): void
    {
        Request::$isAdminEnv = $this->isAdminEnv;
    }

    public function testAFrontPageWhoseUrlContainsAdminIsNotTheBackOffice(): void
    {
        Request::$isAdminEnv = true;

        $this->handle('/administrative-fees.html');

        self::assertFalse(Request::$isAdminEnv);
    }

    public function testAPageOfTheBackOfficeIs(): void
    {
        Request::$isAdminEnv = false;

        $this->handle('/admin/catalog');

        self::assertTrue(Request::$isAdminEnv);
    }

    public function testAListenerDecidesThroughTheEvent(): void
    {
        $this->handle('/manage/catalog', static function (IsAdminEnvEvent $event): void {
            $event->setIsAdminEnv(true);
        });
        self::assertTrue(Request::$isAdminEnv);

        $this->handle('/admin/catalog', static function (IsAdminEnvEvent $event): void {
            $event->setIsAdminEnv(false);
        });
        self::assertFalse(Request::$isAdminEnv);
    }

    public function testAListenerReadsTheDetectionInTheFlagAndMayWriteIt(): void
    {
        $read = null;

        $this->handle('/admin/catalog', static function () use (&$read): void {
            $read = Request::$isAdminEnv;
            Request::$isAdminEnv = false;
        });

        self::assertTrue($read);
        self::assertFalse(Request::$isAdminEnv, 'a flag a listener wrote itself is kept');
    }

    private function handle(string $uri, ?callable $listener = null): void
    {
        $dispatcher = new EventDispatcher();

        if (null !== $listener) {
            $dispatcher->addListener(IsAdminEnvEvent::class, $listener);
        }

        $sessionManager = $this->createStub(SessionManager::class);
        $sessionManager->method('sessionIsStartable')->willReturn(true);

        $request = Request::create($uri);
        $request->setSession(new Session(new MockArraySessionStorage()));
        $kernel = $this->createStub(HttpKernelInterface::class);

        $kernelListener = new KernelListener(
            $kernel,
            $this->createStub(Translator::class),
            $dispatcher,
            $this->createStub(LangService::class),
            $sessionManager,
            (new \ReflectionClass(SessionFactory::class))->newInstanceWithoutConstructor(),
            sys_get_temp_dir(),
            false,
            'test',
        );

        $kernelListener->initializeLanguageAndAdmin(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
    }
}
