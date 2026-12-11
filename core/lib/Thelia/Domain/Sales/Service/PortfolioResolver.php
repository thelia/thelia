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

namespace Thelia\Domain\Sales\Service;

use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\ActiveQuery\ModelCriteria;
use Propel\Runtime\Propel;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Contracts\Service\ResetInterface;
use Thelia\Core\Security\SecurityContext;
use Thelia\Model\Admin;
use Thelia\Model\AdminQuery;
use Thelia\Model\ImpersonationLogQuery;

/**
 * The customers an administrator may see: the one judge of the back office lists, the exports,
 * the reports and the admin API.
 *
 * An administrator not marked a sales representative (`admin.is_sales_rep` = 0) sees every
 * customer, as before the portfolios existed: nothing is asked of the database for it. One marked
 * sees the customers of their portfolio only, assigned one by one, through their customer group or
 * through their company, and none while nothing is assigned. The marker decides, whatever the
 * profile: the portfolio bounds what the rights apply to, it does not replace them.
 *
 * The restriction is a subquery on the portfolio table, never a list of ids read beforehand: a
 * portfolio of thousands of customers costs the database a semi-join, not a giant IN clause.
 */
class PortfolioResolver implements ResetInterface
{
    /** @var array<string, bool> whether a customer is reached, keyed by "admin:customer", for the request */
    private array $reached = [];

    public function __construct(
        private readonly ?Security $security = null,
        private readonly ?SecurityContext $securityContext = null,
    ) {
    }

    /**
     * The administrator of the current request: the API token's, else the back office session's.
     * No administrator at all (console, worker) is not restricted: commands pass theirs explicitly.
     */
    public function currentAdmin(): ?Admin
    {
        $user = $this->security?->getUser();

        if ($user instanceof Admin) {
            return $user;
        }

        $admin = $this->securityContext?->getAdminUser();

        return $admin instanceof Admin ? $admin : null;
    }

    public function isRestricted(?Admin $admin = null): bool
    {
        $admin ??= $this->currentAdmin();

        return null !== $admin && 1 === (int) $admin->getIsSalesRep();
    }

    /**
     * The SELECT of the ids of the customers the administrator sees, to put after an IN, or null
     * when the administrator is not restricted. The administrator id is the only value in it, an
     * integer read from the database.
     */
    public function customerIdsSubquery(?Admin $admin = null): ?string
    {
        $admin ??= $this->currentAdmin();

        if (null === $admin || !$this->isRestricted($admin)) {
            return null;
        }

        $adminId = (int) $admin->getId();

        return \sprintf(
            'SELECT `sales_rep_portfolio`.`customer_id` FROM `sales_rep_portfolio` WHERE `sales_rep_portfolio`.`admin_id` = %1$d AND `sales_rep_portfolio`.`customer_id` IS NOT NULL'
            .' UNION SELECT `portfolio_customer`.`id` FROM `customer` `portfolio_customer` INNER JOIN `sales_rep_portfolio` ON `sales_rep_portfolio`.`customer_group_id` = `portfolio_customer`.`customer_group_id` WHERE `sales_rep_portfolio`.`admin_id` = %1$d'
            .' UNION SELECT `portfolio_buyer`.`customer_id` FROM `company_customer` `portfolio_buyer` INNER JOIN `sales_rep_portfolio` ON `sales_rep_portfolio`.`company_id` = `portfolio_buyer`.`company_id` WHERE `sales_rep_portfolio`.`admin_id` = %1$d',
            $adminId,
        );
    }

    /**
     * The same SELECT for an administrator known by id only: what a report, an export job or a
     * scheduled run carries, outside any request. Null when the administrator is absent or not marked.
     */
    public function customerIdsSubqueryForAdminId(int $adminId): ?string
    {
        $admin = AdminQuery::create()->findPk($adminId);

        return null === $admin ? null : $this->customerIdsSubquery($admin);
    }

    /**
     * The impersonation log a sales representative reads: their own impersonations only, so that the
     * log never tells one representative what another administrator did. Nothing is added for an
     * administrator who is not marked. With no administrator given, the one of the request.
     */
    public function restrictImpersonationLog(ImpersonationLogQuery $query, ?Admin $admin = null): void
    {
        $admin ??= $this->currentAdmin();

        if (null !== $admin && $this->isRestricted($admin)) {
            $query->filterByAdminId((int) $admin->getId());
        }
    }

    /**
     * The same bound for an administrator known by id only: an export job read by a worker.
     */
    public function restrictImpersonationLogForAdminId(ImpersonationLogQuery $query, int $adminId): void
    {
        $admin = AdminQuery::create()->findPk($adminId);

        if (null !== $admin) {
            $this->restrictImpersonationLog($query, $admin);
        }
    }

    /**
     * The condition a raw SQL query adds for the administrator, `1 = 1` when not restricted.
     *
     * @param string $customerIdColumn the column holding the customer id, quoted as the query needs it, e.g. `o`.`customer_id`
     */
    public function sqlCondition(string $customerIdColumn, ?Admin $admin = null): string
    {
        $subquery = $this->customerIdsSubquery($admin);

        return null === $subquery ? '1 = 1' : \sprintf('%s IN (%s)', $customerIdColumn, $subquery);
    }

    /**
     * Narrows a query to the rows of the customers the administrator sees, through the column
     * holding the customer id. Leaves it alone for an administrator who is not restricted.
     *
     * @param string $customerIdColumn a fully qualified column, e.g. OrderTableMap::COL_CUSTOMER_ID
     */
    public function restrictQuery(ModelCriteria $query, string $customerIdColumn, ?Admin $admin = null): void
    {
        $subquery = $this->customerIdsSubquery($admin);

        if (null === $subquery) {
            return;
        }

        $query->addAnd($customerIdColumn, \sprintf('%s IN (%s)', $customerIdColumn, $subquery), Criteria::CUSTOM);
    }

    /**
     * Whether the administrator sees this customer. One indexed query per customer and request for
     * a sales representative, none for anyone else.
     */
    public function reaches(int $customerId, ?Admin $admin = null): bool
    {
        $admin ??= $this->currentAdmin();
        $subquery = $this->customerIdsSubquery($admin);

        if (null === $subquery || null === $admin) {
            return true;
        }

        $key = $admin->getId().':'.$customerId;

        if (!isset($this->reached[$key])) {
            $statement = Propel::getConnection('TheliaMain')->prepare(\sprintf('SELECT 1 FROM (%s) `portfolio` WHERE `portfolio`.`customer_id` = :customer LIMIT 1', $subquery));
            $statement->execute(['customer' => $customerId]);
            // The statement wrapper of Propel turns the false of an empty result into ''.
            $this->reached[$key] = '1' === (string) $statement->fetchColumn();
        }

        return $this->reached[$key];
    }

    /**
     * A portfolio changed: what was read of it is stale.
     */
    public function forget(): void
    {
        $this->reached = [];
    }

    public function reset(): void
    {
        $this->reached = [];
    }
}
