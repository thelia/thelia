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

namespace Thelia\Core\Security\Encryption;

use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Contracts\EventDispatcher\Event;
use Thelia\Core\Event\TheliaEvents;

/**
 * Warns, when the shop boots without a usable THELIA_ENCRYPTION_KEY, that new secrets will be
 * refused. The shop keeps running and keeps reading the secrets stored in clear.
 *
 * Neither CLI nor HTTP is assumed: it listens to the boot of the kernel. The warning is logged
 * at most once an hour, so that a busy shop does not log it on every request.
 */
final readonly class MissingKeyWarningListener
{
    private const string THROTTLE_KEY = 'thelia_encryption_key_missing_warned';

    private const int THROTTLE_SECONDS = 3600;

    public function __construct(
        private SecretCipher $cipher,
        private LoggerInterface $logger,
        #[Autowire(service: 'cache.app')]
        private CacheItemPoolInterface $cache,
    ) {
    }

    #[AsEventListener(event: TheliaEvents::BOOT)]
    public function onBoot(Event $event): void
    {
        if ($this->cipher->hasKey()) {
            return;
        }

        $warned = $this->cache->getItem(self::THROTTLE_KEY);

        if ($warned->isHit()) {
            return;
        }

        $this->logger->warning(
            \sprintf('%s is not set or invalid: new secrets (SMTP password, webhook and two-factor secrets, payment tokens) will be refused, and the ones stored in clear stay readable. Generate a key with "php Thelia thelia:secrets:generate-key".', SecretCipher::ENVIRONMENT_VARIABLE),
        );

        $this->cache->save($warned->set(true)->expiresAfter(self::THROTTLE_SECONDS));
    }
}
