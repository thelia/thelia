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

use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Company\Service\CompanyMembershipReader;
use Thelia\Domain\Credit\EventListener\CountOnAccountOrderInOutstandingListener;
use Thelia\Domain\Credit\EventListener\SetDueDateOnInvoicingListener;
use Thelia\Domain\Customer\Service\CustomerGroupResolver;
use Thelia\Domain\Pricing\CatalogActivityProbe;
use Thelia\Domain\TradeTerms\TradeTermsResolver;
use Thelia\Model\Customer;
use Thelia\Model\Module;
use Thelia\Model\Order;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderStatusQuery;
use Thelia\Module\BaseModule;
use Thelia\Tests\Support\Payment\OnAccountTestPaymentModule;

final class OnAccountOrderTest extends CreditTestCase
{
    public function testAnOrderPlacedWithAModuleOnAccountIsCountedInTheOutstanding(): void
    {
        $order = $this->orderOf($this->customer(), '100', ['outstanding' => 0]);
        $order->setPaymentModuleId($this->onAccountModule()->getId())->save($this->getPropelConnection());

        (new CountOnAccountOrderInOutstandingListener())->onOrderPlaced(new OrderEvent($order));

        self::assertSame(1, $this->stored($order)->getOutstanding());
    }

    public function testAnOrderPlacedWithAnotherModuleIsNot(): void
    {
        $order = $this->orderOf($this->customer(), '100', ['outstanding' => 0]);

        (new CountOnAccountOrderInOutstandingListener())->onOrderPlaced(new OrderEvent($order));

        self::assertSame(0, $this->stored($order)->getOutstanding(), 'The order is placed with the cheque module of the fixtures.');
    }

    public function testTheCoreListensToTheOrderPlacedBeforeThePaymentModuleIsCalled(): void
    {
        $classes = array_map(
            static fn (mixed $listener): string => \is_array($listener) && \is_object($listener[0]) ? $listener[0]::class : '',
            $this->dispatcher->getListeners(TheliaEvents::ORDER_BEFORE_PAYMENT),
        );

        self::assertContains(CountOnAccountOrderInOutstandingListener::class, $classes);

        $classes = array_map(
            static fn (mixed $listener): string => \is_array($listener) && \is_object($listener[0]) ? $listener[0]::class : '',
            $this->dispatcher->getListeners(TheliaEvents::ORDER_UPDATE_STATUS),
        );

        self::assertContains(SetDueDateOnInvoicingListener::class, $classes);
    }

    public function testTheDueDateIsTheInvoiceDatePlusTheDelay(): void
    {
        $customer = $this->customer();
        $this->assignToCustomer($this->terms('net-30', ['PaymentDelayDays' => 30, 'PaymentDelayStart' => 'invoice_date']), $customer);

        $order = $this->invoiced($customer, '2026-01-15 10:00:00');
        $this->listener()->onOrderStatusUpdate(new OrderEvent($order));

        self::assertSame('2026-02-14', $this->stored($order)->getDueDate('Y-m-d'));
    }

    public function testTheDueDateIsTheEndOfTheMonthWhenTheTermsSayEndOfMonth(): void
    {
        $customer = $this->customer();
        $this->assignToCustomer($this->terms('eom-30', ['PaymentDelayDays' => 30, 'PaymentDelayStart' => 'end_of_month']), $customer);

        $order = $this->invoiced($customer, '2026-01-15 10:00:00');
        $this->listener()->onOrderStatusUpdate(new OrderEvent($order));

        self::assertSame('2026-02-28', $this->stored($order)->getDueDate('Y-m-d'));
    }

    public function testTheDueDateIsWrittenOnceWhateverTheTermsBecome(): void
    {
        $customer = $this->customer();
        $terms = $this->terms('net-30', ['PaymentDelayDays' => 30]);
        $this->assignToCustomer($terms, $customer);

        $order = $this->invoiced($customer, '2026-01-15 10:00:00');
        $this->listener()->onOrderStatusUpdate(new OrderEvent($order));
        $terms->setPaymentDelayDays(90)->save($this->getPropelConnection());
        $this->listener()->onOrderStatusUpdate(new OrderEvent($this->stored($order)));

        self::assertSame('2026-02-14', $this->stored($order)->getDueDate('Y-m-d'));
    }

    public function testAnOrderNotCountedInTheOutstandingGetsNoDueDate(): void
    {
        $customer = $this->customer();
        $this->assignToCustomer($this->terms('net-30', ['PaymentDelayDays' => 30]), $customer);

        $order = $this->invoiced($customer, '2026-01-15 10:00:00', outstanding: 0);
        $this->listener()->onOrderStatusUpdate(new OrderEvent($order));

        self::assertNull($this->stored($order)->getDueDate());
    }

    public function testAnOrderNotInvoicedYetGetsNoDueDate(): void
    {
        $customer = $this->customer();
        $this->assignToCustomer($this->terms('net-30', ['PaymentDelayDays' => 30]), $customer);

        $order = $this->orderOf($customer, '100');
        $this->listener()->onOrderStatusUpdate(new OrderEvent($order));

        self::assertNull($this->stored($order)->getDueDate());
    }

    public function testACustomerWithNoTermsGetsNoDueDate(): void
    {
        $customer = $this->customer();

        $order = $this->invoiced($customer, '2026-01-15 10:00:00');
        $this->listener()->onOrderStatusUpdate(new OrderEvent($order));

        self::assertNull($this->stored($order)->getDueDate());
    }

    public function testTheDueDateIsGivenWhenTheOrderBecomesPaidThroughTheStatusEvent(): void
    {
        $customer = $this->customer();
        $this->assignToCustomer($this->terms('net-30', ['PaymentDelayDays' => 30]), $customer);
        $order = $this->orderOf($customer, '100');

        $this->dispatcher->dispatch(
            (new OrderEvent($order))->setStatus((int) OrderStatusQuery::getPaidStatus()->getId()),
            TheliaEvents::ORDER_UPDATE_STATUS,
        );

        $stored = $this->stored($order);
        self::assertNotNull($stored->getInvoiceDate());
        self::assertSame($stored->getInvoiceDate('Y-m-d'), (new \DateTimeImmutable($stored->getDueDate('Y-m-d').' -30 days'))->format('Y-m-d'));
    }

    private function invoiced(Customer $customer, string $invoiceDate, int $outstanding = 1): Order
    {
        $order = $this->orderOf($customer, '100', ['outstanding' => $outstanding]);
        $order->setInvoiceDate($invoiceDate)->save($this->getPropelConnection());

        return $order;
    }

    private function stored(Order $order): Order
    {
        return OrderQuery::create()->filterById($order->getId())->findOne();
    }

    private function listener(): SetDueDateOnInvoicingListener
    {
        return new SetDueDateOnInvoicingListener(new TradeTermsResolver(new CustomerGroupResolver(new CatalogActivityProbe()), new CompanyMembershipReader()));
    }

    private function onAccountModule(): Module
    {
        $module = (new Module())
            ->setCode(OnAccountTestPaymentModule::getModuleCode())
            ->setFullNamespace(OnAccountTestPaymentModule::class)
            ->setVersion('1.0.0')
            ->setType(BaseModule::PAYMENT_MODULE_TYPE)
            ->setCategory('payment')
            ->setActivate(BaseModule::IS_ACTIVATED);
        $module->save($this->getPropelConnection());

        return $module;
    }
}
