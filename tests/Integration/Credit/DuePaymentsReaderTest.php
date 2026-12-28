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

use Thelia\Domain\Credit\DTO\AgeingBracket;
use Thelia\Domain\Credit\DTO\DuePaymentsFilter;
use Thelia\Domain\Credit\Service\CreditAmount;
use Thelia\Domain\Credit\Service\DuePaymentsReader;
use Thelia\Domain\Payment\Enum\OrderPaymentPartState;
use Thelia\Model\Order;
use Thelia\Model\OrderSettlement;
use Thelia\Model\OrderStatus;

final class DuePaymentsReaderTest extends CreditTestCase
{
    private const TODAY = '2026-06-30';

    public function testTheBalancesOfACustomerAddUpToTheirOutstanding(): void
    {
        $customer = $this->customer();
        $partly = $this->orderOf($customer, '800', ['currencyRate' => 2.0]);
        $this->orderOf($customer, '120.5', ['postage' => '10']);
        $settled = $this->orderOf($customer, '50');
        $this->settle($partly, '300');
        $this->settle($settled, '50');
        $this->orderOf($customer, '70', ['statusCode' => OrderStatus::CODE_CANCELED]);
        $this->orderOf($customer, '90', ['outstanding' => 0]);
        $this->orderOf($this->customer(), '999');

        $page = $this->page(new DuePaymentsFilter(customerId: (int) $customer->getId()));

        self::assertSame(2, $page->total, 'The settled order, the cancelled one, the unflagged one and the other customer are left out.');
        self::assertSame(
            $this->calculator()->outstandingWithoutMemo((int) $customer->getId()),
            $page->remainingTotal,
            'The sum of the selection is the outstanding of the customer.',
        );
        $sum = '0';
        foreach ($page->rows as $row) {
            $sum = CreditAmount::add($sum, $row->remaining);
        }
        self::assertSame($page->remainingTotal, $sum, 'The rows themselves add up to it.');

        $byRef = [];
        foreach ($page->rows as $row) {
            $byRef[$row->orderId] = $row;
        }
        self::assertSame('800.000000', $byRef[$partly->getId()]->total);
        self::assertSame('300.000000', $byRef[$partly->getId()]->settled);
        self::assertSame('500.000000', $byRef[$partly->getId()]->balance, 'The balance is in the currency of the order.');
        self::assertSame('250.000000', $byRef[$partly->getId()]->remaining, 'What it adds to the outstanding is in the default currency.');
    }

    public function testAnOrderPartlyPaidWithAGiftCardIsListedForWhatIsLeft(): void
    {
        $customer = $this->customer();
        $order = $this->orderOf($customer, '800');
        $this->paymentPart($order, '300', OrderPaymentPartState::SETTLED);
        $this->paymentPart($order, '500', OrderPaymentPartState::PENDING, isPrimary: true);

        $page = $this->page(new DuePaymentsFilter(customerId: (int) $customer->getId()));

        self::assertSame(['800.000000', '300.000000', '500.000000'], [$page->rows[0]->total, $page->rows[0]->settled, $page->rows[0]->balance]);
        self::assertSame($this->calculator()->outstandingWithoutMemo((int) $customer->getId()), $page->remainingTotal);
    }

    public function testARateWithoutAnExactBinaryValueConvertsAsTheOutstandingDoes(): void
    {
        $customer = $this->customer();
        $this->orderOf($customer, '1000', ['currencyRate' => 0.85]);

        $page = $this->page(new DuePaymentsFilter(customerId: (int) $customer->getId()));

        self::assertSame($this->calculator()->outstandingWithoutMemo((int) $customer->getId()), $page->remainingTotal);
        self::assertSame($page->remainingTotal, $page->rows[0]->remaining);
        self::assertSame('1176.470588', $page->rows[0]->remaining);
    }

    public function testTheOldestDueDateComesFirstAndAnOrderWithoutDueDateLast(): void
    {
        $customer = $this->customer();
        $none = $this->orderOf($customer, '10');
        $recent = $this->due($this->orderOf($customer, '20'), '2026-06-20');
        $old = $this->due($this->orderOf($customer, '30'), '2026-03-01');

        $ids = array_map(static fn ($row): int => $row->orderId, $this->page(new DuePaymentsFilter(customerId: (int) $customer->getId()))->rows);

        self::assertSame([(int) $old->getId(), (int) $recent->getId(), (int) $none->getId()], $ids);
    }

