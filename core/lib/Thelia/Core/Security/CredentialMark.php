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

namespace Thelia\Core\Security;

use Thelia\Model\Admin;
use Thelia\Model\AdminQuery;
use Thelia\Model\Customer;
use Thelia\Model\CustomerQuery;

/**
 * Names an account and the password it has. What was obtained with a password (an API
 * refresh token) keeps the mark of that moment, and is refused once the mark of the account
 * is another one: the password was changed, or the login or the address it was issued to
 * now belongs to another account.
 */
final class CredentialMark
{
    /**
     * The mark of the password this object was read with.
     */
    public static function of(Admin|Customer $user): string
    {
        $passwordHash = $user->getPassword();

        // eraseCredentials() empties the hash of the object, not the one of the account.
        return '' === $passwordHash ? self::stored($user) : self::mark($user, $passwordHash);
    }

    /**
     * The mark of the password the database holds now. Reads the column alone: an object of
     * Propel's instance pool may hold an erased or a former hash.
     */
    public static function stored(Admin|Customer $user): string
    {
        $query = $user instanceof Admin ? AdminQuery::create() : CustomerQuery::create();

        return self::mark($user, (string) $query->filterById($user->getId())->select(['Password'])->findOne());
    }

    private static function mark(Admin|Customer $user, string $passwordHash): string
    {
        return hash('sha256', $user->getId()."\0".$passwordHash);
    }
}
