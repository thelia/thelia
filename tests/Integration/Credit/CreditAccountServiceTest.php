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

use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Company\Service\CompanyMembershipReader;
use Thelia\Domain\Credit\Event\CreditAccountEvent;
use Thelia\Domain\Credit\Exception\InvalidCreditOverrideException;
use Thelia\Domain\Credit\Service\CreditAccountService;
use Thelia\Domain\Customer\Service\CustomerGroupResolver;
use Thelia\Domain\Pricing\CatalogActivityProbe;
use Thelia\Domain\TradeTerms\TradeTermsOrigin;
use Thelia\Domain\TradeTerms\TradeTermsResolver;
use Thelia\Model\CustomerQuery;

final class CreditAccountServiceTest extends CreditTestCase
{
    /** @var list<CreditAccountEvent> */
    private array $heard = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->heard = [];

        foreach ([
            TheliaEvents::CREDIT_ACCOUNT_BLOCK,
            TheliaEvents::CREDIT_ACCOUNT_UNBLOCK,
            TheliaEvents::CREDIT_ACCOUNT_OVERRIDE_GRANT,
            TheliaEvents::CREDIT_ACCOUNT_OVERRIDE_REVOKE,
        ] as $name) {
            $this->dispatcher->addListener($name, function (CreditAccountEvent $event) use ($name): void {
                $this->heard[$name] = $event;
            });
        }
    }

    public function testACustomerWithNoTermsHasNoRightToPayOnAccount(): void
    {
        $customer = $this->customer();
        $this->orderOf($customer, '100');

        $position = $this->service()->positionOf($customer);

        self::assertFalse($position->hasCreditRight());
        self::assertNull($position->limit);
        self::assertNull($position->available);
        self::assertNull($this->service()->availableOf($customer));
        self::assertSame('100.000000', $position->outstanding);
        self::assertNull($position->tradeTermsId);
    }

    public function testTermsWithNoLimitGiveNoRightEither(): void
    {
        $customer = $this->customer();
        $this->assignToCustomer($this->terms('no-limit', ['PaymentDelayDays' => 30]), $customer);

        $position = $this->service()->positionOf($customer);

        self::assertFalse($position->hasCreditRight());
        self::assertNull($position->available);
        self::assertNotNull($position->tradeTermsId);
    }

    public function testTheAvailableIsTheLimitLessTheOutstanding(): void
    {
        $customer = $this->customer();
        $terms = $this->terms('limited', ['CreditLimit' => '2000']);
        $this->assignToCustomer($terms, $customer);
        $order = $this->orderOf($customer, '800');

        $position = $this->service()->positionOf($customer);

        self::assertTrue($position->hasCreditRight());
        self::assertSame('2000.000000', $position->limit);
        self::assertSame('800.000000', $position->outstanding);
        self::assertSame('1200.000000', $position->available);
        self::assertSame($terms->getId(), $position->tradeTermsId);
        self::assertSame(TradeTermsOrigin::Customer, $position->tradeTermsOrigin);
        self::assertNotNull($order->getId());
    }

    public function testTheAvailableGoesNegativeOnceTheLimitIsExceeded(): void
    {
        $customer = $this->customer();
        $this->assignToCustomer($this->terms('small', ['CreditLimit' => '500']), $customer);
        $this->orderOf($customer, '800');

        self::assertSame('-300.000000', $this->service()->availableOf($customer));
    }

    public function testBlockingAndUnblockingAreWrittenWithTheirAuthorAndAnnounced(): void
    {
        $customer = $this->customer();
        $admin = $this->fixtures->admin(['login' => 'accountant']);

        $this->service()->block($customer, $admin);

        self::assertTrue($this->service()->positionOf($customer)->blocked);
        self::assertSame(1, CustomerQuery::create()->filterById($customer->getId())->findOne()->getCreditBlocked());
        self::assertSame($customer->getId(), $this->heard[TheliaEvents::CREDIT_ACCOUNT_BLOCK]->getCustomer()->getId());
        self::assertSame('accountant', $this->heard[TheliaEvents::CREDIT_ACCOUNT_BLOCK]->getAdmin()->getLogin());
        self::assertSame('accountant', CustomerQuery::create()->filterById($customer->getId())->findOne()->getVersionCreatedBy(), 'The history of the account names who blocked it.');

        $this->service()->unblock($customer, $admin);

        self::assertFalse($this->service()->positionOf($customer)->blocked);
        self::assertArrayHasKey(TheliaEvents::CREDIT_ACCOUNT_UNBLOCK, $this->heard);
    }

    public function testAnOverrunIsADateAndEndsByItself(): void
    {
        $customer = $this->customer();
        $admin = $this->fixtures->admin();
        $now = new \DateTimeImmutable('2026-06-01 10:00:00');
        $until = new \DateTimeImmutable('2026-06-15 10:00:00');

        $this->service()->grantOverride($customer, $until, $admin, $now);

        $position = $this->service()->positionOf($customer, $now);
        self::assertTrue($position->overrideActive);
        self::assertSame('2026-06-15 10:00:00', $position->overrideUntil?->format('Y-m-d H:i:s'));
        self::assertSame('2026-06-15 10:00:00', $this->heard[TheliaEvents::CREDIT_ACCOUNT_OVERRIDE_GRANT]->getOverrideUntil()?->format('Y-m-d H:i:s'));

        $later = $this->service()->positionOf($customer, new \DateTimeImmutable('2026-06-15 10:00:01'));
        self::assertFalse($later->overrideActive, 'Past its date the overrun grants nothing, with no write to turn it off.');
        self::assertNotNull($later->overrideUntil, 'The date stays, as the trace of the grant.');
    }

    public function testAnOverrunEndingInThePastIsRefusedAndWritesNothing(): void
    {
        $customer = $this->customer();

        try {
            $this->service()->grantOverride($customer, new \DateTimeImmutable('2020-01-01'), $this->fixtures->admin());
            self::fail('An overrun that ends in the past must be refused.');
        } catch (InvalidCreditOverrideException) {
        }

        self::assertNull($this->service()->positionOf($customer)->overrideUntil);
        self::assertArrayNotHasKey(TheliaEvents::CREDIT_ACCOUNT_OVERRIDE_GRANT, $this->heard);
    }

    public function testAnOverrunCanBeWithdrawn(): void
    {
        $customer = $this->customer();
        $admin = $this->fixtures->admin();
        $this->service()->grantOverride($customer, new \DateTimeImmutable('+10 days'), $admin);

        $this->service()->revokeOverride($customer, $admin);

        $position = $this->service()->positionOf($customer);
        self::assertFalse($position->overrideActive);
        self::assertNull($position->overrideUntil);
        self::assertArrayHasKey(TheliaEvents::CREDIT_ACCOUNT_OVERRIDE_REVOKE, $this->heard);
    }

    public function testTheStateIsReadBackFromTheDatabaseNotFromTheObjectOfTheCaller(): void
    {
        $customer = $this->customer();
        $stale = CustomerQuery::create()->filterById($customer->getId())->findOne();

        $this->service()->block($customer, $this->fixtures->admin());

        self::assertSame(0, $stale->getCreditBlocked());
        self::assertTrue($this->service()->positionOf($stale)->blocked);
    }

    private function service(): CreditAccountService
    {
        return new CreditAccountService(
            new TradeTermsResolver(new CustomerGroupResolver(new CatalogActivityProbe()), new CompanyMembershipReader()),
            $this->calculator(),
            $this->dispatcher,
        );
    }
}
