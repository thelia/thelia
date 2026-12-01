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

namespace Thelia\Domain\OrderApproval\Service;

use Thelia\Domain\Company\CompanyPermission;
use Thelia\Domain\OrderApproval\OrderApprovalSettings;
use Thelia\Model\CompanyCustomerQuery;
use Thelia\Model\CompanyRole;
use Thelia\Model\Customer;
use Thelia\Model\OrderApprovalRequest;

/**
 * The buyers of the company of a request who may decide on it: the ones whose role approves
 * orders, the buyer who asked left out unless the shop lets a buyer approve their own. Read in
 * one statement.
 */
final readonly class OrderApprovalApprovers
{
    public function __construct(private OrderApprovalSettings $settings)
    {
    }

    /**
     * @return list<Customer>
     */
    public function of(OrderApprovalRequest $request): array
    {
        $requesterId = null === $request->getCustomerId() ? null : (int) $request->getCustomerId();
        $selfApproval = $this->settings->selfApprovalAllowed();
        $approvers = [];

        $members = CompanyCustomerQuery::create()
            ->filterByCompanyId((int) $request->getCompanyId())
            ->joinWithCompanyRole()
            ->joinWithCustomer()
            ->orderById()
            ->find();

        foreach ($members as $member) {
            $customer = $member->getCustomer();
            $role = $member->getCompanyRole();

            if (!$customer instanceof Customer || !$role instanceof CompanyRole) {
                continue;
            }

            if (!\in_array(CompanyPermission::ORDER_APPROVE, CompanyRole::decodePermissions((string) $role->getPermissions()), true)) {
                continue;
            }

            if ((int) $customer->getId() === $requesterId && !$selfApproval) {
                continue;
            }

            $approvers[] = $customer;
        }

        return $approvers;
    }
}
