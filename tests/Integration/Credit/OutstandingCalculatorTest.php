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

use PHPUnit\Framework\Attributes\DataProvider;
use Thelia\Domain\Credit\DTO\DuePaymentsFilter;
use Thelia\Domain\Credit\Service\CreditAmount;
use Thelia\Domain\Credit\Service\DuePaymentsReader;
use Thelia\Domain\Credit\Service\OutstandingCalculator;
use Thelia\Domain\Payment\Enum\OrderPaymentPartState;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderSettlement;
use Thelia\Model\OrderStatus;
use Thelia\Model\OrderStatusQuery;

final class OutstandingCalculatorTest extends CreditTestCase
{
    public function testACustomerWithNoOrderOwesNothing(): void
    {
        self::assertSame('0.000000', $this->calculator()->outstandingWithoutMemo((int) $this->customer()->getId()));
    }

    public function testAnOrderNotSettledIsOwedInFull(): void
    {
        $customer = $this->customer();
        $this->orderOf($customer, '800');

        self::assertSame('800.000000', $this->calculator()->outstandingWithoutMemo((int) $customer->getId()));
    }

    public function testThePostageIsPartOfWhatIsOwed(): void
    {
        $customer = $this->customer();
        $this->orderOf($customer, '100', ['postage' => '12.5']);

        self::assertSame('112.500000', $this->calculator()->outstandingWithoutMemo((int) $customer->getId()));
    }

    public function testAPartialSettlementComesOffTheOutstanding(): void
    {
        $customer = $this->customer();
        $order = $this->orderOf($customer, '800');
        $this->settle($order->getId(), '300');

        self::assertSame('500.000000', $this->calculator()->outstandingWithoutMemo((int) $customer->getId()));
        self::assertSame('500.000000', $this->calculator()->balanceOfOrder((int) $order->getId()));
    }

    public function testOnlyWhatAGiftCardPaidIsNotOwed(): void
    {
        $customer = $this->customer();
        $order = $this->orderOf($customer, '800', ['currencyRate' => 2.0]);
        $this->paymentPart($order, '200', OrderPaymentPartState::SETTLED);
        $this->paymentPart($order, '100', OrderPaymentPartState::PENDING);
        $this->paymentPart($order, '50', OrderPaymentPartState::RELEASED);
        $this->paymentPart($order, '450', OrderPaymentPartState::PENDING, isPrimary: true);
        $this->settle($order->getId(), '100');

        self::assertSame('500.000000', $this->calculator()->balanceOfOrder((int) $order->getId()), '800 less the part of 200 taken, less the 100 settled.');
        self::assertSame('400.000000', $this->calculator()->balanceLeftOnAccount((int) $order->getId()), 'Less the part of 100 about to be taken too.');
        self::assertSame('250.000000', $this->calculator()->outstandingWithoutMemo((int) $customer->getId()));
        self::assertSame('250.000000', $this->calculator()->ageingOf((int) $customer->getId())->notDue);
    }

    public function testAFullSettlementBringsTheOutstandingBackToZero(): void
    {
        $customer = $this->customer();
        $order = $this->orderOf($customer, '800');
        $this->settle($order->getId(), '800');

        self::assertSame('0.000000', $this->calculator()->outstandingWithoutMemo((int) $customer->getId()));
    }

    public function testACancelledSettlementOwesAgain(): void
    {
        $customer = $this->customer();
        $order = $this->orderOf($customer, '800');
        $this->settle($order->getId(), '300', cancelled: true);

        self::assertSame('800.000000', $this->calculator()->outstandingWithoutMemo((int) $customer->getId()));
    }

    public function testACancelledOrderAndARefundedOneOweNothing(): void
    {
        $customer = $this->customer();
        $this->orderOf($customer, '800', ['statusCode' => OrderStatus::CODE_CANCELED]);
        $this->orderOf($customer, '200', ['statusCode' => OrderStatus::CODE_REFUNDED]);
        $kept = $this->orderOf($customer, '50');

        self::assertSame('50.000000', $this->calculator()->outstandingWithoutMemo((int) $customer->getId()));
        self::assertSame('50.000000', $this->calculator()->balanceOfOrder((int) $kept->getId()));
    }

