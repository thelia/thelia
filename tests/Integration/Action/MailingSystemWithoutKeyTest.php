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

namespace Thelia\Tests\Integration\Action;

use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\MailingSystem\MailingSystemEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Security\Encryption\EncryptionKeyException;
use Thelia\Core\Security\Encryption\SecretCipher;
use Thelia\Core\Security\Encryption\StoredSecret;
use Thelia\Model\ConfigQuery;
use Thelia\Test\IntegrationTestCase;

/**
 * A nested rollback is only real outside the test transaction, so the settings are put back by hand.
 */
final class MailingSystemWithoutKeyTest extends IntegrationTestCase
{
    private const SETTINGS = ['smtp.enabled', 'smtp.host', 'smtp.port', 'smtp.username', 'smtp.password'];

    protected bool $useTransaction = false;

    private array $previous = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::SETTINGS as $name) {
            $this->previous[$name] = ConfigQuery::create()->findOneByName($name)?->getStoredValue();
        }
    }

    protected function tearDown(): void
    {
        StoredSecret::useCipher(static fn (): SecretCipher => static::getContainer()->get(SecretCipher::class));

        foreach ($this->previous as $name => $value) {
            if (null === $value) {
                ConfigQuery::create()->filterByName($name)->delete();

                continue;
            }

            $setting = ConfigQuery::create()->findOneByName($name);
            $setting?->setValue($value)->save();
        }

        ConfigQuery::resetCache();

        parent::tearDown();
    }

    public function testARefusedPasswordLeavesTheOtherSettingsAsTheyWere(): void
    {
        ConfigQuery::enableSmtp();
        ConfigQuery::setSmtpHost('old.example.com');
        ConfigQuery::setSmtpUsername('old-user');
        StoredSecret::useCipher(static fn (): SecretCipher => new SecretCipher(null));

        $event = new MailingSystemEvent();
        $event->setEnabled(false);
        $event->setHost('new.example.com');
        $event->setPort('587');
        $event->setEncryption('tls');
        $event->setUsername('new-user');
        $event->setPassword('new-password');
        $event->setAuthMode('login');
        $event->setTimeout('30');
        $event->setSourceIp('');

        try {
            $this->getService(EventDispatcherInterface::class)->dispatch($event, TheliaEvents::MAILING_SYSTEM_UPDATE);
            self::fail('A new password cannot be stored without a key.');
        } catch (EncryptionKeyException) {
        }

        self::assertSame('old.example.com', ConfigQuery::getSmtpHost());
        self::assertSame('old-user', ConfigQuery::getSmtpUsername());
        self::assertTrue(ConfigQuery::isSmtpEnable());
        self::assertSame('old.example.com', ConfigQuery::create()->findOneByName('smtp.host')?->getStoredValue());
    }
}
