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

use Propel\Runtime\Exception\PropelException;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Model\ConfigQuery;
use Thelia\Model\CustomerQuery;
use Thelia\Model\Module;
use Thelia\Model\ModuleQuery;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderSettlement;
use Thelia\Model\OrderSettlementQuery;
use Thelia\Model\ResourceQuery;
use Thelia\Model\TradeTermsAssignmentQuery;
use Thelia\Model\TradeTermsModule;
use Thelia\Model\TradeTermsModuleQuery;
use Thelia\Model\TradeTermsQuery;

/**
 * What the tables of the trade terms and of the credit account hold and refuse, whoever writes
 * them: the models, then the rules of the database (unique code, one target per assignment,
 * cascade, restrict) that no code is left to keep.
 */
final class TradeTermsSchemaTest extends CreditTestCase
{
    public function testASetKeepsWhatItIsGivenAndTheDefaultsOfItsColumns(): void
    {
        $terms = $this->terms('net-30');

        $reloaded = TradeTermsQuery::create()->findPk($terms->getId());

        self::assertSame('net-30', $reloaded->getCode());
        self::assertSame(0, $reloaded->getPaymentDelayDays());
        self::assertSame('invoice_date', $reloaded->getPaymentDelayStart());
        self::assertNull($reloaded->getEarlyPaymentDiscount());
        self::assertNull($reloaded->getFreeShippingFrom());
        self::assertNull($reloaded->getCreditLimit(), 'No limit is no right to pay on account.');
        self::assertSame(100, $reloaded->getPriority());
        self::assertSame(1, $reloaded->getActive(), 'TINYINT reads as an int.');
        self::assertNotNull($reloaded->getCreatedAt());
    }

    public function testTheAmountsOfASetAreStoredAsDecimalStrings(): void
    {
        $terms = $this->terms('eom-60', ['PaymentDelayDays' => 60, 'PaymentDelayStart' => 'end_of_month', 'EarlyPaymentDiscount' => '2.5', 'FreeShippingFrom' => '350', 'CreditLimit' => '2000.5']);

        $reloaded = TradeTermsQuery::create()->findPk($terms->getId());

        self::assertSame(60, $reloaded->getPaymentDelayDays());
        self::assertSame('2.500000', $reloaded->getEarlyPaymentDiscount());
        self::assertSame('350.000000', $reloaded->getFreeShippingFrom());
        self::assertSame('2000.500000', $reloaded->getCreditLimit());
        self::assertSame(\Thelia\Domain\TradeTerms\PaymentDelayStart::EndOfMonth, $reloaded->paymentDelayStart());
    }

    public function testAValueTheColumnShouldNotHoldCountsFromTheInvoiceDate(): void
    {
        $terms = $this->terms('odd', ['PaymentDelayStart' => 'whenever']);

        self::assertSame(\Thelia\Domain\TradeTerms\PaymentDelayStart::InvoiceDate, $terms->paymentDelayStart());
    }

    public function testTheTitleOfASetIsTranslated(): void
    {
        $terms = $this->terms('net-30');
        $terms->setLocale('fr_FR')->setTitle('30 jours');
        $terms->save($this->getPropelConnection());

        $reloaded = TradeTermsQuery::create()->findPk($terms->getId());

        self::assertSame('net-30', $reloaded->setLocale('en_US')->getTitle());
        self::assertSame('30 jours', $reloaded->setLocale('fr_FR')->getTitle());
    }

    public function testTheCodeOfASetIsUnique(): void
    {
        $this->terms('same-code');

        $this->expectException(PropelException::class);
        $this->terms('same-code');
    }

    public function testASetIsAssignedToACustomerAGroupAndACompanyAtOnceButOnlyOnceToEach(): void
    {
        $terms = $this->terms('shared');
        $customer = $this->customer();
        $group = $this->fixtures->customerGroup('wholesale');
        $company = $this->companyOf($this->customer());

        $this->assignToCustomer($terms, $customer);
        $this->assignToGroup($terms, $group);
        $this->assignToCompany($terms, $company);

        self::assertSame(3, TradeTermsAssignmentQuery::create()->filterByTradeTermsId($terms->getId())->count());

        foreach ([fn () => $this->assignToCustomer($terms, $customer), fn () => $this->assignToGroup($terms, $group), fn () => $this->assignToCompany($terms, $company)] as $again) {
            try {
                $again();
                self::fail('An assignment twice must be refused by the database.');
            } catch (PropelException) {
            }
        }

        self::assertSame(3, TradeTermsAssignmentQuery::create()->filterByTradeTermsId($terms->getId())->count());
    }

