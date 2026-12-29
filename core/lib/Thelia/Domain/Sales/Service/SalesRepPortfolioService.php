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
use Propel\Runtime\Propel;
use Thelia\Model\AdminQuery;
use Thelia\Model\CompanyQuery;
use Thelia\Model\CustomerGroupQuery;
use Thelia\Model\CustomerQuery;
use Thelia\Model\SalesRepPortfolio;
use Thelia\Model\SalesRepPortfolioQuery;

/**
 * Marks an administrator a sales representative and edits their portfolio.
 *
 * Each assignment names one customer, one customer group or one company. An assignment already
 * there is kept as it is, so assigning a list twice changes nothing. An id that names nothing is
 * refused before anything is written: a list is assigned whole or not at all.
 */
final readonly class SalesRepPortfolioService
{
    public function __construct(private PortfolioResolver $resolver)
    {
    }

    public function markSalesRep(int $adminId, bool $salesRep): void
    {
        $admin = AdminQuery::create()->findPk($adminId) ?? throw new \InvalidArgumentException(\sprintf('No administrator %d.', $adminId));
        $admin->setIsSalesRep($salesRep ? 1 : 0)->save();
        $this->resolver->forget();
    }

    /**
     * @param list<int> $customerIds
     *
     * @return int the assignments written, those already there left out
     */
    public function assignCustomers(int $adminId, array $customerIds): int
    {
        $this->assertAdmin($adminId);
        $customerIds = array_values(array_unique(array_map(intval(...), $customerIds)));

        if ([] === $customerIds) {
            return 0;
        }

        $known = array_map(intval(...), CustomerQuery::create()->filterById($customerIds, Criteria::IN)->select(['Id'])->find()->getData());

        if ([] !== $unknown = array_diff($customerIds, $known)) {
            throw new \InvalidArgumentException(\sprintf('No customer %s.', implode(', ', $unknown)));
        }

        $assigned = array_map(intval(...), SalesRepPortfolioQuery::create()
            ->filterByAdminId($adminId)
            ->filterByCustomerId($customerIds, Criteria::IN)
            ->select(['CustomerId'])
            ->find()
            ->getData());

        $missing = array_diff($customerIds, $assigned);
        $connection = Propel::getConnection('TheliaMain');
        $connection->beginTransaction();

        try {
            foreach ($missing as $customerId) {
                (new SalesRepPortfolio())->setAdminId($adminId)->setCustomerId($customerId)->save($connection);
            }

            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();

            throw $exception;
        }

        $this->resolver->forget();

        return \count($missing);
    }

    public function assignCustomerGroup(int $adminId, int $customerGroupId): bool
    {
        $this->assertAdmin($adminId);

        if (null === CustomerGroupQuery::create()->findPk($customerGroupId)) {
            throw new \InvalidArgumentException(\sprintf('No customer group %d.', $customerGroupId));
        }

        if (SalesRepPortfolioQuery::create()->filterByAdminId($adminId)->filterByCustomerGroupId($customerGroupId)->exists()) {
            return false;
        }

        (new SalesRepPortfolio())->setAdminId($adminId)->setCustomerGroupId($customerGroupId)->save();
        $this->resolver->forget();

        return true;
    }

    public function assignCompany(int $adminId, int $companyId): bool
    {
        $this->assertAdmin($adminId);

        if (null === CompanyQuery::create()->findPk($companyId)) {
            throw new \InvalidArgumentException(\sprintf('No company %d.', $companyId));
        }

        if (SalesRepPortfolioQuery::create()->filterByAdminId($adminId)->filterByCompanyId($companyId)->exists()) {
            return false;
        }

        (new SalesRepPortfolio())->setAdminId($adminId)->setCompanyId($companyId)->save();
        $this->resolver->forget();

        return true;
    }

    /**
     * Takes an assignment back. The administrator id must be the one the assignment belongs to:
     * a form posting another one's assignment changes nothing.
     */
    public function unassign(int $adminId, int $assignmentId): bool
    {
        $assignment = SalesRepPortfolioQuery::create()->filterByAdminId($adminId)->findPk($assignmentId);

        if (null === $assignment) {
            return false;
        }

        $assignment->delete();
        $this->resolver->forget();

        return true;
    }

    /**
     * @return list<SalesRepPortfolio>
     */
    public function assignments(int $adminId): array
    {
        return array_values(SalesRepPortfolioQuery::create()->filterByAdminId($adminId)->orderById()->find()->getData());
    }

    private function assertAdmin(int $adminId): void
    {
        if (!AdminQuery::create()->filterById($adminId)->exists()) {
            throw new \InvalidArgumentException(\sprintf('No administrator %d.', $adminId));
        }
    }
}
