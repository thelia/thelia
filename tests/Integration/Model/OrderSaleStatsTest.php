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

namespace Thelia\Tests\Integration\Model;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Thelia\Core\Event\Order\OrderEditEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Order\DTO\OrderEdit;
use Thelia\Domain\Order\Statistics\SaleTotalsCache;
use Thelia\Model\Order;
use Thelia\Model\OrderProductTax;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderStatus;
use Thelia\Model\OrderStatusQuery;
use Thelia\Test\ActionIntegrationTestCase;
use Thelia\Test\Trait\RecordsSqlQueries;

/**
 * {@see OrderQuery::getSaleStats()} adds up the paid orders invoiced between two days, the six
 * periods of the dashboard of the back office included: today, yesterday, this month, last
 * month, this year and last year. A month the clock has left is read once and kept, until an
 * order invoiced in it is saved again.
 *
 * The shop is stopped on 15 June 2011 at noon, a year no other test invoices an order in.
 */
final class OrderSaleStatsTest extends ActionIntegrationTestCase
{
    use RecordsSqlQueries;

    private const NOW = '2011-06-15 12:00:00';

    private ?ClockInterface $clockOfTheShop = null;

    private Order $paidInMay;

    private Order $paidInJune;

    protected function setUp(): void
    {
        parent::setUp();

        $this->clockOfTheShop = Clock::get();
        Clock::set(new MockClock(self::NOW));

        // Today: 2 × 10, taxed 2.00 and 0.50 a unit; postage 5.00 of which 0.83 of tax.
        $today = $this->paidOrderInvoicedOn('2011-06-15 10:00:00', postage: '5.00', postageTax: '0.83');
        $this->line($today, quantity: 2, price: '10', taxes: ['2.00', '0.50']);

        // Yesterday: 1 × 30 sold in promotion at 24, taxed 4.80 in promotion; discount 3.00.
        $yesterday = $this->paidOrderInvoicedOn('2011-06-14 18:30:00', discount: '3.00');
        $this->line($yesterday, quantity: 1, price: '30', promoPrice: '24', taxes: [['6.00', '4.80']]);

        // Earlier this month: 3 × 5, taxed 1.00 a unit; postage 4.20 of which 0.70 of tax.
        $this->paidInJune = $this->paidOrderInvoicedOn('2011-06-02 09:00:00', postage: '4.20', postageTax: '0.70');
        $this->line($this->paidInJune, quantity: 3, price: '5', taxes: ['1.00']);

        // Not paid: never counted.
        $notPaid = $this->orderInvoicedOn('2011-06-10 09:00:00', OrderStatus::CODE_NOT_PAID);
        $this->line($notPaid, quantity: 10, price: '100', taxes: ['20.00']);

        // Last month, on its last and on its first second.
        $this->paidInMay = $this->paidOrderInvoicedOn('2011-05-31 23:59:59');
        $this->line($this->paidInMay, quantity: 1, price: '50', taxes: ['10.00']);
        $firstOfMay = $this->paidOrderInvoicedOn('2011-05-01 00:00:00', postage: '2.40', postageTax: '0.40');
        $this->line($firstOfMay, quantity: 2, price: '7.5');

        // Earlier this year: 4 × 2.50, taxed 0.50 a unit; discount 1.00.
        $january = $this->paidOrderInvoicedOn('2011-01-15 15:00:00', discount: '1.00');
        $this->line($january, quantity: 4, price: '2.5', taxes: ['0.50']);

        // Last year, on its last second and in March.
        $newYearsEve = $this->paidOrderInvoicedOn('2010-12-31 23:59:59', postage: '6.00', postageTax: '1.00');
        $this->line($newYearsEve, quantity: 1, price: '100', taxes: ['20.00']);
        $march = $this->paidOrderInvoicedOn('2010-03-03 11:00:00');
        $this->line($march, quantity: 1, price: '40', taxes: ['8.00']);

        // The year after: outside every period.
        $later = $this->paidOrderInvoicedOn('2012-01-01 00:00:00');
        $this->line($later, quantity: 1, price: '1000', taxes: ['200.00']);

        $this->forgetWhatWasReadInThisRequest();
    }

    protected function tearDown(): void
    {
        if (null !== $this->clockOfTheShop) {
            Clock::set($this->clockOfTheShop);
        }

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, string, float, float, float, float}>
     */
    public static function periodsOfTheDashboard(): iterable
    {
        // first day, last day, taxed with postage, taxed without, untaxed with postage, untaxed without
        yield 'today' => ['2011-06-15', '2011-06-15', 30.00, 25.00, 24.17, 20.00];
        yield 'yesterday' => ['2011-06-14', '2011-06-14', 25.80, 25.80, 21.00, 21.00];
        yield 'this month' => ['2011-06-01', '2011-06-30', 78.00, 68.80, 63.67, 56.00];
        yield 'last month' => ['2011-05-01', '2011-05-31', 77.40, 75.00, 67.00, 65.00];
        yield 'this year' => ['2011-01-01', '2011-12-31', 166.40, 154.80, 139.67, 130.00];
        yield 'last year' => ['2010-01-01', '2010-12-31', 174.00, 168.00, 145.00, 140.00];
        yield 'from mid-May to mid-June' => ['2011-05-15', '2011-06-14', 108.00, 103.80, 89.50, 86.00];
    }

