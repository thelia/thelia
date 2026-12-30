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
use Thelia\Domain\Invoice\InvoiceRefAllocator;
use Thelia\Domain\Order\DTO\OrderEdit;
use Thelia\Domain\Order\Service\OrderEditor;
use Thelia\Domain\Payment\Enum\OrderPaymentPartState;
use Thelia\Domain\Payment\Enum\RefundReason;
use Thelia\Domain\Payment\Service\PaymentRefundService;
use Thelia\Domain\Payment\Service\PaymentTransactionRecorder;
use Thelia\Domain\Payment\Service\PaymentTransactionTotalsReader;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Map\OrderTableMap;
use Thelia\Model\Order;
use Thelia\Model\OrderPaymentTransactionQuery;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderSettlement;
use Thelia\Model\OrderSettlementQuery;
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

    public function testAnOrderEditedUpwardsBeforeItsInvoiceIsCapturedForWhatItNowCosts(): void
    {
        $order = $this->orderOf($this->customer(), '900');
        $order->setDiscount('100')->save($this->getPropelConnection());
        $this->paymentPart($order, '300', OrderPaymentPartState::SETTLED);
        $this->paymentPart($order, '500', OrderPaymentPartState::PENDING, isPrimary: true);
        $this->discount($order, '0');

        $this->settle($order, '600');

        self::assertSame(['capture 600.000000'], $this->journalOf($order), '900 less the 300 of the gift card, not the 500 written at the placement.');
    }

    public function testAnOrderEditedDownToWhatWasSettledIsCaptured(): void
    {
        ConfigQuery::write(InvoiceRefAllocator::CONFIG_ENABLED, '0');
        $order = $this->orderOf($this->customer(), '800');
        $this->move($order, OrderStatus::CODE_PROCESSING);
        $this->settle($order, '300');
        self::assertSame([], $this->journalOf($order));

        $this->discount($order, '500');

        self::assertSame(['capture 300.000000'], $this->journalOf($order));
    }

    public function testASettlementCorrectedAfterEverythingWasGivenBackIsNotCapturedAgain(): void
    {
        $order = $this->orderPartlyPaidWithAGiftCard();
        $settlement = $this->settle($order, '500');
        $this->getService(PaymentTransactionRecorder::class)->recordRefund($order, 500, 'REFUND-1');

        $this->getService(SettlementService::class)->replace($settlement, 'wrong method', '500', new \DateTimeImmutable('2026-06-10'), 'cheque', null, null, $this->fixtures->admin());

        self::assertSame(['refund 500.000000', 'capture 500.000000'], $this->journalOf($order));
    }

    public function testAnOrderEditedDownUnderWhatWasSettledCanGiveTheExcessBack(): void
    {
        $order = $this->orderOf($this->customer(), '800');
        $this->settle($order, '500');
        $this->discount($order, '600');
        $this->move($order, OrderStatus::CODE_PROCESSING);

        self::assertSame(['capture 500.000000'], $this->journalOf($order));

        $this->refund($order, 300.0);

        self::assertSame(OrderStatus::CODE_PROCESSING, $this->statusOf($order));
    }

    public function testASettlementMadeAfterTheOrderWasRaisedIsCapturedToo(): void
    {
        ConfigQuery::write(InvoiceRefAllocator::CONFIG_ENABLED, '0');
        $order = $this->orderOf($this->customer(), '900');
        $order->setDiscount('100')->save($this->getPropelConnection());
        $this->settle($order, '800');
        $this->discount($order, '0');

        $this->settle($order, '100');

        self::assertSame(['capture 100.000000', 'capture 800.000000'], $this->journalOf($order));

        $this->refund($order, 800.0);

        self::assertSame(OrderStatus::CODE_PAID, $this->statusOf($order), '100 are kept.');
    }

    public function testACancelledSettlementIsNoLongerRefundable(): void
    {
        $order = $this->shippedAndSettled();
        $settlement = OrderSettlementQuery::create()->findOneByOrderId($order->getId());

        $this->getService(SettlementService::class)->cancel($settlement, 'cheque bounced', $this->fixtures->admin());

        self::assertSame(['void 800.000000', 'capture 800.000000'], $this->journalOf($order));
        self::assertSame('0.000000', $this->refundableOf($order));
        self::assertSame(OrderStatus::CODE_SENT, $this->statusOf($order));

        $this->settle($order, '800');

        self::assertSame('800.000000', $this->refundableOf($order));
    }

    public function testASettlementLoweredLeavesWhatItNowHoldsRefundable(): void
    {
        $order = $this->shippedAndSettled();
        $settlement = OrderSettlementQuery::create()->findOneByOrderId($order->getId());

        $replacement = $this->replace($settlement, '80');

        self::assertSame(['void 720.000000', 'capture 800.000000'], $this->journalOf($order));
        self::assertSame('80.000000', $this->refundableOf($order));

        $this->replace($replacement, '200');

        self::assertSame('200.000000', $this->refundableOf($order));
    }

    public function testASettlementLoweredThenCancelledIsNoLongerRefundable(): void
    {
        $order = $this->shippedAndSettled();
        $replacement = $this->replace(OrderSettlementQuery::create()->findOneByOrderId($order->getId()), '80');
        self::assertSame('80.000000', $this->refundableOf($order));

        $this->getService(SettlementService::class)->cancel($replacement, 'the transfer never came', $this->fixtures->admin());

        self::assertSame(['void 80.000000', 'void 720.000000', 'capture 800.000000'], $this->journalOf($order));
        self::assertSame('0.000000', $this->refundableOf($order));
    }

    public function testASettlementCancelledAfterItWasGivenBackTakesNothingMoreOff(): void
    {
        $order = $this->shippedAndSettled();
        $settlement = OrderSettlementQuery::create()->findOneByOrderId($order->getId());
        $this->refund($order, 300.0);

        $this->getService(SettlementService::class)->cancel($settlement, 'cheque bounced', $this->fixtures->admin());

        self::assertSame(['void 500.000000', 'refund 300.000000', 'capture 800.000000'], $this->journalOf($order));
        self::assertSame('0.000000', $this->refundableOf($order));
    }

    private function shippedAndSettled(): Order
    {
        $order = $this->orderOf($this->customer(), '800');
        $this->move($order, OrderStatus::CODE_SENT);
        $this->settle($order, '800');

        return $order;
    }

    private function replace(OrderSettlement $settlement, string $amount): OrderSettlement
    {
        return $this->getService(SettlementService::class)->replace($settlement, 'typed wrong', $amount, new \DateTimeImmutable('2026-06-10'), 'transfer', null, null, $this->fixtures->admin());
    }

    private function refund(Order $order, float $amount): void
    {
        $this->getService(PaymentRefundService::class)->recordOfflineRefund($this->stored($order), $amount, RefundReason::Other);
    }

    private function refundableOf(Order $order): string
    {
        return $this->getService(PaymentTransactionTotalsReader::class)->forOrder((int) $order->getId())->refundable();
    }

    private function statusOf(Order $order): string
    {
        OrderTableMap::clearInstancePool();

        return (string) $this->stored($order)->getOrderStatus()->getCode();
    }

    private function stored(Order $order): Order
    {
        return OrderQuery::create()->findPk($order->getId()) ?? throw new \LogicException('Placed.');
    }

    private function orderPartlyPaidWithAGiftCard(): Order
    {
        $order = $this->orderOf($this->customer(), '800');
        $this->paymentPart($order, '300', OrderPaymentPartState::SETTLED);
        $this->paymentPart($order, '500', OrderPaymentPartState::PENDING, isPrimary: true);

        return $order;
    }

    private function discount(Order $order, string $discount): void
    {
        $this->getService(OrderEditor::class)->edit($this->stored($order), new OrderEdit(discount: $discount));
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
