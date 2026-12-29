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
use Thelia\Domain\Payment\Service\PaymentTransactionRecorder;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderPaymentTransactionQuery;
use Thelia\Model\OrderQuery;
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

    private function orderPartlyPaidWithAGiftCard(): Order
    {
        $order = $this->orderOf($this->customer(), '800');
        $this->paymentPart($order, '300', OrderPaymentPartState::SETTLED);
        $this->paymentPart($order, '500', OrderPaymentPartState::PENDING, isPrimary: true);

        return $order;
    }

    private function discount(Order $order, string $discount): void
    {
        $stored = OrderQuery::create()->findPk($order->getId()) ?? throw new \LogicException('Placed.');
        $this->getService(OrderEditor::class)->edit($stored, new OrderEdit(discount: $discount));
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
