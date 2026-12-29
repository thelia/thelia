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

namespace Thelia\Tests\Integration\Condition;

use Thelia\Condition\Implementation\ForSomeCustomers;
use Thelia\Condition\Operators;
use Thelia\Core\Security\SecurityContext;
use Thelia\Domain\Sales\Service\SalesRepPortfolioService;
use Thelia\Model\Admin;
use Thelia\Test\IntegrationTestCase;

/**
 * The summary of a coupon condition is read by whoever holds the right on the coupons: a sales
 * representative reads in it the names of their portfolio, and how many customers it leaves out.
 */
final class ForSomeCustomersPortfolioTest extends IntegrationTestCase
{
    public function testTheSummaryNamesTheCustomersOfThePortfolioOnly(): void
    {
        $fixtures = $this->createFixtureFactory();
        $title = $fixtures->customerTitle();
        $mine = $fixtures->customer($title, ['lastname' => 'Within']);
        $theirs = $fixtures->customer($title, ['lastname' => 'Beyond']);

        $representative = $fixtures->admin();
        $representative->setIsSalesRep(1)->save($this->getPropelConnection());
        $this->getService(SalesRepPortfolioService::class)->assignCustomers((int) $representative->getId(), [(int) $mine->getId()]);

        $ids = [(int) $mine->getId(), (int) $theirs->getId()];

        $everyone = $this->summaryReadBy($fixtures->admin(), $ids);
        self::assertStringContainsString('Within', $everyone);
        self::assertStringContainsString('Beyond', $everyone);
        self::assertStringNotContainsString('outside your portfolio', $everyone);

        $bounded = $this->summaryReadBy($representative, $ids);
        self::assertStringContainsString('Within', $bounded);
        self::assertStringNotContainsString('Beyond', $bounded);
        self::assertStringNotContainsString((string) $theirs->getRef(), $bounded);
        self::assertStringContainsString('1 customer(s) outside your portfolio', $bounded);

        self::assertStringNotContainsString('outside your portfolio', $this->summaryReadBy($representative, [(int) $mine->getId()]));
    }

    /**
     * @param list<int> $customerIds
     */
    private function summaryReadBy(Admin $admin, array $customerIds): string
    {
        $security = $this->getService(SecurityContext::class);
        $security->setAdminUser($admin);

        try {
            return $this->getService(ForSomeCustomers::class)
                ->setValidatorsFromForm([ForSomeCustomers::CUSTOMERS_LIST => Operators::IN], [ForSomeCustomers::CUSTOMERS_LIST => $customerIds])
                ->getSummary();
        } finally {
            $security->clearAdminUser();
        }
    }
}
