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

namespace Thelia\Tests\Integration\Domain\Purchasing;

use Thelia\Domain\Purchasing\Replenishment\LateSupplierOrderCounter;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderService;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\SupplierOrder;
use Thelia\Model\SupplierOrderLineQuery;
use Thelia\Test\IntegrationTestCase;

/**
 * An order is late when a line still expected has passed its date, the confirmed one else the
 * planned one: the rule of the "late" filter of the list and of the API, not the date of the order.
 */
final class LateSupplierOrderCounterTest extends IntegrationTestCase
{
    use PurchasingFixtures;

    private \DateTimeImmutable $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->today = new \DateTimeImmutable('today');
    }

    public function testAnOrderIsLateOnItsLinesNotOnItsOwnDate(): void
    {
        $factory = $this->createFixtureFactory();
        [$first, $second] = $this->saleElements($factory, 2);
        $counter = $this->getService(LateSupplierOrderCounter::class);
        $before = $counter->count($this->today);

        // The date of the order is past, its lines are up to date: not late.
        $upToDate = $this->sentOrder([[$first, '+3 days']]);
        $upToDate->setExpectedOn($this->today->modify('-5 days'))->save($this->getPropelConnection());
        self::assertSame($before, $counter->count($this->today), 'order date past, lines up to date');

        // One line late out of two: late.
        $this->sentOrder([[$first, '+3 days'], [$second, '-1 day']]);
        self::assertSame($before + 1, $counter->count($this->today), 'one late line out of two');

        // A line confirmed later than its planned date: not late.
        $confirmed = $this->sentOrder([[$first, '-2 days']]);
        SupplierOrderLineQuery::create()->filterBySupplierOrderId($confirmed->getId())->update(['ConfirmedOn' => $this->today->modify('+4 days')]);
        self::assertSame($before + 1, $counter->count($this->today), 'confirmed later than the planned date');

        // A line planned in time but confirmed late: late.
        $confirmedLate = $this->sentOrder([[$first, '+4 days']]);
        SupplierOrderLineQuery::create()->filterBySupplierOrderId($confirmedLate->getId())->update(['ConfirmedOn' => $this->today->modify('-1 day')]);
        self::assertSame($before + 2, $counter->count($this->today), 'confirmed on a past date');

        // A line past its date but totally received: not late.
        $received = $this->sentOrder([[$first, '-3 days']]);
        SupplierOrderLineQuery::create()->filterBySupplierOrderId($received->getId())->update(['ReceivedQuantity' => 1.0]);
        self::assertSame($before + 2, $counter->count($this->today), 'totally received line');

        // Due today is not late yet.
        $this->sentOrder([[$first, '+0 days']]);
        self::assertSame($before + 2, $counter->count($this->today), 'expected today');
    }

    public function testADraftWithAPastDateIsNotLate(): void
    {
        $factory = $this->createFixtureFactory();
        [$item] = $this->saleElements($factory);
        $counter = $this->getService(LateSupplierOrderCounter::class);
        $before = $counter->count($this->today);

        $service = $this->getService(SupplierOrderService::class);
        $draft = $service->createDraft($this->supplier()->getId());
        $service->addLine($draft->getId(), $item->getId(), 1.0, 'en_US');
        SupplierOrderLineQuery::create()->filterBySupplierOrderId($draft->getId())->update(['ExpectedOn' => $this->today->modify('-3 days')]);

        self::assertSame($before, $counter->count($this->today));
    }

    /**
     * @param list<array{0: ProductSaleElements, 1: string}> $lines the article and the planned date of each line, one quantity of one
     */
    private function sentOrder(array $lines): SupplierOrder
    {
        $service = $this->getService(SupplierOrderService::class);
        $order = $service->createDraft($this->supplier()->getId());

        foreach ($lines as [$item]) {
            $service->addLine($order->getId(), $item->getId(), 1.0, 'en_US');
        }

        $service->markSent($order->getId(), $this->today->modify('-10 days'));

        foreach (SupplierOrderLineQuery::create()->filterBySupplierOrderId($order->getId())->orderById()->find() as $index => $line) {
            $line->setExpectedOn($this->today->modify($lines[$index][1]))->save($this->getPropelConnection());
        }

        return $order;
    }
}
