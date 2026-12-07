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
use Thelia\Model\Base\AdminTwoFactor as BaseAdminTwoFactor;
use Thelia\Model\Map\AdminTwoFactorTableMap;

class AdminTwoFactor extends BaseAdminTwoFactor
{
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
        if ($this->isColumnModified(AdminTwoFactorTableMap::COL_SECRET)) {
            $this->secret = StoredSecret::seal($this->secret);
        }

        return parent::preSave($con);
    }
}
