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

use Thelia\Domain\Report\Customer\CustomerLifetimeCalculator;
use Thelia\Domain\Report\Sales\SalesReportCalculator;
use Thelia\Domain\Report\Sales\SalesReportCriteria;
use Thelia\Domain\Report\Sales\StatusScope;
use Thelia\Domain\Sales\Service\SalesRepPortfolioManager;
use Thelia\Model\Admin;
use Thelia\Model\Customer;
use Thelia\Model\OrderStatus;
use Thelia\Test\ActionIntegrationTestCase;

/**
 * A sales report and a customer report, given the portfolio of a sales representative, count the
 * orders of its customers only. Given no portfolio, or the administrator of one not marked a sales
 * representative, they count every order, as before.
 */
final class SalesRepReportScopeTest extends ActionIntegrationTestCase
{
    private Admin $rep;

    private Admin $plainAdmin;

    private Customer $mine;

    private Customer $theirs;

    protected function setUp(): void
    {
        parent::setUp();

        $this->rep = $this->factory->admin();
        $this->rep->setIsSalesRep(1)->save();
        $this->plainAdmin = $this->factory->admin();

        $this->mine = $this->factory->customer($this->factory->customerTitle());
        $this->theirs = $this->factory->customer($this->factory->customerTitle());
        $this->getService(SalesRepPortfolioManager::class)->assignCustomers((int) $this->rep->getId(), [(int) $this->mine->getId()]);

        $this->orderOf($this->mine, 'MINE', '10.000000');
        $this->orderOf($this->theirs, 'THEIRS', '20.000000');
    }

    public function testASalesReportOfARepresentativeCountsTheOrdersOfItsPortfolioOnly(): void
    {
        $page = (new SalesReportCalculator())->byProduct($this->criteria((int) $this->rep->getId()), 'en_US');

        self::assertSame(['MINE'], array_column($page->rows, 'ref'));
        self::assertEqualsWithDelta(10.0, (new SalesReportCalculator())->reconciliation($this->criteria((int) $this->rep->getId()))->revenue, 0.001);
    }

    public function testTheCustomersOfASalesReportAreThoseOfThePortfolio(): void
    {
        $page = (new SalesReportCalculator())->byCustomer($this->criteria((int) $this->rep->getId()));

        self::assertSame([(int) $this->mine->getId()], array_map(static fn ($row): int => $row->customerId, $page->rows));
    }

    public function testTheScopeSurvivesThePreviousPeriod(): void
    {
        self::assertSame((int) $this->rep->getId(), $this->criteria((int) $this->rep->getId())->previous()->portfolioOfAdminId);
    }

    public function testACustomerReportOfARepresentativeFollowsTheCustomersOfItsPortfolioOnly(): void
    {
        $summary = (new CustomerLifetimeCalculator())->lifetime($this->criteria((int) $this->rep->getId()));

        self::assertSame(1, $summary->customerCount);
        self::assertSame(1, $summary->orderCount);
    }

    public function testWithoutPortfolioEveryOrderIsCounted(): void
    {
        $refs = array_column((new SalesReportCalculator())->byProduct($this->criteria(null), 'en_US')->rows, 'ref');

        self::assertEqualsCanonicalizing(['MINE', 'THEIRS'], $refs);
        self::assertSame(2, (new CustomerLifetimeCalculator())->lifetime($this->criteria(null))->customerCount);
    }

    public function testAnAdministratorNotMarkedACustomerRepresentativeCountsEveryOrder(): void
    {
        $refs = array_column((new SalesReportCalculator())->byProduct($this->criteria((int) $this->plainAdmin->getId()), 'en_US')->rows, 'ref');

        self::assertEqualsCanonicalizing(['MINE', 'THEIRS'], $refs);
    }

    private function criteria(?int $portfolioOfAdminId): SalesReportCriteria
    {
        return new SalesReportCriteria(new \DateTimeImmutable('2001-06-01 00:00:00'), new \DateTimeImmutable('2001-06-30 23:59:59'), StatusScope::All, null, $portfolioOfAdminId);
    }

    private function orderOf(Customer $customer, string $productRef, string $price): void
    {
        $order = $this->factory->order($customer, ['statusCode' => OrderStatus::CODE_PAID]);
        $order->setCreatedAt(new \DateTime('2001-06-15 12:00:00'));
        $order->save();
        $this->factory->orderProduct($order, ['productRef' => $productRef, 'title' => $productRef, 'price' => $price, 'promoPrice' => $price]);
    }
}
