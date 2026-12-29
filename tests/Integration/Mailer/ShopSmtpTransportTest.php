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

namespace Thelia\Tests\Integration\Mailer;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\TransportFactoryInterface;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Thelia\Core\Security\Encryption\SecretCipher;
use Thelia\Core\Security\Encryption\StoredSecret;
use Thelia\Mailer\Transport\ShopSmtpTransport;
use Thelia\Mailer\Transport\ShopSmtpTransportFactory;
use Thelia\Model\ConfigQuery;
use Thelia\Test\IntegrationTestCase;

/**
 * The mail server set in the back office is read when a mail is sent: a password that cannot be
 * decrypted (the key is missing, or was changed) fails that mail, not the compilation of the
 * container, which every page and every command wait for.
 */
final class ShopSmtpTransportTest extends IntegrationTestCase
{
    private const PASSWORD = 'p@ss:w/rd%41';

    protected function setUp(): void
    {
        parent::setUp();

        ConfigQuery::enableSmtp();
        ConfigQuery::setSmtpHost('mail.example.com');
        ConfigQuery::setSmtpPort('587');
        ConfigQuery::setSmtpUsername('shop@example.com');
        ConfigQuery::setSmtpPassword(self::PASSWORD);
        ConfigQuery::resetCache();
    }

    protected function tearDown(): void
    {
        StoredSecret::useCipher(static fn (): SecretCipher => static::getContainer()->get(SecretCipher::class));
        ConfigQuery::resetCache();

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function keysThatOpenNothing(): iterable
    {
        yield 'no key' => [null];
        yield 'another key' => [SecretCipher::generateKey()];
        yield 'not a key' => ['not-a-key'];
    }

    #[DataProvider('keysThatOpenNothing')]
    public function testAPasswordThatCannotBeReadFailsTheMailOnlyAndSaysNoSecret(?string $key): void
    {
        $stored = (string) $this->getPropelConnection()->query("SELECT `value` FROM `config` WHERE `name` = 'smtp.password'")->fetchColumn();
        self::assertTrue(SecretCipher::isEncrypted($stored));
        StoredSecret::useCipher(static fn (): SecretCipher => new SecretCipher($key));

        $dsn = ShopSmtpTransportFactory::shopDsn();
        $transport = $this->getService('mailer.transport_factory')->fromString($dsn);

        try {
            $transport->send($this->mail());
            self::fail('The mail cannot leave without its password.');
        } catch (TransportExceptionInterface $refused) {
            self::assertStringContainsString('SMTP password', $refused->getMessage());
            $said = $dsn.$transport;

            for ($exception = $refused; null !== $exception; $exception = $exception->getPrevious()) {
                $said .= $exception->getMessage();
            }

            foreach (array_filter([self::PASSWORD, $stored, $key]) as $secret) {
                self::assertStringNotContainsString($secret, $said);
            }
        }
    }

    public function testTheSettingsAreHandedAsTheyAreAndReadAgainWhenTheyChange(): void
    {
        $factory = $this->recordingFactory();
        $transport = new ShopSmtpTransport($factory);

        $transport->send($this->mail());
        $transport->send($this->mail());

        self::assertEquals([new Dsn('smtp', 'mail.example.com', 'shop@example.com', self::PASSWORD, 587)], $factory->created, 'One connection for the mails of a worker.');

        ConfigQuery::setSmtpHost('other.example.com');
        ConfigQuery::setSmtpUsername('');
        $transport->send($this->mail());

        self::assertEquals(new Dsn('smtp', 'other.example.com', null, null, 587), $factory->created[1] ?? null);
    }

    public function testAShopWithoutAMailServerOfItsOwnKeepsTheLocalOne(): void
    {
        ConfigQuery::disableSmtp();

        self::assertSame('smtp://localhost:25', ShopSmtpTransportFactory::shopDsn());
    }

    private function mail(): Email
    {
        return (new Email())->from('shop@example.com')->to('customer@example.com')->subject('Order')->text('Thank you');
    }

    /**
     * @return TransportFactoryInterface&object{created: list<Dsn>}
     */
    private function recordingFactory(): TransportFactoryInterface
    {
        return new class implements TransportFactoryInterface {
            /** @var list<Dsn> */
            public array $created = [];

            public function create(Dsn $dsn): TransportInterface
            {
                $this->created[] = $dsn;

                return new class implements TransportInterface {
                    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
                    {
                        return null;
                    }

                    public function __toString(): string
                    {
                        return 'recording';
                    }
                };
            }

            public function supports(Dsn $dsn): bool
            {
                return true;
            }
        };
    }
}
