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

namespace Thelia\Model;

use Propel\Runtime\Connection\ConnectionInterface;
use Thelia\Core\Security\Encryption\StoredSecret;
use Thelia\Core\Translation\StoredMessage;
use Thelia\Model\Base\WebhookSubscription as BaseWebhookSubscription;
use Thelia\Model\Map\WebhookSubscriptionTableMap;

/**
 * Skeleton subclass for representing a row from the 'webhook_subscription' table.
 *
 * You should add additional methods to this class to meet the
 * application requirements.  This class will only be generated as
 * long as it does not already exist in the output directory.
 */
class WebhookSubscription extends BaseWebhookSubscription
{
    /**
     * @return list<string>
     */
    public function getEventNames(): array
    {
        try {
            $names = json_decode((string) $this->getEvents(), true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return \is_array($names) ? array_values(array_filter($names, \is_string(...))) : [];
    }

    /**
     * Why the subscription fell into error, in the language of the reader. The column
     * holds a message ({@see StoredMessage}), or the plain text an earlier version wrote.
     */
    public function getFailureReasonText(?string $locale = null): ?string
    {
        return StoredMessage::display($this->getFailureReason(), $locale);
    }

    /**
     * The secret in clear: the column holds it encrypted with THELIA_ENCRYPTION_KEY.
     *
     * @throws \Thelia\Core\Security\Encryption\SecretDecryptionException
     */
    public function getSecret(): ?string
    {
        return StoredSecret::open(parent::getSecret());
    }

    /**
     * The secret as stored, encrypted or in clear when written by a previous version.
     */
    public function getStoredSecret(): ?string
    {
        return parent::getSecret();
    }

    public function preSave(?ConnectionInterface $con = null): bool
    {
        if ($this->isColumnModified(WebhookSubscriptionTableMap::COL_SECRET)) {
            $this->secret = StoredSecret::seal($this->secret);
        }

        return parent::preSave($con);
    }
}
