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

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\Exception\UnsupportedSchemeException;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\TransportFactoryInterface;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Thelia\Model\ConfigQuery;

/**
 * The mail server set in the back office, behind a DSN that names no setting.
 *
 * The container is compiled with the DSN: written with the settings, it would decrypt the SMTP
 * password at that moment, when the key may still be out of reach, and keep it in clear in the
 * cache. The settings are read by {@see ShopSmtpTransport} when a mail is sent.
 */
#[AutoconfigureTag('mailer.transport_factory')]
final readonly class ShopSmtpTransportFactory implements TransportFactoryInterface
{
    public const string DSN = self::SCHEME.'://default';

    private const string SCHEME = 'thelia-smtp';

    private const string DEFAULT_DSN = 'smtp://localhost:25';

    public function __construct(
        #[Autowire(service: 'mailer.transport_factory.smtp')]
        private TransportFactoryInterface $smtpFactory,
    ) {
    }

    /**
     * The DSN of a shop without MAILER_DSN: it reads whether the shop has a mail server of its
     * own, and no secret.
     */
    public static function shopDsn(): string
    {
        return ConfigQuery::isSmtpEnable() ? self::DSN : self::DEFAULT_DSN;
    }

    public function create(Dsn $dsn): TransportInterface
    {
        if (!$this->supports($dsn)) {
            throw new UnsupportedSchemeException($dsn, self::SCHEME, [self::SCHEME]);
        }

        return new ShopSmtpTransport($this->smtpFactory);
    }

    public function supports(Dsn $dsn): bool
    {
        return self::SCHEME === $dsn->getScheme();
    }
}
