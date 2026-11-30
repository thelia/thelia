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
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Credit\Event\SettlementEvent;
use Thelia\Domain\Credit\Exception\InvalidSettlementException;
use Thelia\Domain\Credit\Service\SettlementService;
use Thelia\Model\Order;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderSettlementQuery;
use Thelia\Model\OrderStatus;
use Thelia\Model\OrderStatusQuery;

final class SettlementServiceTest extends CreditTestCase
{
    /** @var array<string, SettlementEvent> */
    private array $heard = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->heard = [];

        foreach ([TheliaEvents::CREDIT_SETTLEMENT_RECORD, TheliaEvents::CREDIT_SETTLEMENT_CANCEL] as $name) {
            $this->dispatcher->addListener($name, function (SettlementEvent $event) use ($name): void {
                $this->heard[$name] = $event;
            });
        }
    }

    public function testAPartialSettlementIsKeptWithEverythingItWasGiven(): void
    {
        $customer = $this->customer();
        $order = $this->orderOf($customer, '800');
        $admin = $this->fixtures->admin(['login' => 'accountant']);

        $settlement = $this->service()->record($order, '300', new \DateTimeImmutable('2026-06-10 18:00:00'), ' Bank transfer ', ' VIR-42 ', '<b>Received</b> on <script>x</script>the 10th', $admin);

        $stored = OrderSettlementQuery::create()->findPk($settlement->getId());
        self::assertSame($order->getId(), $stored->getOrderId());
        self::assertSame('300.000000', $stored->getAmount());
        self::assertSame($order->getCurrencyId(), $stored->getCurrencyId());
        self::assertSame('2026-06-10', $stored->getPaidAt('Y-m-d'));
        self::assertSame('Bank transfer', $stored->getMethod());
        self::assertSame('VIR-42', $stored->getReference());
        self::assertSame('Received on xthe 10th', $stored->getNote(), 'The tags are stripped when the note is written.');
        self::assertSame($admin->getId(), $stored->getAdminId());
        self::assertSame('accountant', $stored->getAdminLogin());
        self::assertNull($stored->getCancelledAt());

        self::assertSame('500.000000', $this->calculator()->balanceOfOrder((int) $order->getId()));
        self::assertSame('500.000000', $this->calculator()->outstandingWithoutMemo((int) $customer->getId()));
        self::assertSame($settlement->getId(), $this->heard[TheliaEvents::CREDIT_SETTLEMENT_RECORD]->getSettlement()->getId());
        self::assertSame(OrderStatus::CODE_NOT_PAID, $this->statusCodeOf($order), 'A balance left does not pay the order.');
    }

    public function testTheSettlementThatBringsTheBalanceToZeroPaysTheOrder(): void
    {
        $customer = $this->customer();
        $order = $this->orderOf($customer, '800');
        $admin = $this->fixtures->admin();

        $this->service()->record($order, '300', new \DateTimeImmutable('2026-06-10'), 'transfer', null, null, $admin);
        $this->service()->record($order, '500', new \DateTimeImmutable('2026-06-20'), 'transfer', null, null, $admin);

        self::assertSame(OrderStatus::CODE_PAID, $this->statusCodeOf($order));
        self::assertSame('0.000000', $this->calculator()->outstandingWithoutMemo((int) $customer->getId()));
    }

    public function testAnOrderNotInTheNotPaidStatusKeepsItsStatusWhenSettled(): void
    {
        $order = $this->orderOf($this->customer(), '100', ['statusCode' => OrderStatus::CODE_PROCESSING]);

        $this->service()->record($order, '100', new \DateTimeImmutable('2026-06-10'), 'transfer', null, null, $this->fixtures->admin());

        self::assertSame(OrderStatus::CODE_PROCESSING, $this->statusCodeOf($order));
    }

    public function testASettlementAboveTheBalanceIsRefusedAndWritesNothing(): void
    {
        $order = $this->orderOf($this->customer(), '100');
        $admin = $this->fixtures->admin();
        $this->service()->record($order, '60', new \DateTimeImmutable('2026-06-10'), 'transfer', null, null, $admin);

        try {
            $this->service()->record($order, '40.000001', new \DateTimeImmutable('2026-06-11'), 'transfer', null, null, $admin);
            self::fail('A settlement above the balance must be refused.');
        } catch (InvalidSettlementException $exception) {
            self::assertStringContainsString('exceeds', $exception->getMessage());
        }

        self::assertSame(1, OrderSettlementQuery::create()->filterByOrderId($order->getId())->count());
        self::assertSame('40.000000', $this->calculator()->balanceOfOrder((int) $order->getId()));
        self::assertSame(OrderStatus::CODE_NOT_PAID, $this->statusCodeOf($order));
    }

    #[DataProvider('notPositiveAmounts')]
    public function testAnAmountThatIsNotPositiveIsRefused(string $amount): void
    {
        $order = $this->orderOf($this->customer(), '100');

        $this->expectException(InvalidSettlementException::class);
        $this->service()->record($order, $amount, new \DateTimeImmutable('2026-06-10'), 'transfer', null, null, $this->fixtures->admin());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notPositiveAmounts(): iterable
    {
        yield 'zero' => ['0'];
        yield 'negative' => ['-5'];
        yield 'not a number' => ['ten'];
        yield 'empty' => [''];
    }

    public function testAMethodIsRequired(): void
    {
        $order = $this->orderOf($this->customer(), '100');

        $this->expectException(InvalidSettlementException::class);
        $this->service()->record($order, '10', new \DateTimeImmutable('2026-06-10'), '  ', null, null, $this->fixtures->admin());
    }

    public function testACancelledOrderCannotBeSettled(): void
    {
        $order = $this->orderOf($this->customer(), '100', ['statusCode' => OrderStatus::CODE_CANCELED]);

        $this->expectException(InvalidSettlementException::class);
        $this->service()->record($order, '10', new \DateTimeImmutable('2026-06-10'), 'transfer', null, null, $this->fixtures->admin());
    }

    public function testAnUnknownOrderIsRefused(): void
    {
        $this->expectException(InvalidSettlementException::class);
        $this->service()->record(2_000_000_000, '10', new \DateTimeImmutable('2026-06-10'), 'transfer', null, null, $this->fixtures->admin());
    }

    public function testACancellationIsTracedAndTheOrderOwesAgain(): void
    {
        $customer = $this->customer();
        $order = $this->orderOf($customer, '800');
        $recorder = $this->fixtures->admin(['login' => 'recorder']);
        $canceller = $this->fixtures->admin(['login' => 'canceller']);
        $settlement = $this->service()->record($order, '300', new \DateTimeImmutable('2026-06-10'), 'transfer', null, null, $recorder);

        $this->service()->cancel($settlement, 'Entered on the wrong order', $canceller);

        $stored = OrderSettlementQuery::create()->findPk($settlement->getId());
        self::assertNotNull($stored->getCancelledAt());
        self::assertSame($canceller->getId(), $stored->getCancelledByAdminId());
        self::assertSame('Entered on the wrong order', $stored->getCancelReason());
        self::assertSame('300.000000', $stored->getAmount(), 'A cancelled settlement is kept as it was.');
        self::assertSame('recorder', $stored->getAdminLogin());
        self::assertSame('800.000000', $this->calculator()->outstandingWithoutMemo((int) $customer->getId()));
        self::assertSame($settlement->getId(), $this->heard[TheliaEvents::CREDIT_SETTLEMENT_CANCEL]->getSettlement()->getId());
    }

    public function testCancellingTheSettlementThatPaidTheOrderLeavesItPaid(): void
    {
        $order = $this->orderOf($this->customer(), '100');
        $admin = $this->fixtures->admin();
        $settlement = $this->service()->record($order, '100', new \DateTimeImmutable('2026-06-10'), 'transfer', null, null, $admin);
        self::assertSame(OrderStatus::CODE_PAID, $this->statusCodeOf($order));

        $this->service()->cancel($settlement, 'Cheque bounced', $admin);

        self::assertSame(OrderStatus::CODE_PAID, $this->statusCodeOf($order), 'The status is the decision of the shop, not an effect of the cancellation.');
        self::assertSame('100.000000', $this->calculator()->balanceOfOrder((int) $order->getId()));
    }

    public function testASettlementIsCancelledOnce(): void
    {
        $order = $this->orderOf($this->customer(), '100');
        $admin = $this->fixtures->admin();
        $settlement = $this->service()->record($order, '10', new \DateTimeImmutable('2026-06-10'), 'transfer', null, null, $admin);
        $this->service()->cancel($settlement, 'Mistake', $admin);

        $this->expectException(InvalidSettlementException::class);
        $this->service()->cancel($settlement->getId(), 'Mistake again', $admin);
    }

    public function testACancellationNeedsItsReason(): void
    {
        $order = $this->orderOf($this->customer(), '100');
        $admin = $this->fixtures->admin();
        $settlement = $this->service()->record($order, '10', new \DateTimeImmutable('2026-06-10'), 'transfer', null, null, $admin);

        $this->expectException(InvalidSettlementException::class);
        $this->service()->cancel($settlement, ' <i></i> ', $admin);
    }

    public function testASettlementReadsTheBalanceInTheCurrencyOfTheOrder(): void
    {
        $customer = $this->customer();
        $order = $this->orderOf($customer, '1000', ['currencyRate' => 2.0]);

        $this->service()->record($order, '400', new \DateTimeImmutable('2026-06-10'), 'transfer', null, null, $this->fixtures->admin());

        self::assertSame('600.000000', $this->calculator()->balanceOfOrder((int) $order->getId()));
        self::assertSame('300.000000', $this->calculator()->outstandingWithoutMemo((int) $customer->getId()));
    }

    private function statusCodeOf(Order $order): string
    {
        return (string) OrderStatusQuery::create()->findPk(OrderQuery::create()->filterById($order->getId())->findOne()->getStatusId())->getCode();
    }

    private function service(): SettlementService
    {
        return new SettlementService($this->calculator(), $this->dispatcher);
    }
}
