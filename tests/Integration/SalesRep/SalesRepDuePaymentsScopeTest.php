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

use Thelia\Domain\Credit\DTO\DuePaymentsFilter;
use Thelia\Domain\Credit\DTO\DuePaymentsPage;
use Thelia\Domain\Credit\Service\DuePaymentsReader;
use Thelia\Domain\Sales\Service\SalesRepPortfolioService;
use Thelia\Model\Admin;
use Thelia\Model\Customer;
use Thelia\Tests\Integration\Credit\CreditTestCase;

/**
 * The due payments of a sales representative are the orders of the customers of its portfolio;
 * the outstanding of one customer, computed per customer, is not touched by the scope.
 */
final class SalesRepDuePaymentsScopeTest extends CreditTestCase
{
    private Admin $rep;

    private Customer $mine;

    private Customer $theirs;

    protected function setUp(): void
    {
        parent::setUp();

        $this->rep = $this->fixtures->admin();
        $this->rep->setIsSalesRep(1)->save();
        $this->mine = $this->customer();
        $this->theirs = $this->customer();
        $this->getService(SalesRepPortfolioService::class)->assignCustomers((int) $this->rep->getId(), [(int) $this->mine->getId()]);

        $this->orderOf($this->mine, '100');
        $this->orderOf($this->theirs, '200');
    }

    public function testTheDuePaymentsOfARepresentativeAreThoseOfItsPortfolio(): void
    {
        $page = $this->page(new DuePaymentsFilter(portfolioOfAdminId: (int) $this->rep->getId()));

        self::assertSame([(int) $this->mine->getId()], array_values(array_unique(array_map(static fn ($row): int => $row->customerId, $page->rows))));
        self::assertSame('100.000000', $page->remainingTotal, 'The count and the sum follow the scope too.');
        self::assertSame(1, $page->total);
    }

    public function testWithoutScopeOrForAnAdministratorNotMarkedEveryDueOrderIsListed(): void
    {
        $plain = $this->fixtures->admin();

        foreach ([new DuePaymentsFilter(), new DuePaymentsFilter(portfolioOfAdminId: (int) $plain->getId())] as $filter) {
            $customers = array_map(static fn ($row): int => $row->customerId, $this->page($filter, 1000)->rows);

            self::assertContains((int) $this->mine->getId(), $customers);
            self::assertContains((int) $this->theirs->getId(), $customers);
        }
    }

    public function testTheOutstandingOfACustomerOutsideThePortfolioIsUntouched(): void
    {
        self::assertSame('200.000000', $this->calculator()->outstandingWithoutMemo((int) $this->theirs->getId()));
    }

    private function page(DuePaymentsFilter $filter, int $perPage = 25): DuePaymentsPage
    {
        return $this->getService(DuePaymentsReader::class)->page($filter, 1, $perPage, new \DateTimeImmutable('2026-06-30'));
    }
}
