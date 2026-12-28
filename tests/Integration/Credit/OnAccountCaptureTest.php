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
use Thelia\Domain\Credit\Service\SettlementService;
use Thelia\Domain\Payment\Enum\OrderPaymentPartState;
use Thelia\Domain\Payment\Service\PaymentTransactionRecorder;
use Thelia\Model\Order;
use Thelia\Model\OrderPaymentTransactionQuery;
use Thelia\Model\OrderSettlement;
use Thelia\Model\OrderStatus;
use Thelia\Model\OrderStatusQuery;

/**
 * The payment journal of an order on account: its money is taken when the order is settled, not
 * when it ships.
 */
final class OnAccountCaptureTest extends CreditTestCase
{
    public function testAnOrderShippedBeforeItIsPaidHoldsNoCapture(): void
    {
        $order = $this->orderOf($this->customer(), '800');

        $this->move($order, OrderStatus::CODE_PROCESSING);
        $this->move($order, OrderStatus::CODE_SENT);

        self::assertSame([], $this->journalOf($order));
    }

    public function testAnOrderAlreadyShippedIsCapturedByTheSettlementThatPaysItsBalance(): void
    {
        $order = $this->orderOf($this->customer(), '800');
        $this->move($order, OrderStatus::CODE_SENT);

        $this->settle($order, '300');
        self::assertSame([], $this->journalOf($order), 'A balance is left.');

        $this->settle($order, '500');
        self::assertSame(['capture 800.000000'], $this->journalOf($order));
    }

    public function testAnOrderSettledBeforeItShipsIsCapturedOnce(): void
    {
        $order = $this->orderOf($this->customer(), '800');

        $this->settle($order, '800');
        $this->move($order, OrderStatus::CODE_SENT);

        self::assertSame(['capture 800.000000'], $this->journalOf($order));
    }

    public function testTheShareOfAGiftCardIsNotInTheCapture(): void
    {
        $order = $this->orderPartlyPaidWithAGiftCard();
        $this->move($order, OrderStatus::CODE_SENT);

        $this->settle($order, '500');

        self::assertSame(['capture 500.000000'], $this->journalOf($order));
    }

    public function testASettlementCorrectedAfterEverythingWasGivenBackIsNotCapturedAgain(): void
    {
        $order = $this->orderPartlyPaidWithAGiftCard();
        $settlement = $this->settle($order, '500');
        $this->getService(PaymentTransactionRecorder::class)->recordRefund($order, 500, 'REFUND-1');

        $this->getService(SettlementService::class)->replace($settlement, 'wrong method', '500', new \DateTimeImmutable('2026-06-10'), 'cheque', null, null, $this->fixtures->admin());

        self::assertSame(['refund 500.000000', 'capture 500.000000'], $this->journalOf($order));
    }

    private function orderPartlyPaidWithAGiftCard(): Order
    {
        $order = $this->orderOf($this->customer(), '800');
        $this->paymentPart($order, '300', OrderPaymentPartState::SETTLED);
        $this->paymentPart($order, '500', OrderPaymentPartState::PENDING, isPrimary: true);

        return $order;
    }

    private function settle(Order $order, string $amount): OrderSettlement
    {
        return $this->getService(SettlementService::class)->record((int) $order->getId(), $amount, new \DateTimeImmutable('2026-06-10'), 'transfer', null, null, $this->fixtures->admin());
    }

    private function move(Order $order, string $statusCode): void
    {
        $status = OrderStatusQuery::create()->findOneByCode($statusCode) ?? throw new \LogicException('Seeded.');
        $this->dispatcher->dispatch((new OrderEvent($order))->setStatus((int) $status->getId()), TheliaEvents::ORDER_UPDATE_STATUS);
    }

    /**
     * @return list<string>
     */
    private function journalOf(Order $order): array
    {
        $lines = [];

        foreach (OrderPaymentTransactionQuery::create()->findJournal((int) $order->getId()) as $line) {
            $lines[] = $line->getType().' '.$line->getAmount();
        }

        return $lines;
    }
}