    public function testDeletingASetTakesItsAssignmentsAndItsModulesWithIt(): void
    {
        $terms = $this->terms('gone');
        $this->assignToCustomer($terms, $this->customer());
        $module = $this->paymentModule();
        (new TradeTermsModule())->setTradeTermsId($terms->getId())->setModuleId($module->getId())->setAccess('deny')->save($this->getPropelConnection());

        $terms->delete($this->getPropelConnection());

        self::assertSame(0, TradeTermsAssignmentQuery::create()->filterByTradeTermsId($terms->getId())->count());
        self::assertSame(0, TradeTermsModuleQuery::create()->filterByTradeTermsId($terms->getId())->count());
    }

    public function testDeletingACustomerTakesItsAssignmentsWithIt(): void
    {
        $terms = $this->terms('kept');
        $customer = $this->customer();
        $this->assignToCustomer($terms, $customer);

        $customer->delete($this->getPropelConnection());

        self::assertSame(0, TradeTermsAssignmentQuery::create()->filterByTradeTermsId($terms->getId())->count());
        self::assertNotNull(TradeTermsQuery::create()->findPk($terms->getId()), 'The set itself stays.');
    }

    public function testAModuleIsAllowedOrDeniedOncePerSet(): void
    {
        $terms = $this->terms('modules');
        $module = $this->paymentModule();
        (new TradeTermsModule())->setTradeTermsId($terms->getId())->setModuleId($module->getId())->setAccess('allow')->save($this->getPropelConnection());

        $this->expectException(PropelException::class);
        (new TradeTermsModule())->setTradeTermsId($terms->getId())->setModuleId($module->getId())->setAccess('deny')->save($this->getPropelConnection());
    }

    public function testAnOrderAndACustomerStartOutsideTheCredit(): void
    {
        $customer = $this->customer();
        $order = $this->fixtures->order($customer);

        $storedOrder = OrderQuery::create()->findPk($order->getId());
        $storedCustomer = CustomerQuery::create()->findPk($customer->getId());

        self::assertSame(0, $storedOrder->getOutstanding(), 'TINYINT reads as an int.');
        self::assertNull($storedOrder->getDueDate());
        self::assertSame(0, $storedCustomer->getCreditBlocked());
        self::assertNull($storedCustomer->getCreditOverrideUntil());
    }

    public function testASettlementKeepsWhatItIsGivenAndIsNotCancelled(): void
    {
        $order = $this->fixtures->order($this->customer());

        $settlement = (new OrderSettlement())
            ->setOrderId($order->getId())
            ->setAmount('300.5')
            ->setCurrencyId($order->getCurrencyId())
            ->setPaidAt('2026-06-10')
            ->setMethod('transfer')
            ->setReference('VIR-1')
            ->setNote('Received')
            ->setAdminId(7)
            ->setAdminLogin('accountant');
        $settlement->save($this->getPropelConnection());

        $reloaded = OrderSettlementQuery::create()->findPk($settlement->getId());

        self::assertSame('300.500000', $reloaded->getAmount());
        self::assertSame('2026-06-10', $reloaded->getPaidAt('Y-m-d'));
        self::assertSame(7, $reloaded->getAdminId(), 'The administrator is a plain column: no account has to exist under that id.');
        self::assertNull($reloaded->getCancelledAt());
        self::assertNull($reloaded->getCancelledByAdminId());
        self::assertNull($reloaded->getCancelReason());
        self::assertNotNull($reloaded->getCreatedAt());
    }

    public function testTheSettlementsOfAnOrderGoWithIt(): void
    {
        $order = $this->fixtures->order($this->customer());
        $settlement = (new OrderSettlement())
            ->setOrderId($order->getId())->setAmount('1')->setCurrencyId($order->getCurrencyId())->setPaidAt('2026-06-10')->setMethod('transfer')->setAdminId(1)->setAdminLogin('a');
        $settlement->save($this->getPropelConnection());

        $this->getPropelConnection()->exec('DELETE FROM `order_version` WHERE `id` = '.(int) $order->getId());
        $this->getPropelConnection()->exec('DELETE FROM `order` WHERE `id` = '.(int) $order->getId());

        self::assertNull(OrderSettlementQuery::create()->findPk($settlement->getId()));
    }

    public function testTheSettingOfTheShopIsSeededToCountEverything(): void
    {
        self::assertSame('1', ConfigQuery::read('credit_outstanding_includes_unshipped'));
    }

    public function testTheCreditResourceIsSeededAndItsConstantNamesIt(): void
    {
        self::assertSame('admin.customer.credit', AdminResources::CUSTOMER_CREDIT);
        self::assertNotNull(ResourceQuery::create()->findOneByCode(AdminResources::CUSTOMER_CREDIT));
    }

    private function paymentModule(): Module
    {
        return ModuleQuery::create()->findOneByCode('Cheque') ?? throw new \RuntimeException('No payment module installed.');
    }
}
