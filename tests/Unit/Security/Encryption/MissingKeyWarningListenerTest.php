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

namespace Thelia\Tests\Unit\Security\Encryption;

use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Contracts\EventDispatcher\Event;
use Thelia\Core\Security\Encryption\MissingKeyWarningListener;
use Thelia\Core\Security\Encryption\SecretCipher;

final class MissingKeyWarningListenerTest extends TestCase
{
    public function testWarnsAtBootWhenNoKeyIsSet(): void
    {
        $handler = new TestHandler();

        $this->listener(null, $handler, new ArrayAdapter())->onBoot(new Event());

        self::assertTrue($handler->hasRecordThatContains('THELIA_ENCRYPTION_KEY', Level::Warning));
    }

    public function testWarnsWhenTheKeyIsInvalid(): void
    {
        $handler = new TestHandler();

        $this->listener('not-a-key', $handler, new ArrayAdapter())->onBoot(new Event());

        self::assertCount(1, $handler->getRecords());
    }

    public function testSaysNothingWithAKey(): void
    {
        $handler = new TestHandler();

        $this->listener(SecretCipher::generateKey(), $handler, new ArrayAdapter())->onBoot(new Event());

        self::assertSame([], $handler->getRecords());
    }

    public function testWarnsOnceWhileTheShopKeepsBooting(): void
    {
        $handler = new TestHandler();
        $cache = new ArrayAdapter();

        $this->listener(null, $handler, $cache)->onBoot(new Event());
        $this->listener(null, $handler, $cache)->onBoot(new Event());

        self::assertCount(1, $handler->getRecords());
    }

    private function listener(?string $key, TestHandler $handler, ArrayAdapter $cache): MissingKeyWarningListener
    {
        return new MissingKeyWarningListener(new SecretCipher($key), new Logger('test', [$handler]), $cache);
    }
}
