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

namespace Thelia\Domain\Company;

use Thelia\Model\CompanyRole;

/**
 * The codes of the roles every company may give, which the shop installs with no company of their own.
 */
final class CompanyRoleCode
{
    public const string ADMINISTRATOR = 'company_admin';

    public const string BUYER = 'buyer';

    public const string APPROVER = 'approver';

    /**
     * Such a role is looked up by its code: it is neither changed nor deleted.
     */
    public static function isInstalledByTheShop(CompanyRole $role): bool
    {
        return null === $role->getCompanyId() && \in_array($role->getCode(), [self::ADMINISTRATOR, self::BUYER, self::APPROVER], true);
    }
}
