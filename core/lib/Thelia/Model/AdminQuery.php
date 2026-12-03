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

use Thelia\Core\Security\Token\TokenFingerprint;
use Thelia\Model\Base\AdminQuery as BaseAdminQuery;

/**
 * Skeleton subclass for performing query and update operations on the 'admin' table.
 *
 * You should add additional methods to this class to meet the
 * application requirements.  This class will only be generated as
 * long as it does not already exist in the output directory.
 */
class AdminQuery extends BaseAdminQuery
{
    /**
     * The administrator a password renewal link was sent to. The column keeps the
     * fingerprint of the token, so the token of the link is hashed before the lookup and
     * the value read in the database opens nothing.
     */
    public function findOneByPasswordRenewToken(#[\SensitiveParameter] string $token): ?Admin
    {
        if ('' === $token) {
            return null;
        }

        return $this->filterByPasswordRenewToken(TokenFingerprint::of($token))->findOne();
    }
}

// AdminQuery
