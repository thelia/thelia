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

namespace Thelia\Tests\Integration\Domain\Customer;

use PHPUnit\Framework\Attributes\DataProvider;
use Thelia\Domain\Customer\Service\CustomerAnonymizer;
use Thelia\Domain\Customer\Service\CustomerPurger;
use Thelia\Domain\OrderApproval\OrderApprovalStatus;
use Thelia\Domain\Quote\Enum\QuoteState;
use Thelia\Domain\Subscription\Enum\SubscriptionStatus;
use Thelia\Model\Company;
use Thelia\Model\Customer;
use Thelia\Model\CustomerQuery;
use Thelia\Model\ModuleQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderApprovalRequest;
use Thelia\Model\OrderReturn;
use Thelia\Model\OrderReturnStatus;
use Thelia\Model\OrderReturnStatusQuery;
use Thelia\Model\Quote;
use Thelia\Model\Subscription;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;

final class CustomerPurgerTest extends IntegrationTestCase
{
    private FixtureFactory $factory;
    private CustomerPurger $purger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->factory = $this->createFixtureFactory();
        $this->purger = $this->getService(CustomerPurger::class);
    }

    public function testAnonymizesAnAccountThatNeverOrderedPastTheRetentionPeriod(): void
    {
        $expired = $this->customerCreatedDaysAgo(400);
        $recent = $this->customerCreatedDaysAgo(10);

        self::assertSame(1, $this->purger->anonymizeAccountsWithoutOrder(365));

        self::assertTrue($this->isAnonymized($expired));
        self::assertFalse($this->isAnonymized($recent));
    }

    /**
     * An account backed by orders is backed by an accounting retention
     * obligation, so it ages on its own period, not on the day it was opened.
     */
    public function testLeavesAnOldAccountAloneWhenItHasOrdered(): void
    {
        $customer = $this->customerCreatedDaysAgo(400);
        $this->orderCreatedDaysAgo($customer, 5);

        self::assertSame(0, $this->purger->anonymizeAccountsWithoutOrder(365));

        self::assertFalse($this->isAnonymized($customer));
    }

    public function testAnonymizesAnAccountIdleSinceItsLastOrder(): void
    {
        $idle = $this->customerCreatedDaysAgo(2000);
        $this->orderCreatedDaysAgo($idle, 1500);

        $active = $this->customerCreatedDaysAgo(2000);
        $this->orderCreatedDaysAgo($active, 1500);
        $this->orderCreatedDaysAgo($active, 30);

        self::assertSame(1, $this->purger->anonymizeAccountsAfterLastOrder(365));

        self::assertTrue($this->isAnonymized($idle));
        self::assertFalse($this->isAnonymized($active));
    }

    public function testLeavesAnAccountWithoutOrderOutOfTheAfterLastOrderPeriod(): void
    {
        $customer = $this->customerCreatedDaysAgo(2000);

        self::assertSame(0, $this->purger->anonymizeAccountsAfterLastOrder(365));

        self::assertFalse($this->isAnonymized($customer));
    }

    /**
     * The job runs unattended, night after night: a second pass must find
     * nothing left to do.
     */
    public function testAnAccountIsAnonymizedOnlyOnce(): void
    {
        $this->customerCreatedDaysAgo(400);

        self::assertSame(1, $this->purger->anonymizeAccountsWithoutOrder(365));
        self::assertSame(0, $this->purger->anonymizeAccountsWithoutOrder(365));
    }

    public function testCountingReportsTheSameAccountsWithoutTouchingThem(): void
    {
        $customer = $this->customerCreatedDaysAgo(400);

        self::assertSame(1, $this->purger->countAccountsWithoutOrder(365));
        self::assertFalse($this->isAnonymized($customer), 'A dry run must not erase anything.');
        self::assertSame(1, $this->purger->countAccountsWithoutOrder(365));
    }

    /**
     * A guest gave the shop a name and an address just as a registered customer did,
     * and the retention period runs from the same day. Nothing about being passwordless
     * makes that data keepable for longer.
     */
    public function testAnonymizesAGuestThatNeverOrderedLikeAnyOtherAccount(): void
    {
        $guest = $this->factory->guestCustomer($this->factory->customerTitle());
        $guest
            ->setCreatedAt(new \DateTime('-400 days'))
            ->save($this->getPropelConnection());

        self::assertSame(1, $this->purger->anonymizeAccountsWithoutOrder(365));

        self::assertTrue($this->isAnonymized($guest));
    }

    public function testAnonymizesAGuestIdleSinceItsLastOrder(): void
    {
        $guest = $this->factory->guestCustomer($this->factory->customerTitle());
        $guest
            ->setCreatedAt(new \DateTime('-2000 days'))
            ->save($this->getPropelConnection());
        $this->orderCreatedDaysAgo($guest, 1500);

        self::assertSame(1, $this->purger->anonymizeAccountsAfterLastOrder(365));

        self::assertTrue($this->isAnonymized($guest));
    }

    /**
     * @return iterable<string, array{QuoteState, int, bool}>
     */
    public static function quotes(): iterable
    {
        foreach ([QuoteState::Draft, QuoteState::Requested, QuoteState::Quoted, QuoteState::Countered] as $state) {
            yield $state->value.', old' => [$state, 390, true];
        }

        // An accepted quote nobody orders never leaves that state.
        foreach ([QuoteState::Accepted, QuoteState::Rejected, QuoteState::Expired, QuoteState::Ordered] as $state) {
            yield $state->value.', old' => [$state, 390, false];
            yield $state->value.', recent' => [$state, 5, true];
        }
    }

    #[DataProvider('quotes')]
    public function testAQuoteKeepsTheAccountWhileItRunsOrWhenItMovedWithinThePeriod(QuoteState $state, int $daysAgo, bool $kept): void
    {
        $withoutOrder = $this->customerCreatedDaysAgo(400);
        $afterLastOrder = $this->customerCreatedDaysAgo(2000);
        $this->orderCreatedDaysAgo($afterLastOrder, 1500);

        foreach ([$withoutOrder, $afterLastOrder] as $customer) {
            (new Quote())
                ->setRef('PURGE-'.$customer->getId())
                ->setCustomerId($customer->getId())
                ->setState($state->value)
                ->setCurrencyId($this->factory->currency()->getId())
                ->setCreatedAt(new \DateTime(\sprintf('-%d days', $daysAgo)))
                ->setUpdatedAt(new \DateTime(\sprintf('-%d days', $daysAgo)))
                ->save($this->getPropelConnection());
        }

        $this->assertPurged($kept, $withoutOrder, $afterLastOrder);
    }

    /**
     * @return iterable<string, array{OrderApprovalStatus, bool, bool}>
     */
    public static function approvals(): iterable
    {
        yield 'pending' => [OrderApprovalStatus::Pending, false, true];
        yield 'accepted, never ordered' => [OrderApprovalStatus::Accepted, false, false];
        yield 'accepted and ordered' => [OrderApprovalStatus::Accepted, true, false];
        yield 'rejected' => [OrderApprovalStatus::Rejected, false, false];
    }

    #[DataProvider('approvals')]
    public function testAnApprovalRequestKeepsTheAccountOfTheBuyerWhileItRuns(OrderApprovalStatus $status, bool $ordered, bool $kept): void
    {
        $company = (new Company())->setName('Purge');
        $company->save($this->getPropelConnection());
        $customer = $this->customerCreatedDaysAgo(2000);
        $order = $this->orderCreatedDaysAgo($customer, 1500);
        (new OrderApprovalRequest())
            ->setCompanyId($company->getId())
            ->setCustomerId($customer->getId())
            ->setStatus($status->value)
            ->setTriggerReasons('[]')
            ->setCurrencyId($this->factory->currency()->getId())
            ->setTotalAmount('10')
            ->setTotalAmountDefaultCurrency('10')
            ->setExpiresAt(new \DateTime('+1 day'))
            ->setOrderId($ordered ? $order->getId() : null)
            ->save($this->getPropelConnection());

        self::assertSame($kept ? 0 : 1, $this->purger->anonymizeAccountsAfterLastOrder(365));
        self::assertSame(!$kept, $this->isAnonymized($customer));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function returns(): iterable
    {
        yield 'requested' => [OrderReturnStatus::CODE_REQUESTED, true];
        yield 'information awaited' => [OrderReturnStatus::CODE_INFO_AWAITED, true];
        yield 'accepted' => [OrderReturnStatus::CODE_ACCEPTED, true];
        yield 'received' => [OrderReturnStatus::CODE_RECEIVED, true];
        yield 'refused' => [OrderReturnStatus::CODE_REFUSED, false];
        yield 'settled' => [OrderReturnStatus::CODE_SETTLED, false];
        yield 'expired' => [OrderReturnStatus::CODE_EXPIRED, false];
    }

    #[DataProvider('returns')]
    public function testAReturnKeepsTheAccountWhileItRuns(string $statusCode, bool $kept): void
    {
        $customer = $this->customerCreatedDaysAgo(2000);
        $order = $this->orderCreatedDaysAgo($customer, 1500);
        (new OrderReturn())
            ->setOrderId($order->getId())
            ->setCustomerId($customer->getId())
            ->setStatusId(OrderReturnStatusQuery::create()->findIdByCode($statusCode))
            ->setExpectedResolution(OrderReturn::RESOLUTION_REFUND)
            ->save($this->getPropelConnection());

        self::assertSame($kept ? 0 : 1, $this->purger->anonymizeAccountsAfterLastOrder(365));
        self::assertSame(!$kept, $this->isAnonymized($customer));
    }

    /**
     * @return iterable<string, array{SubscriptionStatus}>
     */
    public static function subscriptionStatuses(): iterable
    {
        foreach (SubscriptionStatus::cases() as $status) {
            yield $status->value => [$status];
        }
    }

    #[DataProvider('subscriptionStatuses')]
    public function testASubscriptionKeepsTheAccountUntilItEnds(SubscriptionStatus $status): void
    {
        $withoutOrder = $this->customerCreatedDaysAgo(400);
        $afterLastOrder = $this->customerCreatedDaysAgo(2000);
        $this->orderCreatedDaysAgo($afterLastOrder, 1500);

        foreach ([$withoutOrder, $afterLastOrder] as $customer) {
            (new Subscription())
                ->setRef('PURGE-'.$customer->getId())
                ->setCustomerId($customer->getId())
                ->setCurrencyId($this->factory->currency()->getId())
                ->setLangId($this->factory->lang()->getId())
                ->setDeliveryModuleId(ModuleQuery::create()->findOneByCode('CustomDelivery')?->getId())
                ->setPaymentModuleId(ModuleQuery::create()->findOneByCode('Cheque')?->getId())
                ->setPeriodUnit('month')
                ->setUnitPrice('10')
                ->setBillingAnchorDay(1)
                ->setCurrentPeriodStart(new \DateTime('-400 days'))
                ->setCurrentPeriodEnd(new \DateTime('-370 days'))
                ->setStatus($status->value)
                ->save($this->getPropelConnection());
        }

        $this->assertPurged(SubscriptionStatus::Ended !== $status, $withoutOrder, $afterLastOrder);
    }

    private function assertPurged(bool $kept, Customer $withoutOrder, Customer $afterLastOrder): void
    {
        self::assertSame($kept ? 0 : 1, $this->purger->anonymizeAccountsWithoutOrder(365));
        self::assertSame($kept ? 0 : 1, $this->purger->anonymizeAccountsAfterLastOrder(365));
        self::assertSame(!$kept, $this->isAnonymized($withoutOrder));
        self::assertSame(!$kept, $this->isAnonymized($afterLastOrder));
    }

    private function customerCreatedDaysAgo(int $days): Customer
    {
        $customer = $this->factory->customer($this->factory->customerTitle());
        $customer
            ->setCreatedAt(new \DateTime(\sprintf('-%d days', $days)))
            ->save($this->getPropelConnection());

        return $customer;
    }

    private function orderCreatedDaysAgo(Customer $customer, int $days): Order
    {
        $order = $this->factory->order($customer);
        $order
            ->setCreatedAt(new \DateTime(\sprintf('-%d days', $days)))
            ->save($this->getPropelConnection());

        return $order;
    }

    private function isAnonymized(Customer $customer): bool
    {
        $reloaded = CustomerQuery::create()->findPk($customer->getId());
        self::assertNotNull($reloaded);

        if (null === $reloaded->getAnonymizedAt()) {
            return false;
        }

        self::assertSame(CustomerAnonymizer::ANONYMIZED_VALUE, $reloaded->getLastname());

        return true;
    }
}