    public function testACustomStatusStandingForACancellationOwesNothing(): void
    {
        $custom = $this->fixtures->orderStatus(['code' => 'abandoned-by-buyer', 'equivalentCode' => OrderStatus::CODE_CANCELED]);
        (new \ReflectionProperty(OrderStatusQuery::class, 'statusIdListsCache'))->setValue(null, []);

        $customer = $this->customer();
        $order = $this->orderOf($customer, '800');
        $order->setStatusId($custom->getId())->save($this->getPropelConnection());

        self::assertSame('0.000000', $this->calculator()->outstandingWithoutMemo((int) $customer->getId()));
    }

    public function testAnOrderNotCountedInTheOutstandingIsLeftOut(): void
    {
        $customer = $this->customer();
        $this->orderOf($customer, '800', ['outstanding' => 0]);

        self::assertSame('0.000000', $this->calculator()->outstandingWithoutMemo((int) $customer->getId()));
    }

    public function testTheOrdersOfAnotherCustomerAreNotCounted(): void
    {
        $customer = $this->customer();
        $this->orderOf($this->customer(), '800');
        $this->orderOf($customer, '30');

        self::assertSame('30.000000', $this->calculator()->outstandingWithoutMemo((int) $customer->getId()));
    }

    public function testAnOrderInAForeignCurrencyIsOwedInTheDefaultCurrencyAtItsOwnRate(): void
    {
        $customer = $this->customer();
        $order = $this->orderOf($customer, '1000', ['currencyRate' => 2.0]);
        $this->settle($order->getId(), '400');

        // 1000 charged, 400 settled, both in a currency worth twice the default one.
        self::assertSame('300.000000', $this->calculator()->outstandingWithoutMemo((int) $customer->getId()));
        // The balance of the order itself stays in its own currency.
        self::assertSame('600.000000', $this->calculator()->balanceOfOrder((int) $order->getId()));
    }

    public function testARateWithoutAnExactBinaryValueConvertsAsTheCheckoutConvertsIt(): void
    {
        $customer = $this->customer();
        // 0.85 is stored in a FLOAT column as 0.8500000238...: divided as such, 1000 gives 1176.470555,
        // where the checkout, which reads the rate as 0.85, judges 1176.470588.
        $this->orderOf($customer, '1000', ['currencyRate' => 0.85]);

        self::assertSame('1176.470588', $this->calculator()->outstandingWithoutMemo((int) $customer->getId()));
    }

    /**
     * @return iterable<string, array{float, string, string}> the rate, a price, what it is worth
     */
    public static function exchangeRates(): iterable
    {
        yield 'a rate near one' => [1.1, '1100.000000', '1000.000000'];
        yield 'a very weak rate' => [0.0000351, '35.100000', '1000000.000000'];
        yield 'a weak rate of five digits' => [0.0061234, '6123.400000', '1000000.000000'];
        yield 'a strong rate, read back as 16543.2' => [16543.21, '16543200.000000', '1000.000000'];
        yield 'a quotient in tens of millions' => [0.0000351, '1000.000000', '28490028.490028'];
    }

    /**
     * currency_rate is a FLOAT: the outstanding and the due payments divide by the figure PHP reads.
     */
    #[DataProvider('exchangeRates')]
    public function testTheOutstandingAndTheDuePaymentsConvertAtTheWholeRate(float $rate, string $price, string $worth): void
    {
        $customer = $this->customer();
        $this->orderOf($customer, $price, ['currencyRate' => $rate]);

        self::assertSame($worth, $this->calculator()->outstandingOf($customer));

        $page = (new DuePaymentsReader($this->calculator()))->page(new DuePaymentsFilter(customerId: (int) $customer->getId()), 1, 10);

        self::assertSame($worth, $page->remainingTotal);
        self::assertSame($worth, $page->rows[0]->remaining);
    }

    public function testAnOrderEditedDownUnderWhatWasSettledDoesNotLendToTheOthers(): void
    {
        $customer = $this->customer();
        $edited = $this->orderOf($customer, '100');
        $this->settle($edited->getId(), '100');
        $edited->getOrderProducts()->getFirst()->setPrice('40.000000')->setPromoPrice('40.000000')->save($this->getPropelConnection());
        $this->orderOf($customer, '70');

        self::assertSame('70.000000', $this->calculator()->outstandingWithoutMemo((int) $customer->getId()));
    }

