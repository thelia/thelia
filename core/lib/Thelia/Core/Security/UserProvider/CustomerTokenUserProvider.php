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

namespace Thelia\Core\Security\UserProvider;

use Propel\Runtime\ActiveQuery\Criteria;
use Thelia\Core\Security\Token\TokenFingerprint;
use Thelia\Core\Security\User\UserInterface;
use Thelia\Model\CustomerQuery;

/**
 * The account behind a remember-me cookie.
 *
 * Guest rows are excluded like everywhere else a session is handed out: they hold no
 * credentials, and a converted guest stays one until its activation code is answered.
 * The row is found by its serial, then the token is checked against its fingerprint.
 */
class CustomerTokenUserProvider extends TokenUserProvider
{
    public function getUser(array $key): UserInterface
    {
        $customer = CustomerQuery::create()
            ->filterByEmail($key['username'], Criteria::EQUAL)
            ->filterByIsGuest(0)
            ->filterByRememberMeSerial($key['serial'], Criteria::EQUAL)
            ->findOne();

        if (null === $customer || !TokenFingerprint::matches($customer->getRememberMeToken(), $key['token'])) {
            throw new \InvalidArgumentException('No user found with this token (maybe try to delete your cookies)');
        }

        return $customer;
    }
}
