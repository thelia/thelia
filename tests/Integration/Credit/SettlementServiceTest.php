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
use Propel\Runtime\Propel;
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Credit\Event\SettlementEvent;
use Thelia\Domain\Credit\Exception\InvalidSettlementException;
use Thelia\Domain\Credit\Service\SettlementService;
use Thelia\Domain\Order\Exception\OrderStatusTransitionRefusedException;
use Thelia\Domain\Payment\Enum\OrderPaymentPartState;
use Thelia\Model\Currency;
use Thelia\Model\CurrencyQuery;
use Thelia\Model\Map\OrderTableMap;
use Thelia\Model\Order;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderSettlement;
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

    #[DataProvider('amountsAndCurrencies')]
    public function testAnAmountMorePreciseThanTheCurrencyIsRefused(string $currencyCode, string $refused, string $accepted): void
    {
        $order = $this->orderOf($this->customer(), '800');
        $order->setCurrencyId($this->currencyId($currencyCode))->save($this->getPropelConnection());
        $admin = $this->fixtures->admin();
        $settlement = $this->service()->record($order, $accepted, new \DateTimeImmutable('2026-06-10'), 'transfer', null, null, $admin);

        foreach ([
            fn (): OrderSettlement => $this->service()->record($order, $refused, new \DateTimeImmutable('2026-06-10'), 'transfer', null, null, $admin),
            fn (): OrderSettlement => $this->service()->replace($settlement, 'typo', $refused, new \DateTimeImmutable('2026-06-10'), 'transfer', null, null, $admin),
        ] as $write) {
            try {
                $write();
                self::fail('An amount no one can pay is refused.');
            } catch (InvalidSettlementException $refusal) {
                self::assertStringContainsString('more precise than', $refusal->getMessage());
            }
        }

        self::assertSame(1, OrderSettlementQuery::create()->filterByOrderId($order->getId())->filterByCancelledAt(null)->count());
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function amountsAndCurrencies(): iterable
    {
        yield 'two decimals' => ['EUR', '10.555', '10.55'];
        yield 'none' => ['JPY', '10.5', '10'];
        yield 'three' => ['KWD', '10.5555', '10.555'];
    }

    #[DataProvider('balancesWithAFractionOfACent')]
    public function testABalanceHoldingAFractionOfACentIsSettledByTheAmountTheScreenShows(string $settledBefore, string $amount): void
    {
        $order = $this->orderOf($this->customer(), '3705.90');
        $this->oldSettlementOf($order, $settledBefore);

        $this->service()->record($order, $amount, new \DateTimeImmutable('2026-06-10'), 'transfer', null, null, $this->fixtures->admin());

        self::assertSame('0.000000', $this->calculator()->balanceOfOrder((int) $order->getId()));
        self::assertSame(OrderStatus::CODE_PAID, $this->statusCodeOf($order));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function balancesWithAFractionOfACent(): iterable
    {
        yield 'rounded up' => ['10.555', '3695.35'];
        yield 'rounded down' => ['10.556', '3695.34'];
        yield 'exact, as the field of the form holds it' => ['10.555', '3695.345'];
    }

    public function testACentMoreThanARoundedBalanceIsStillRefused(): void
    {
        $order = $this->orderOf($this->customer(), '3705.90');
        $this->oldSettlementOf($order, '10.555');

        $this->expectException(InvalidSettlementException::class);
        $this->service()->record($order, '3695.36', new \DateTimeImmutable('2026-06-10'), 'transfer', null, null, $this->fixtures->admin());
    }

    /**
     * Written before the service refused such an amount.
     */
    private function oldSettlementOf(Order $order, string $amount): void
    {
        (new OrderSettlement())
            ->setOrderId((int) $order->getId())
            ->setCurrencyId((int) $order->getCurrencyId())
            ->setAmount($amount)
            ->setPaidAt('2026-06-01')
            ->setMethod('transfer')
            ->setAdminId((int) $this->fixtures->admin()->getId())
            ->setAdminLogin('accountant')
            ->save($this->getPropelConnection());
    }

    private function currencyId(string $code): int
    {
        $currency = CurrencyQuery::create()->findOneByCode($code);

        if (null === $currency) {
            $currency = (new Currency())->setCode($code)->setRate(1.0)->setVisible(1);
            $currency->save($this->getPropelConnection());
        }

        return (int) $currency->getId();
    }

    public function testAGiftCardNeverTakenIsLeftToSettleAndTheSettlementThatPaysItPaysTheOrder(): void
    {
        $order = $this->orderOf($this->customer(), '800');
        $this->paymentPart($order, '300', OrderPaymentPartState::PENDING);
        $this->paymentPart($order, '500', OrderPaymentPartState::PENDING, isPrimary: true);
        $admin = $this->fixtures->admin();

        $this->service()->record($order, '500', new \DateTimeImmutable('2026-06-10'), 'transfer', null, null, $admin);

        self::assertSame(OrderStatus::CODE_NOT_PAID, $this->statusCodeOf($order));
        self::assertSame('300.000000', $this->calculator()->balanceOfOrder((int) $order->getId()));

        $this->service()->record($order, '300', new \DateTimeImmutable('2026-06-20'), 'transfer', null, null, $admin);

        self::assertSame(OrderStatus::CODE_PAID, $this->statusCodeOf($order));
    }

    public function testAnOrderWhoseGiftCardWasNeverTakenIsNotMarkedPaidWhileABalanceIsLeft(): void
    {
        $order = $this->orderOf($this->customer(), '800');
        $this->paymentPart($order, '300', OrderPaymentPartState::PENDING);
        $this->paymentPart($order, '500', OrderPaymentPartState::PENDING, isPrimary: true);
        $this->service()->record($order, '500', new \DateTimeImmutable('2026-06-10'), 'transfer', null, null, $this->fixtures->admin());

        $this->expectException(OrderStatusTransitionRefusedException::class);
        $this->dispatcher->dispatch((new OrderEvent($order))->setStatus((int) OrderStatusQuery::getPaidStatus()->getId()), TheliaEvents::ORDER_UPDATE_STATUS);
    }

    /**
     * With the instance pool of a request, the order the request loaded first is not the one the
     * settlement decides on.
     */
    public function testTheStatusIsReadFromTheDatabaseAndNotFromTheOrderTheRequestLoaded(): void
    {
        Propel::enableInstancePooling();
        $order = $this->orderOf($this->customer(), '100', ['statusCode' => OrderStatus::CODE_PROCESSING]);
        $loaded = OrderQuery::create()->findPk($order->getId());
        OrderQuery::create()->filterById($order->getId())->update(['StatusId' => OrderStatusQuery::getNotPaidStatus()->getId()], $this->getPropelConnection());
        self::assertSame(OrderStatus::CODE_PROCESSING, $loaded?->getOrderStatus()->getCode());

        $this->service()->record((int) $order->getId(), '100', new \DateTimeImmutable('2026-06-10'), 'transfer', null, null, $this->fixtures->admin());

        OrderTableMap::clearInstancePool();
        self::assertSame(OrderStatus::CODE_PAID, $this->statusCodeOf($order));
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

    public function testAReplacementCancelsTheOriginalLinksToItAndTheOutstandingFollowsTheNewAmount(): void
    {
        $customer = $this->customer();
        $order = $this->orderOf($customer, '800');
        $recorder = $this->fixtures->admin(['login' => 'recorder']);
        $editor = $this->fixtures->admin(['login' => 'editor']);
        $original = $this->service()->record($order, '300', new \DateTimeImmutable('2026-06-10'), 'transfer', 'VIR-1', null, $recorder);

        $replacement = $this->service()->replace($original, 'Typed 300 instead of 350', '350', new \DateTimeImmutable('2026-06-11'), ' Cheque ', ' CHQ-2 ', '<b>corrected</b>', $editor);

        $old = OrderSettlementQuery::create()->findPk($original->getId());
        self::assertSame('300.000000', $old->getAmount(), 'The old value stays on the cancelled line.');
        self::assertNotNull($old->getCancelledAt());
        self::assertSame($editor->getId(), $old->getCancelledByAdminId());
        self::assertSame('Typed 300 instead of 350', $old->getCancelReason());
        self::assertNull($old->getReplacesSettlementId());

        $new = OrderSettlementQuery::create()->findPk($replacement->getId());
        self::assertSame($original->getId(), $new->getReplacesSettlementId(), 'The new settlement is linked to the one it replaces.');
        self::assertSame('350.000000', $new->getAmount());
        self::assertSame('2026-06-11', $new->getPaidAt('Y-m-d'));
        self::assertSame('Cheque', $new->getMethod());
        self::assertSame('CHQ-2', $new->getReference());
        self::assertSame('corrected', $new->getNote());
        self::assertSame('editor', $new->getAdminLogin());
        self::assertNull($new->getCancelledAt());
        self::assertSame($order->getId(), $new->getOrderId());

        self::assertSame(2, OrderSettlementQuery::create()->filterByOrderId($order->getId())->count(), 'Nothing is deleted.');
        self::assertSame('450.000000', $this->calculator()->balanceOfOrder((int) $order->getId()));
        self::assertSame('450.000000', $this->calculator()->outstandingWithoutMemo((int) $customer->getId()));
        self::assertSame($original->getId(), $this->heard[TheliaEvents::CREDIT_SETTLEMENT_CANCEL]->getSettlement()->getId());
        self::assertSame($replacement->getId(), $this->heard[TheliaEvents::CREDIT_SETTLEMENT_RECORD]->getSettlement()->getId());
    }

    public function testAReplacementMayTakeTheWholeBalanceThatTheOriginalHeld(): void
    {
        $order = $this->orderOf($this->customer(), '800');
        $admin = $this->fixtures->admin();
        $original = $this->service()->record($order, '300', new \DateTimeImmutable('2026-06-10'), 'transfer', null, null, $admin);

        $this->service()->replace($original, 'Whole amount received', '800', new \DateTimeImmutable('2026-06-11'), 'transfer', null, null, $admin);

        self::assertSame('0.000000', $this->calculator()->balanceOfOrder((int) $order->getId()));
        self::assertSame(OrderStatus::CODE_PAID, $this->statusCodeOf($order), 'A replacement that brings the balance to zero pays the order, as an entry does.');
    }

    public function testAReplacementAboveTheBalanceIsRefusedAndTheOriginalStaysAsItWas(): void
    {
        $customer = $this->customer();
        $order = $this->orderOf($customer, '800');
        $admin = $this->fixtures->admin();
        $original = $this->service()->record($order, '300', new \DateTimeImmutable('2026-06-10'), 'transfer', null, null, $admin);

        try {
            $this->service()->replace($original, 'Too much', '800.01', new \DateTimeImmutable('2026-06-11'), 'transfer', null, null, $admin);
            self::fail('A replacement above what the order owes is refused.');
        } catch (InvalidSettlementException) {
        }

        self::assertNull(OrderSettlementQuery::create()->findPk($original->getId())->getCancelledAt(), 'The refusal rolls the cancellation back.');
        self::assertSame(1, OrderSettlementQuery::create()->filterByOrderId($order->getId())->count());
        self::assertSame('500.000000', $this->calculator()->outstandingWithoutMemo((int) $customer->getId()));
    }

    public function testAReplacementNeedsItsReasonAndAPositiveAmount(): void
    {
        $order = $this->orderOf($this->customer(), '800');
        $admin = $this->fixtures->admin();
        $original = $this->service()->record($order, '300', new \DateTimeImmutable('2026-06-10'), 'transfer', null, null, $admin);

        foreach ([[' <i></i> ', '100'], ['Typo', '0'], ['Typo', '-1'], ['Typo', 'abc']] as [$reason, $amount]) {
            try {
                $this->service()->replace($original, $reason, $amount, new \DateTimeImmutable('2026-06-11'), 'transfer', null, null, $admin);
                self::fail('Refused: reason "'.$reason.'", amount "'.$amount.'".');
            } catch (InvalidSettlementException) {
            }
        }
        try {
            $this->service()->replace($original, 'Typo', '100', new \DateTimeImmutable('2026-06-11'), ' ', null, null, $admin);
            self::fail('A replacement needs its method.');
        } catch (InvalidSettlementException) {
        }

        self::assertNull(OrderSettlementQuery::create()->findPk($original->getId())->getCancelledAt());
        self::assertSame(1, OrderSettlementQuery::create()->filterByOrderId($order->getId())->count());
    }

    public function testACancelledSettlementCannotBeReplacedAndASettlementIsReplacedOnce(): void
    {
        $order = $this->orderOf($this->customer(), '800');
        $admin = $this->fixtures->admin();
        $cancelled = $this->service()->record($order, '100', new \DateTimeImmutable('2026-06-10'), 'transfer', null, null, $admin);
        $this->service()->cancel($cancelled, 'Mistake', $admin);
        $replaced = $this->service()->record($order, '200', new \DateTimeImmutable('2026-06-10'), 'transfer', null, null, $admin);
        $this->service()->replace($replaced, 'First change', '250', new \DateTimeImmutable('2026-06-11'), 'transfer', null, null, $admin);

        foreach ([$cancelled, $replaced] as $settlement) {
            try {
                $this->service()->replace($settlement, 'Second change', '10', new \DateTimeImmutable('2026-06-12'), 'transfer', null, null, $admin);
                self::fail('A settlement already cancelled is not replaced.');
            } catch (InvalidSettlementException) {
            }
        }

        self::assertSame(1, OrderSettlementQuery::create()->filterByReplacesSettlementId($replaced->getId())->count(), 'Never two replacements of the same settlement.');
        self::assertSame(0, OrderSettlementQuery::create()->filterByReplacesSettlementId($cancelled->getId())->count());
    }

    public function testASettlementOfAClosedOrderCannotBeReplaced(): void
    {
        $order = $this->orderOf($this->customer(), '800');
        $admin = $this->fixtures->admin();
        $original = $this->service()->record($order, '300', new \DateTimeImmutable('2026-06-10'), 'transfer', null, null, $admin);
        $order->setStatusId(OrderStatusQuery::create()->findOneByCode(OrderStatus::CODE_CANCELED)->getId())->save($this->getPropelConnection());

        $this->expectException(InvalidSettlementException::class);
        $this->service()->replace($original, 'Too late', '100', new \DateTimeImmutable('2026-06-11'), 'transfer', null, null, $admin);
    }

    public function testAnUnknownSettlementCannotBeReplaced(): void
    {
        $this->expectException(InvalidSettlementException::class);
        $this->service()->replace(2_000_000_000, 'Nothing', '10', new \DateTimeImmutable('2026-06-11'), 'transfer', null, null, $this->fixtures->admin());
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