    #[DataProvider('periodsOfTheDashboard')]
    public function testAPeriodAddsUpThePaidOrdersInvoicedOnItsDays(
        string $firstDay,
        string $lastDay,
        float $taxedWithPostage,
        float $taxedWithoutPostage,
        float $untaxedWithPostage,
        float $untaxedWithoutPostage,
    ): void {
        $amounts = $this->amountsBetween($firstDay, $lastDay);

        self::assertEqualsWithDelta(
            [$taxedWithPostage, $taxedWithoutPostage, $untaxedWithPostage, $untaxedWithoutPostage],
            $amounts,
            0.000001,
        );
    }

    #[DataProvider('periodsOfTheDashboard')]
    public function testAPeriodReadAgainInAnotherRequestGivesTheSameAmounts(
        string $firstDay,
        string $lastDay,
        float $taxedWithPostage,
        float $taxedWithoutPostage,
        float $untaxedWithPostage,
        float $untaxedWithoutPostage,
    ): void {
        $this->amountsBetween($firstDay, $lastDay);
        $this->forgetWhatWasReadInThisRequest();

        self::assertEqualsWithDelta(
            [$taxedWithPostage, $taxedWithoutPostage, $untaxedWithPostage, $untaxedWithoutPostage],
            $this->amountsBetween($firstDay, $lastDay),
            0.000001,
        );
    }

    public function testAMonthTheClockHasLeftIsNotReadAgain(): void
    {
        $this->amountsBetween('2011-01-01', '2011-05-31');
        $this->forgetWhatWasReadInThisRequest();

        $statements = $this->recordSqlQueries(fn (): array => $this->amountsBetween('2011-01-01', '2011-05-31'));

        self::assertSame([], $this->saleSums($statements), 'January to May has nothing left to read once each month is kept.');
    }

    public function testTheCurrentMonthIsReadOnceARequestAndAgainInTheNext(): void
    {
        $statements = $this->recordSqlQueries(static function (): void {
            OrderQuery::getSaleStats(new \DateTime('2011-06-01'), new \DateTime('2011-06-30'), true);
            OrderQuery::getSaleStats(new \DateTime('2011-06-01'), new \DateTime('2011-06-30'), false);
        });
        self::assertCount(1, $this->saleSums($statements), 'With and without postage, a period is summed once.');

        // A line written straight in the table, which no hook of the models sees.
        $this->getPropelConnection()->exec('UPDATE `order` SET `discount` = 5 WHERE `id` = '.(int) $this->paidInJune->getId());
        $this->forgetWhatWasReadInThisRequest();

        self::assertEqualsWithDelta(73.00, OrderQuery::getSaleStats(new \DateTime('2011-06-01'), new \DateTime('2011-06-30'), true), 0.000001);
    }

    public function testAnOrderOfAMonthTheClockHasLeftCountsAsSoonAsItIsSaved(): void
    {
        self::assertEqualsWithDelta(77.40, OrderQuery::getSaleStats(new \DateTime('2011-05-01'), new \DateTime('2011-05-31'), true), 0.000001);

        $this->paidInMay
            ->setStatusId((int) OrderStatusQuery::create()->findOneByCode(OrderStatus::CODE_CANCELED)?->getId())
            ->save($this->getPropelConnection());
        $this->forgetWhatWasReadInThisRequest();

        self::assertEqualsWithDelta(17.40, OrderQuery::getSaleStats(new \DateTime('2011-05-01'), new \DateTime('2011-05-31'), true), 0.000001);
    }

    public function testAnOrderMovedToAnotherMonthLeavesBothMonthsRight(): void
    {
        $this->amountsBetween('2011-01-01', '2011-05-31');

        $this->paidInMay->setInvoiceDate('2011-01-20 10:00:00')->save($this->getPropelConnection());
        $this->forgetWhatWasReadInThisRequest();

        self::assertEqualsWithDelta(17.40, OrderQuery::getSaleStats(new \DateTime('2011-05-01'), new \DateTime('2011-05-31'), true), 0.000001);
        self::assertEqualsWithDelta(71.00, OrderQuery::getSaleStats(new \DateTime('2011-01-01'), new \DateTime('2011-01-31'), true), 0.000001);
    }

