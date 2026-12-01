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
use Thelia\Domain\Company\Service\CompanyPermissionChecker;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalDecisionRefusedException;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalNotFoundException;
use Thelia\Domain\OrderApproval\OrderApprovalSettings;
use Thelia\Model\Customer;
use Thelia\Model\OrderApprovalRequest;

/**
 * Who may see and who may decide on a request, on the side of the customers of the shop. The
 * screens of a theme ask it for every button they show, and the decision asks it again: the
 * answer is never read from a role code in a template.
 *
 * A request is seen by the buyer who asked, and by the buyers of the same company who approve
 * orders or see the orders of the company. It is decided by a buyer of the same company who
 * approves orders, never by the buyer who asked unless the shop lets a buyer approve their own.
 * An administrator decides from the back office, under the rights of the back office.
 */
final readonly class OrderApprovalAccess
{
    public function __construct(
        private CompanyPermissionChecker $permissions,
        private OrderApprovalSettings $settings,
    ) {
    }

    public function mayView(Customer|int $customer, OrderApprovalRequest $request): bool
    {
        $customerId = $customer instanceof Customer ? (int) $customer->getId() : $customer;
        $companyId = (int) $request->getCompanyId();

        if (null !== $request->getCustomerId() && (int) $request->getCustomerId() === $customerId) {
            return true;
        }

        return $this->permissions->can($customerId, CompanyPermission::ORDER_APPROVE, $companyId)
            || $this->permissions->can($customerId, CompanyPermission::ORDER_VIEW_COMPANY, $companyId);
    }

    public function mayDecide(Customer|int $customer, OrderApprovalRequest $request): bool
    {
        try {
            $this->assertMayDecide($customer, $request);
        } catch (OrderApprovalNotFoundException|OrderApprovalDecisionRefusedException) {
            return false;
        }

        return true;
    }

    /**
     * @throws OrderApprovalNotFoundException        the customer may not even see the request
     * @throws OrderApprovalDecisionRefusedException the customer sees it but may not decide on it
     */
    public function assertMayDecide(Customer|int $customer, OrderApprovalRequest $request): void
    {
        $customerId = $customer instanceof Customer ? (int) $customer->getId() : $customer;

        if (!$this->mayView($customerId, $request)) {
            throw new OrderApprovalNotFoundException();
        }

        if (!$this->permissions->can($customerId, CompanyPermission::ORDER_APPROVE, (int) $request->getCompanyId())) {
            throw new OrderApprovalDecisionRefusedException();
        }

        if ((int) $request->getCustomerId() === $customerId && !$this->settings->selfApprovalAllowed()) {
            throw new OrderApprovalDecisionRefusedException();
        }
    }
}
