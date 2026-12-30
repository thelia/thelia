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

namespace Thelia\Mailer\Transport;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\TransportFactoryInterface;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;
use Thelia\Core\Security\Encryption\EncryptionKeyException;
use Thelia\Core\Security\Encryption\SecretDecryptionException;
use Thelia\Model\ConfigQuery;

/**
 * Sends through the mail server set in the back office, whose settings, the password included,
 * are read when a mail is sent and not before: a password that cannot be decrypted fails the
 * mail, never the shop.
 *
 * Built by its factory only: as a service, it would become what a class asking for a
 * TransportInterface is given, whatever MAILER_DSN says.
 */
#[Exclude]
final class ShopSmtpTransport implements TransportInterface
{
    private ?Dsn $settings = null;

    private ?TransportInterface $transport = null;

    public function __construct(private readonly TransportFactoryInterface $smtpFactory)
    {
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        return $this->transport()->send($message, $envelope);
    }

    public function __toString(): string
    {
        return ShopSmtpTransportFactory::DSN;
    }

    /**
     * The same connection for every mail of a worker, until the settings change.
     */
    private function transport(): TransportInterface
    {
        $settings = self::settings();

        // The comparison is by value: a Dsn holds nothing but the settings.
        if (null === $this->transport || $settings != $this->settings) {
            $this->transport = $this->smtpFactory->create($settings);
            $this->settings = $settings;
        }

        return $this->transport;
    }

    private static function settings(): Dsn
    {
        $username = (string) ConfigQuery::getSmtpUsername();

        return new Dsn(
            'smtp',
            (string) ConfigQuery::getSmtpHost(),
            '' === $username ? null : $username,
            '' === $username ? null : self::password(),
            (int) ConfigQuery::getSmtpPort(),
        );
    }

    /**
     * @throws TransportException when the stored password cannot be decrypted
     */
    private static function password(): ?string
    {
        try {
            $password = (string) ConfigQuery::getSmtpPassword();
        } catch (EncryptionKeyException|SecretDecryptionException $unreadable) {
            throw new TransportException('The SMTP password of the shop cannot be read, no mail is sent. '.$unreadable->getMessage(), 0, $unreadable);
        }

        return '' === $password ? null : $password;
    }
}
