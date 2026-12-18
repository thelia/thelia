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

use Thelia\Core\Translation\StoredMessage;
use Thelia\Model\Base\WebhookDelivery as BaseWebhookDelivery;

/**
 * Skeleton subclass for representing a row from the 'webhook_delivery' table.
 *
 * You should add additional methods to this class to meet the
 * application requirements.  This class will only be generated as
 * long as it does not already exist in the output directory.
 */
class WebhookDelivery extends BaseWebhookDelivery
{
    /**
     * What the attempt got back, in the language of the reader. An answer of the
     * receiver is shown as it came; without one (no answer, an address refused, a
     * delivery not sent) the column holds a message ({@see StoredMessage}), or the
     * plain text an earlier version wrote.
     */
    public function getResponseBodyText(?string $locale = null): ?string
    {
        if (null !== $this->getResponseCode()) {
            return $this->getResponseBody();
        }

        return StoredMessage::display($this->getResponseBody(), $locale);
    }
}