    public function testAnOrderNotShippedNorInvoicedCountsByDefaultAndNotWhenTheSettingIsZero(): void
    {
        $customer = $this->customer();
        $this->orderOf($customer, '100');
        $invoiced = $this->orderOf($customer, '20');
        $invoiced->setInvoiceRef('2026-000001')->save($this->getPropelConnection());
        $this->orderOf($customer, '3', ['statusCode' => OrderStatus::CODE_SENT]);

        self::assertSame('123.000000', $this->calculator()->outstandingWithoutMemo((int) $customer->getId()));

        ConfigQuery::write(OutstandingCalculator::CONFIG_INCLUDES_UNSHIPPED, '0');

        self::assertSame('23.000000', $this->calculator()->outstandingWithoutMemo((int) $customer->getId()), 'Only the invoiced order and the shipped one count when the setting is 0.');
    }

    public function testTheSettingOfTheShopDefaultsToCountingEverything(): void
    {
        self::assertTrue($this->calculator()->includesUnshippedOrders());

        ConfigQuery::write(OutstandingCalculator::CONFIG_INCLUDES_UNSHIPPED, '0');
        self::assertFalse($this->calculator()->includesUnshippedOrders());

        ConfigQuery::write(OutstandingCalculator::CONFIG_INCLUDES_UNSHIPPED, '1');
        self::assertTrue($this->calculator()->includesUnshippedOrders());
    }

    public function testTheOutstandingIsRememberedForTheRequestUntilItIsForgotten(): void
    {
        $customer = $this->customer();
        $calculator = $this->calculator();
        $this->orderOf($customer, '10');

        self::assertSame('10.000000', $calculator->outstandingOf($customer));

        $this->orderOf($customer, '5');

        self::assertSame('10.000000', $calculator->outstandingOf($customer), 'Remembered for the request.');
        self::assertSame('15.000000', $calculator->outstandingWithoutMemo((int) $customer->getId()), 'The check under lock reads the database.');

        $calculator->forget((int) $customer->getId());

        self::assertSame('15.000000', $calculator->outstandingOf($customer));
    }

    public function testTheAgeingPutsEachBalanceInTheBracketOfItsDueDate(): void
    {
        $customer = $this->customer();
        $today = new \DateTimeImmutable('2026-06-30');

        $this->dueOn($this->orderOf($customer, '1'), null);
        $this->dueOn($this->orderOf($customer, '2'), '2026-06-30');
        $this->dueOn($this->orderOf($customer, '4'), '2026-06-29');
        $this->dueOn($this->orderOf($customer, '8'), '2026-05-31');
        $this->dueOn($this->orderOf($customer, '16'), '2026-05-30');
        $this->dueOn($this->orderOf($customer, '32'), '2026-04-01');
        $this->dueOn($this->orderOf($customer, '64'), '2026-03-31');
        $this->dueOn($this->orderOf($customer, '128'), '2025-01-01');

        $ageing = $this->calculator()->ageingOf((int) $customer->getId(), $today);

        self::assertSame('3.000000', $ageing->notDue, 'No due date yet, and due today.');
        self::assertSame('12.000000', $ageing->from1To30Days, 'One day and thirty days late.');
        self::assertSame('16.000000', $ageing->from31To60Days);
        self::assertSame('32.000000', $ageing->from61To90Days);
        self::assertSame('192.000000', $ageing->over90Days, '91 days and more than a year late.');
        self::assertSame(
            $this->calculator()->outstandingWithoutMemo((int) $customer->getId()),
            CreditAmount::normalize((string) array_sum([
                (float) $ageing->notDue, (float) $ageing->from1To30Days, (float) $ageing->from31To60Days, (float) $ageing->from61To90Days, (float) $ageing->over90Days,
            ])),
            'The brackets add up to the outstanding.',
        );
    }

    private function dueOn(Order $order, ?string $date): void
    {
        $order->setDueDate($date)->save($this->getPropelConnection());
    }

    private function settle(int $orderId, string $amount, bool $cancelled = false): void
    {
        $settlement = (new OrderSettlement())
            ->setOrderId($orderId)
            ->setAmount($amount)
            ->setCurrencyId((int) OrderQuery::create()->findPk($orderId)->getCurrencyId())
            ->setPaidAt(new \DateTimeImmutable('2026-06-01'))
            ->setMethod('transfer')
            ->setAdminId(1)
            ->setAdminLogin('admin');

        if ($cancelled) {
            $settlement->setCancelledAt(new \DateTimeImmutable())->setCancelledByAdminId(1)->setCancelReason('entered twice');
        }

        $settlement->save($this->getPropelConnection());
    }
}
