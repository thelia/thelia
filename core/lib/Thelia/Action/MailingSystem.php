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

namespace Thelia\Action;

use Propel\Runtime\Propel;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Cache\ConfigCacheService;
use Thelia\Core\Event\Cache\CacheEvent;
use Thelia\Core\Event\MailingSystem\MailingSystemEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Map\ConfigTableMap;

class MailingSystem extends BaseAction implements EventSubscriberInterface
{
    public function __construct(private readonly ConfigCacheService $configCache, private readonly EventDispatcherInterface $dispatcher, private $kernelCacheDir)
    {
    }

    public function update(MailingSystemEvent $event): void
    {
        // One transaction: a password that cannot be sealed must not leave the server, the port
        // and the account already changed, with the previous password.
        $connection = Propel::getWriteConnection(ConfigTableMap::DATABASE_NAME);
        $connection->beginTransaction();

        try {
            $this->write($event);
            $connection->commit();
        } catch (\Throwable $throwable) {
            $connection->rollBack();
            ConfigQuery::resetCache();

            throw $throwable;
        }

        $cacheEvent = new CacheEvent($this->kernelCacheDir);
        $this->dispatcher->dispatch($cacheEvent, TheliaEvents::CACHE_CLEAR);
        $this->configCache->initCacheConfigs(true);
    }

    private function write(MailingSystemEvent $event): void
    {
        if ($event->getEnabled()) {
            ConfigQuery::enableSmtp();
        } else {
            ConfigQuery::disableSmtp();
        }

        ConfigQuery::setSmtpHost($event->getHost());
        ConfigQuery::setSmtpPort($event->getPort());
        ConfigQuery::setSmtpEncryption($event->getEncryption());
        ConfigQuery::setSmtpUsername($event->getUsername());
        ConfigQuery::setSmtpPassword($event->getPassword());
        ConfigQuery::setSmtpAuthMode($event->getAuthMode());
        ConfigQuery::setSmtpTimeout($event->getTimeout());
        ConfigQuery::setSmtpSourceIp($event->getSourceIp());
    }

    public static function getSubscribedEvents(): array
    {
        return [
            TheliaEvents::MAILING_SYSTEM_UPDATE => ['update', 128],
        ];
    }
}