    public function testTheBracketFilterKeepsTheOrdersOfThatLateness(): void
    {
        $customer = $this->customer();
        $notDue = $this->due($this->orderOf($customer, '10'), '2026-07-15');
        $late = $this->due($this->orderOf($customer, '20'), '2026-06-10');
        $later = $this->due($this->orderOf($customer, '30'), '2026-04-20');
        $over = $this->due($this->orderOf($customer, '40'), '2025-12-01');

        $expected = [
            AgeingBracket::NotDue->value => $notDue,
            AgeingBracket::From1To30Days->value => $late,
            AgeingBracket::From61To90Days->value => $later,
            AgeingBracket::Over90Days->value => $over,
        ];
        foreach ($expected as $bracket => $order) {
            $page = $this->page(new DuePaymentsFilter(customerId: (int) $customer->getId(), bracket: AgeingBracket::from($bracket)));

            self::assertSame([(int) $order->getId()], array_map(static fn ($row): int => $row->orderId, $page->rows), $bracket);
        }
        self::assertSame([], $this->page(new DuePaymentsFilter(customerId: (int) $customer->getId(), bracket: AgeingBracket::From31To60Days))->rows);
    }

    public function testTheDaysOverdueAreCountedFromTheDueDate(): void
    {
        $customer = $this->customer();
        $this->due($this->orderOf($customer, '20'), '2026-06-10');

        $row = $this->page(new DuePaymentsFilter(customerId: (int) $customer->getId()))->rows[0];

        self::assertSame(20, $row->daysOverdue);
        self::assertSame('2026-06-10', $row->dueDate?->format('Y-m-d'));
    }

    public function testThePagesCutTheSelectionAndTheTotalCountsItAll(): void
    {
        $customer = $this->customer();
        foreach (range(1, 5) as $price) {
            $this->orderOf($customer, (string) $price);
        }
        $filter = new DuePaymentsFilter(customerId: (int) $customer->getId());

        $second = $this->page($filter, 2, 2);

        self::assertSame(5, $second->total);
        self::assertSame(3, $second->lastPage);
        self::assertSame(2, $second->page);
        self::assertCount(2, $second->rows);
        self::assertSame('15.000000', $second->remainingTotal, 'The sum covers every page.');
        self::assertCount(1, $this->page($filter, 99, 2)->rows, 'A page past the end falls on the last one.');
        self::assertCount(5, iterator_to_array($this->reader()->each($filter, new \DateTimeImmutable(self::TODAY)), false));
    }

    public function testTheCustomerFilterLeavesTheOtherCustomersOut(): void
    {
        $first = $this->customer();
        $second = $this->customer();
        $this->orderOf($first, '10');
        $kept = $this->orderOf($second, '20');

        $ids = array_map(static fn ($row): int => $row->orderId, $this->page(new DuePaymentsFilter(customerId: (int) $second->getId()))->rows);

        self::assertSame([(int) $kept->getId()], $ids);
    }

    private function page(DuePaymentsFilter $filter, int $page = 1, int $perPage = 25): \Thelia\Domain\Credit\DTO\DuePaymentsPage
    {
        return $this->reader()->page($filter, $page, $perPage, new \DateTimeImmutable(self::TODAY));
    }

    private function reader(): DuePaymentsReader
    {
        return new DuePaymentsReader($this->calculator());
    }

    private function due(Order $order, string $date): Order
    {
        $order->setDueDate(new \DateTimeImmutable($date))->save($this->getPropelConnection());

        return $order;
    }

    private function settle(Order $order, string $amount): void
    {
        (new OrderSettlement())
            ->setOrderId((int) $order->getId())
            ->setAmount($amount)
            ->setCurrencyId((int) $order->getCurrencyId())
            ->setPaidAt(new \DateTimeImmutable('2026-06-01'))
            ->setMethod('transfer')
            ->setAdminId(1)
            ->setAdminLogin('admin')
            ->save($this->getPropelConnection());
    }
}
