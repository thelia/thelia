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

namespace Thelia\Tests\Integration\SalesRep;

use Propel\Runtime\ActiveQuery\Criteria;
use Thelia\Domain\Sales\Service\PortfolioResolver;
use Thelia\Domain\Sales\Service\SalesRepPortfolioService;
use Thelia\Model\Admin;
use Thelia\Model\Company;
use Thelia\Model\CompanyCustomer;
use Thelia\Model\CompanyRoleQuery;
use Thelia\Model\Customer;
use Thelia\Model\CustomerQuery;
use Thelia\Model\Map\CustomerTableMap;
use Thelia\Model\Map\OrderTableMap;
use Thelia\Model\OrderQuery;
use Thelia\Test\ActionIntegrationTestCase;
use Thelia\Test\Trait\RecordsSqlQueries;

/**
 * An administrator not marked a sales representative sees every customer, as before; one marked
 * sees the customers of their portfolio only, assigned one by one, by group or by company, and
 * none when nothing is assigned. The filter is one subquery on the portfolio, never a list of ids.
 */
final class PortfolioResolverTest extends ActionIntegrationTestCase
{
    use RecordsSqlQueries;

    private PortfolioResolver $resolver;

    private SalesRepPortfolioService $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->resolver = $this->getService(PortfolioResolver::class);
        $this->manager = $this->getService(SalesRepPortfolioService::class);
    }

    protected function tearDown(): void
    {
        $this->resolver->reset();

        parent::tearDown();
    }

    public function testAnAdministratorNotMarkedSeesEveryCustomerAndTheQueryIsLeftAlone(): void
    {
        $admin = $this->factory->admin();
        $customer = $this->customer();
        $query = CustomerQuery::create();

        $statements = $this->recordSqlQueries(function () use ($admin, $customer, $query): void {
            self::assertFalse($this->resolver->isRestricted($admin));
            self::assertTrue($this->resolver->reaches((int) $customer->getId(), $admin));
            $this->resolver->restrictQuery($query, CustomerTableMap::COL_ID, $admin);
        });

        self::assertSame([], $statements, 'An administrator not marked costs no query.');
        self::assertSame(CustomerQuery::create()->count(), $query->count());
    }

    public function testNoAdministratorAtAllIsNotRestricted(): void
    {
        self::assertFalse($this->resolver->isRestricted());
        self::assertNull($this->resolver->customerIdsSubquery());
    }

    public function testASalesRepWithNothingAssignedSeesNoCustomer(): void
    {
        $rep = $this->salesRep();
        $customer = $this->customer();

        self::assertTrue($this->resolver->isRestricted($rep));
        self::assertFalse($this->resolver->reaches((int) $customer->getId(), $rep));
        self::assertSame(0, $this->restrictedCustomers($rep)->count());
    }

    public function testASalesRepSeesTheCustomersAssignedOneByOne(): void
    {
        $rep = $this->salesRep();
        $mine = $this->customer();
        $theirs = $this->customer();
        $this->manager->assignCustomers((int) $rep->getId(), [(int) $mine->getId()]);

        self::assertTrue($this->resolver->reaches((int) $mine->getId(), $rep));
        self::assertFalse($this->resolver->reaches((int) $theirs->getId(), $rep));
        self::assertSame([(int) $mine->getId()], $this->restrictedCustomerIds($rep, [$mine, $theirs]));
    }

    public function testASalesRepSeesEveryCustomerOfAnAssignedGroup(): void
    {
        $rep = $this->salesRep();
        $group = $this->factory->customerGroup();
        $member = $this->factory->assignCustomerGroup($this->customer(), $group);
        $outsider = $this->customer();
        $this->manager->assignCustomerGroup((int) $rep->getId(), (int) $group->getId());

        self::assertTrue($this->resolver->reaches((int) $member->getId(), $rep));
        self::assertFalse($this->resolver->reaches((int) $outsider->getId(), $rep));
        self::assertSame([(int) $member->getId()], $this->restrictedCustomerIds($rep, [$member, $outsider]));
    }

    public function testASalesRepSeesEveryBuyerOfAnAssignedCompany(): void
    {
        $rep = $this->salesRep();
        $company = $this->company();
        $buyer = $this->buyerOf($company);
        $outsider = $this->customer();
        $this->manager->assignCompany((int) $rep->getId(), (int) $company->getId());

        self::assertTrue($this->resolver->reaches((int) $buyer->getId(), $rep));
        self::assertFalse($this->resolver->reaches((int) $outsider->getId(), $rep));
        self::assertSame([(int) $buyer->getId()], $this->restrictedCustomerIds($rep, [$buyer, $outsider]));
    }

    public function testTheOrdersOfASalesRepAreThoseOfTheCustomersOfTheirPortfolio(): void
    {
        $rep = $this->salesRep();
        $mine = $this->customer();
        $theirs = $this->customer();
        $this->manager->assignCustomers((int) $rep->getId(), [(int) $mine->getId()]);
        $myOrder = $this->factory->order($mine);
        $theirOrder = $this->factory->order($theirs);

        $query = OrderQuery::create()->filterById([$myOrder->getId(), $theirOrder->getId()], Criteria::IN);
        $this->resolver->restrictQuery($query, OrderTableMap::COL_CUSTOMER_ID, $rep);

        self::assertSame([(int) $myOrder->getId()], array_map(intval(...), $query->select(['Id'])->find()->getData()));
    }

    public function testAMarkedAdministratorIsRestrictedWhateverItsProfile(): void
    {
        $superadministrator = $this->factory->admin();
        $superadministrator->setIsSalesRep(1)->save($this->getPropelConnection());

        self::assertTrue($this->resolver->isRestricted($superadministrator), 'The marker decides, not the profile.');
    }

    public function testAnAssignmentIsKeptOnceAndCanBeTakenBack(): void
    {
        $rep = $this->salesRep();
        $customer = $this->customer();

        $this->manager->assignCustomers((int) $rep->getId(), [(int) $customer->getId(), (int) $customer->getId()]);
        $this->manager->assignCustomers((int) $rep->getId(), [(int) $customer->getId()]);

        self::assertCount(1, $this->manager->assignments((int) $rep->getId()));

        $this->manager->unassign((int) $rep->getId(), (int) $this->manager->assignments((int) $rep->getId())[0]->getId());

        self::assertCount(0, $this->manager->assignments((int) $rep->getId()));
        self::assertFalse($this->resolver->reaches((int) $customer->getId(), $rep));
    }

    public function testAnAssignmentOfAnUnknownCustomerIsRefused(): void
    {
        $rep = $this->salesRep();

        $this->expectException(\InvalidArgumentException::class);

        $this->manager->assignCustomers((int) $rep->getId(), [999999999]);
    }

    public function testTheMarkerIsSetAndLiftedThroughTheManager(): void
    {
        $admin = $this->factory->admin();

        $this->manager->markSalesRep((int) $admin->getId(), true);
        $admin->reload(false, $this->getPropelConnection());
        self::assertTrue($this->resolver->isRestricted($admin));

        $this->manager->markSalesRep((int) $admin->getId(), false);
        $admin->reload(false, $this->getPropelConnection());
        self::assertFalse($this->resolver->isRestricted($admin));
    }

    private function salesRep(): Admin
    {
        $admin = $this->factory->admin();
        $admin->setIsSalesRep(1)->save($this->getPropelConnection());

        return $admin;
    }

    private function customer(): Customer
    {
        return $this->factory->customer($this->factory->customerTitle());
    }

    private function company(): Company
    {
        $company = new Company();
        $company->setName('Portfolio '.uniqid('', true));
        $company->save($this->getPropelConnection());

        return $company;
    }

    private function buyerOf(Company $company): Customer
    {
        $customer = $this->customer();
        $role = CompanyRoleQuery::create()->filterByCode('buyer')->filterByCompanyId(null, Criteria::ISNULL)->findOne()
            ?? throw new \LogicException('The shared buyer role is missing.');

        (new CompanyCustomer())
            ->setCompanyId($company->getId())
            ->setCustomerId($customer->getId())
            ->setCompanyRoleId($role->getId())
            ->save($this->getPropelConnection());

        return $customer;
    }

    private function restrictedCustomers(Admin $rep): CustomerQuery
    {
        $query = CustomerQuery::create();
        $this->resolver->restrictQuery($query, CustomerTableMap::COL_ID, $rep);

        return $query;
    }

    /**
     * @param list<Customer> $among
     *
     * @return list<int>
     */
    private function restrictedCustomerIds(Admin $rep, array $among): array
    {
        $query = $this->restrictedCustomers($rep)
            ->filterById(array_map(static fn (Customer $customer): int => (int) $customer->getId(), $among), Criteria::IN)
            ->orderById();

        return array_map(intval(...), $query->select(['Id'])->find()->getData());
    }
}
