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

use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Thelia\Domain\Credit\Service\OutstandingCalculator;
use Thelia\Domain\Payment\Enum\OrderPaymentPartState;
use Thelia\Model\Company;
use Thelia\Model\CompanyCustomer;
use Thelia\Model\CompanyRoleQuery;
use Thelia\Model\Customer;
use Thelia\Model\CustomerGroup;
use Thelia\Model\Order;
use Thelia\Model\OrderPaymentPart;
use Thelia\Model\TradeTerms;
use Thelia\Model\TradeTermsAssignment;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;

/**
 * What the tests of the credit account share: customers, orders counted in the outstanding and
 * sets of trade terms, written in the test transaction.
 */
abstract class CreditTestCase extends IntegrationTestCase
{
    protected FixtureFactory $fixtures;

    protected EventDispatcherInterface $dispatcher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixtures = $this->createFixtureFactory();
        $dispatcher = static::getContainer()->get('event_dispatcher');
        \assert($dispatcher instanceof EventDispatcherInterface);
        $this->dispatcher = $dispatcher;
    }

    protected function customer(): Customer
    {
        return $this->fixtures->customer($this->fixtures->customerTitle());
    }

    /**
     * An order of one line at the price given, no tax, counted in the outstanding of its customer.
     *
     * @param array<string, mixed> $overrides read by FixtureFactory::order(), plus `outstanding` (1)
     */
    protected function orderOf(Customer $customer, string $price, array $overrides = []): Order
    {
        $outstanding = (int) ($overrides['outstanding'] ?? 1);
        unset($overrides['outstanding']);

        $order = $this->fixtures->order($customer, $overrides);
        $this->fixtures->orderProduct($order, ['price' => $price, 'promoPrice' => $price]);
        $order->setOutstanding($outstanding)->save($this->getPropelConnection());

        return $order;
    }

    /**
     * A part of an order paid with several means: the primary one is what is left on account.
     */
    protected function paymentPart(Order $order, string $amount, OrderPaymentPartState $state, bool $isPrimary = false): void
    {
        (new OrderPaymentPart())
            ->setOrderId((int) $order->getId())
            ->setPaymentModuleId((int) $order->getPaymentModuleId())
            ->setAmount($amount)
            ->setState($state->value)
            ->setIsPrimary($isPrimary ? 1 : 0)
            ->setPosition($isPrimary ? 1 : 0)
            ->save($this->getPropelConnection());
    }

    /**
     * @param array<string, mixed> $values columns by their name in the model: PaymentDelayDays, CreditLimit, Priority...
     */
    protected function terms(string $code, array $values = []): TradeTerms
    {
        $terms = new TradeTerms();
        $terms->setCode($code);
        $terms->setLocale('en_US')->setTitle($code);

        foreach ($values as $column => $value) {
            $terms->{'set'.$column}($value);
        }

        $terms->save($this->getPropelConnection());

        return $terms;
    }

    protected function assignToCustomer(TradeTerms $terms, Customer $customer): void
    {
        (new TradeTermsAssignment())->setTradeTermsId($terms->getId())->setCustomerId($customer->getId())->save($this->getPropelConnection());
    }

    protected function assignToGroup(TradeTerms $terms, CustomerGroup $group): void
    {
        (new TradeTermsAssignment())->setTradeTermsId($terms->getId())->setCustomerGroupId($group->getId())->save($this->getPropelConnection());
    }

    protected function assignToCompany(TradeTerms $terms, Company $company): void
    {
        (new TradeTermsAssignment())->setTradeTermsId($terms->getId())->setCompanyId($company->getId())->save($this->getPropelConnection());
    }

    protected function companyOf(Customer $customer): Company
    {
        $company = (new Company())->setName('Acme');
        $company->save($this->getPropelConnection());

        $role = CompanyRoleQuery::create()->filterByCode('buyer')->filterByCompanyId(null)->findOne();
        (new CompanyCustomer())
            ->setCompanyId($company->getId())
            ->setCustomerId($customer->getId())
            ->setCompanyRoleId($role->getId())
            ->save($this->getPropelConnection());

        return $company;
    }

    protected function calculator(): OutstandingCalculator
    {
        return new OutstandingCalculator();
    }
}
