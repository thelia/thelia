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

namespace Thelia\Tests\Integration\Credit;

use Thelia\Domain\Company\Service\CompanyMembershipReader;
use Thelia\Domain\Customer\Service\CustomerGroupResolver;
use Thelia\Domain\Pricing\CatalogActivityProbe;
use Thelia\Domain\TradeTerms\TradeTermsOrigin;
use Thelia\Domain\TradeTerms\TradeTermsResolver;
use Thelia\Model\Customer;

final class TradeTermsResolverTest extends CreditTestCase
{
    public function testACustomerWithNoAssignmentHasNoTerms(): void
    {
        $this->terms('unassigned');

        self::assertNull($this->resolver()->for($this->customer()));
    }

    public function testAVisitorAGuestAndAnAccountNotStoredHaveNoTermsOfTheirOwn(): void
    {
        $terms = $this->terms('everyone');
        $this->assignToGroup($terms, $this->fixtures->customerGroup('everyone-group', isDefault: false));

        $guest = $this->fixtures->guestCustomer($this->fixtures->customerTitle());
        $this->assignToCustomer($terms, $guest);

        self::assertNull($this->resolver()->for(null));
        self::assertNull($this->resolver()->for($guest));
        self::assertNull($this->resolver()->for(new Customer()));
    }

    public function testTermsAssignedToTheCustomerApply(): void
    {
        $customer = $this->customer();
        $terms = $this->terms('thirty-days', ['PaymentDelayDays' => 30, 'CreditLimit' => '2000']);
        $this->assignToCustomer($terms, $customer);

        $applicable = $this->resolver()->for($customer);

        self::assertSame($terms->getId(), $applicable?->terms->getId());
        self::assertSame(TradeTermsOrigin::Customer, $applicable->origin);
        self::assertSame('2000.000000', $applicable->terms->getCreditLimit());
    }

    public function testTermsAssignedToTheGroupOfTheCustomerApply(): void
    {
        $group = $this->fixtures->customerGroup('wholesale');
        $customer = $this->fixtures->assignCustomerGroup($this->customer(), $group);
        $terms = $this->terms('wholesale-terms');
        $this->assignToGroup($terms, $group);

        $applicable = $this->resolver()->for($customer);

        self::assertSame($terms->getId(), $applicable?->terms->getId());
        self::assertSame(TradeTermsOrigin::CustomerGroup, $applicable->origin);
    }

    public function testTermsAssignedToTheCompanyOfTheCustomerApply(): void
    {
        $customer = $this->customer();
        $company = $this->companyOf($customer);
        $terms = $this->terms('company-terms');
        $this->assignToCompany($terms, $company);

        $applicable = $this->resolver()->for($customer);

        self::assertSame($terms->getId(), $applicable?->terms->getId());
        self::assertSame(TradeTermsOrigin::Company, $applicable->origin);
    }

    public function testTheSmallestPriorityWinsWhateverTheAssignment(): void
    {
        $group = $this->fixtures->customerGroup('wholesale');
        $customer = $this->fixtures->assignCustomerGroup($this->customer(), $group);
        $this->assignToCustomer($this->terms('late', ['Priority' => 50]), $customer);
        $early = $this->terms('early', ['Priority' => 10]);
        $this->assignToGroup($early, $group);

        $applicable = $this->resolver()->for($customer);

        self::assertSame($early->getId(), $applicable?->terms->getId(), 'A group set of priority 10 comes before a customer set of priority 50.');
        self::assertSame(TradeTermsOrigin::CustomerGroup, $applicable->origin);
    }

    public function testATieGoesToTheCustomerThenTheCompanyThenTheGroup(): void
    {
        $group = $this->fixtures->customerGroup('wholesale');
        $customer = $this->fixtures->assignCustomerGroup($this->customer(), $group);
        $company = $this->companyOf($customer);

        // Created in the order that would favour the group if the assignment did not break the tie.
        $forGroup = $this->terms('for-group');
        $forCompany = $this->terms('for-company');
        $forCustomer = $this->terms('for-customer');
        $this->assignToGroup($forGroup, $group);
        $this->assignToCompany($forCompany, $company);
        $this->assignToCustomer($forCustomer, $customer);

        self::assertSame($forCustomer->getId(), $this->resolver()->for($customer)?->terms->getId());

        $other = $this->fixtures->assignCustomerGroup($this->customer(), $group);
        $otherCompany = $this->companyOf($other);
        $this->assignToCompany($forCompany, $otherCompany);

        self::assertSame($forCompany->getId(), $this->resolver()->for($other)?->terms->getId(), 'The company set beats the group set at the same priority.');
    }

    public function testATieBetweenTwoSetsOfTheSameAssignmentGoesToTheOldest(): void
    {
        $customer = $this->customer();
        $first = $this->terms('first');
        $second = $this->terms('second');
        $this->assignToCustomer($second, $customer);
        $this->assignToCustomer($first, $customer);

        self::assertSame($first->getId(), $this->resolver()->for($customer)?->terms->getId());
    }

    public function testASetTurnedOffAppliesToNobody(): void
    {
        $customer = $this->customer();
        $this->assignToCustomer($this->terms('off', ['Active' => 0, 'Priority' => 1]), $customer);
        $on = $this->terms('on', ['Priority' => 99]);
        $this->assignToCustomer($on, $customer);

        self::assertSame($on->getId(), $this->resolver()->for($customer)?->terms->getId());
    }

    public function testTheAnswerIsRememberedForTheRequestUntilTheCustomerIsForgotten(): void
    {
        $customer = $this->customer();
        $resolver = $this->resolver();

        self::assertNull($resolver->for($customer));

        $terms = $this->terms('later');
        $this->assignToCustomer($terms, $customer);

        self::assertNull($resolver->for($customer));

        $resolver->forget((int) $customer->getId());

        self::assertSame($terms->getId(), $resolver->for($customer)?->terms->getId());
    }

    private function resolver(): TradeTermsResolver
    {
        return new TradeTermsResolver(
            new CustomerGroupResolver(new CatalogActivityProbe()),
            new CompanyMembershipReader(),
        );
    }
}