    public function testAnEditOfTheLinesOfAnOrderOfAMonthTheClockHasLeftCountsAtOnce(): void
    {
        $this->amountsBetween('2011-05-01', '2011-05-31');

        // The editor writes the lines by queries, which no hook of the order sees, then announces the edit.
        $this->getPropelConnection()->exec('UPDATE `order_product` SET `quantity` = 2 WHERE `order_id` = '.(int) $this->paidInMay->getId());
        $this->dispatch(new OrderEditEvent($this->paidInMay, new OrderEdit(quantities: [1 => 2.0])), TheliaEvents::ORDER_AFTER_EDIT);
        $this->forgetWhatWasReadInThisRequest();

        self::assertEqualsWithDelta(137.40, OrderQuery::getSaleStats(new \DateTime('2011-05-01'), new \DateTime('2011-05-31'), true), 0.000001);
    }

    public function testAnEditOfTheLinesOfAnOrderOfTheCurrentMonthCountsInTheSameRequest(): void
    {
        self::assertEqualsWithDelta(78.00, OrderQuery::getSaleStats(new \DateTime('2011-06-01'), new \DateTime('2011-06-30'), true), 0.000001);

        // 3 × 5 taxed 1.00 a unit becomes 6 × 5: the order itself is not saved again.
        $this->getPropelConnection()->exec('UPDATE `order_product` SET `quantity` = 6 WHERE `order_id` = '.(int) $this->paidInJune->getId());
        $this->dispatch(new OrderEditEvent($this->paidInJune, new OrderEdit(quantities: [1 => 6.0])), TheliaEvents::ORDER_AFTER_EDIT);

        self::assertEqualsWithDelta(96.00, OrderQuery::getSaleStats(new \DateTime('2011-06-01'), new \DateTime('2011-06-30'), true), 0.000001);
    }

    public function testADeletedOrderOfAMonthTheClockHasLeftNoLongerCounts(): void
    {
        $this->amountsBetween('2011-05-01', '2011-05-31');

        $this->paidInMay->delete($this->getPropelConnection());
        $this->forgetWhatWasReadInThisRequest();

        self::assertEqualsWithDelta(17.40, OrderQuery::getSaleStats(new \DateTime('2011-05-01'), new \DateTime('2011-05-31'), true), 0.000001);
    }

    /**
     * @return array{float, float, float, float}
     */
    private function amountsBetween(string $firstDay, string $lastDay): array
    {
        $first = new \DateTime($firstDay);
        $last = new \DateTime($lastDay);

        return [
            (float) OrderQuery::getSaleStats($first, $last, true, true),
            (float) OrderQuery::getSaleStats($first, $last, false, true),
            (float) OrderQuery::getSaleStats($first, $last, true, false),
            (float) OrderQuery::getSaleStats($first, $last, false, false),
        ];
    }

    /**
     * @param list<string> $statements
     *
     * @return list<string>
     */
    private function saleSums(array $statements): array
    {
        return array_values(array_filter(
            $statements,
            static fn (string $statement): bool => str_contains($statement, 'SUM(') && str_contains($statement, 'order_product'),
        ));
    }

    /**
     * What a new request would see: nothing of the amounts this one already read.
     */
    private function forgetWhatWasReadInThisRequest(): void
    {
        if (class_exists(SaleTotalsCache::class)) {
            $this->getService(SaleTotalsCache::class)->reset();
        }
    }

    private function paidOrderInvoicedOn(string $invoiceDate, string $discount = '0', string $postage = '0', string $postageTax = '0'): Order
    {
        return $this->orderInvoicedOn($invoiceDate, OrderStatus::CODE_PAID, $discount, $postage, $postageTax);
    }

    private function orderInvoicedOn(string $invoiceDate, string $statusCode, string $discount = '0', string $postage = '0', string $postageTax = '0'): Order
    {
        $order = $this->factory->order(null, ['statusCode' => $statusCode, 'postage' => $postage, 'postageTax' => $postageTax]);
        $order->setInvoiceDate($invoiceDate)->setDiscount($discount)->save($this->getPropelConnection());

        return $order;
    }

    /**
     * @param list<string|array{string, string}> $taxes a tax a unit, or its amount and its amount in promotion
     */
    private function line(Order $order, float $quantity, string $price, ?string $promoPrice = null, array $taxes = []): void
    {
        $line = $this->factory->orderProduct($order, [
            'quantity' => $quantity,
            'price' => $price,
            'promoPrice' => $promoPrice ?? $price,
        ]);

        if (null !== $promoPrice) {
            $line->setWasInPromo(1)->save($this->getPropelConnection());
        }

        foreach ($taxes as $tax) {
            [$amount, $promoAmount] = \is_array($tax) ? $tax : [$tax, $tax];

            (new OrderProductTax())
                ->setOrderProductId((int) $line->getId())
                ->setTitle('VAT')
                ->setAmount($amount)
                ->setPromoAmount($promoAmount)
                ->save($this->getPropelConnection());
        }
    }
}
