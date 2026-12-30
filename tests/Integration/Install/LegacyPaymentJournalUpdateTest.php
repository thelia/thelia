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

namespace Thelia\Tests\Integration\Install;

use Propel\Runtime\Propel;
use Thelia\Core\Install\Database;
use Thelia\Domain\Payment\Enum\OrderPaymentPartState;
use Thelia\Domain\Payment\Enum\PaymentTransactionState;
use Thelia\Domain\Payment\Enum\PaymentTransactionType;
use Thelia\Domain\Payment\Service\PaymentRefundService;
use Thelia\Domain\Payment\Service\PaymentTransactionRecorder;
use Thelia\Domain\Payment\Service\PaymentTransactionTotalsReader;
use Thelia\Model\Map\OrderPaymentPartTableMap;
use Thelia\Model\Map\OrderPaymentTransactionTableMap;
use Thelia\Model\Map\OrderTableMap;
use Thelia\Model\Order;
use Thelia\Model\OrderPaymentPart;
use Thelia\Model\OrderPaymentTransactionQuery;
use Thelia\Model\OrderReturn;
use Thelia\Model\OrderReturnStatus;
use Thelia\Model\OrderReturnStatusQuery;
use Thelia\Model\OrderStatus;
use Thelia\Test\ActionIntegrationTestCase;
use Thelia\Tests\Support\Payment\InstantTestPaymentModule;
use Thelia\Tests\Support\Payment\UsesInstantPaymentModules;

/**
 * Orders paid before 3.4.0 have no payment journal: the update writes the capture they
 * were paid with, so what they collected can be refunded from Thelia.
 */
final class LegacyPaymentJournalUpdateTest extends ActionIntegrationTestCase
{
    use UsesInstantPaymentModules;

    public function testAPaidOrderWithoutJournalGetsTheCaptureItWasPaidWith(): void
    {
        $order = $this->order(OrderStatus::CODE_SENT, 'PSP-2024-118');

        $this->runTheUpdateStep();

        $lines = OrderPaymentTransactionQuery::create()->findJournal((int) $order->getId());
        self::assertCount(1, $lines);
        self::assertSame(PaymentTransactionType::CAPTURE->value, $lines[0]->getType());
        self::assertSame(PaymentTransactionState::SUCCEEDED->value, $lines[0]->getState());
        self::assertSame('PSP-2024-118', $lines[0]->getPspReference());
        self::assertSame((int) $order->getPaymentModuleId(), (int) $lines[0]->getPaymentModuleId());
        self::assertSame((int) $order->getCurrencyId(), (int) $lines[0]->getCurrencyId());
        self::assertSame('system', $lines[0]->getActorType());
        self::assertEqualsWithDelta($order->getTotalAmount(), (float) $lines[0]->getAmount(), 0.000001);
        self::assertSame('84.000000', $this->getService(PaymentTransactionTotalsReader::class)->forOrder((int) $order->getId())->refundable());
    }

    public function testAnOrderInAStatusEquivalentToPaidGetsItsCaptureToo(): void
    {
        // partially_shipped is seeded equivalent to paid: the money was collected.
        $order = $this->order(OrderStatus::CODE_PARTIALLY_SHIPPED, 'PSP-2024-119');

        $this->runTheUpdateStep();

        self::assertCount(1, OrderPaymentTransactionQuery::create()->findJournal((int) $order->getId()));
    }

    public function testAnOrderPartlyPaidWithAGiftCardGetsTheCaptureOfWhatItsProviderTook(): void
    {
        $order = $this->order(OrderStatus::CODE_PAID);
        $this->paymentPart($order, '30', false, (int) $order->getPaymentModuleId());
        $this->paymentPart($order, '54', true, (int) $order->getPaymentModuleId());

        $this->runTheUpdateStep();

        self::assertSame(['54.000000'], $this->amountsJournaledOn($order));
    }

    public function testAnOrderPaidWithGiftCardsAloneGetsACaptureOfNothing(): void
    {
        $order = $this->order(OrderStatus::CODE_PAID);
        $giftCard = $this->installPaymentModule(InstantTestPaymentModule::class, static::getContainer(), $this->getPropelConnection());
        $this->paymentPart($order, '30', false, (int) $giftCard->getId());
        $this->paymentPart($order, '54', true, (int) $giftCard->getId());

        try {
            $this->runTheUpdateStep();
        } finally {
            $this->uninstallThePaymentModules(static::getContainer());
        }

        self::assertSame(['0.000000'], $this->amountsJournaledOn($order));
    }

    public function testTheCaptureOfTheWholeTotalWrittenBeforeTheUpdateIsBroughtDownToWhatTheProviderTook(): void
    {
        $order = $this->order(OrderStatus::CODE_PAID);
        $this->paymentPart($order, '30', false, (int) $order->getPaymentModuleId());
        $this->paymentPart($order, '54', true, (int) $order->getPaymentModuleId());
        $this->captureWrittenBeforeTheUpdate($order, '84');

        $this->runTheUpdateStep();
        $this->runTheUpdateStep();

        self::assertSame(['54.000000'], $this->amountsJournaledOn($order));
    }

    public function testTheCaptureWrittenBeforeTheUpdateOnAnOrderPaidWithOneGiftCardHoldsNothing(): void
    {
        $order = $this->order(OrderStatus::CODE_PAID);
        $giftCard = $this->installPaymentModule(InstantTestPaymentModule::class, static::getContainer(), $this->getPropelConnection());
        $this->paymentPart($order, '84', true, (int) $giftCard->getId());
        $this->captureWrittenBeforeTheUpdate($order, '84');

        try {
            $this->runTheUpdateStep();
        } finally {
            $this->uninstallThePaymentModules(static::getContainer());
        }

        self::assertSame(['0.000000'], $this->amountsJournaledOn($order));
    }

    public function testACaptureOfAnotherAmountOrAlreadyGivenBackKeepsItsAmount(): void
    {
        $ownCapture = $this->order(OrderStatus::CODE_PAID);
        $givenBack = $this->order(OrderStatus::CODE_REFUNDED);

        foreach ([$ownCapture, $givenBack] as $order) {
            $this->paymentPart($order, '30', false, (int) $order->getPaymentModuleId());
            $this->paymentPart($order, '54', true, (int) $order->getPaymentModuleId());
        }

        $this->captureWrittenBeforeTheUpdate($ownCapture, '50');
        $this->captureWrittenBeforeTheUpdate($givenBack, '84');
        $this->getService(PaymentTransactionRecorder::class)->recordRefund($givenBack, 84, 'REFUND-1');

        $this->runTheUpdateStep();

        self::assertSame(['50.000000'], $this->amountsJournaledOn($ownCapture));
        self::assertSame(['84.000000', '84.000000'], $this->amountsJournaledOn($givenBack));
    }

    public function testAReturnSettledBeforeTheUpdateIsNoLongerRefundable(): void
    {
        $withoutJournal = $this->order(OrderStatus::CODE_SENT);
        $journaled = $this->order(OrderStatus::CODE_SENT);
        $this->captureWrittenBeforeTheUpdate($journaled, '84');

        foreach ([$withoutJournal, $journaled] as $order) {
            $this->orderReturn($order, OrderReturnStatus::CODE_SETTLED, '30');
        }

        $this->runTheUpdateStep();
        $this->runTheUpdateStep();

        foreach ([$withoutJournal, $journaled] as $order) {
            self::assertSame(['30.000000', '84.000000'], $this->amountsJournaledOn($order));
            self::assertSame('54.000000', $this->getService(PaymentTransactionTotalsReader::class)->forOrder((int) $order->getId())->refundable());
        }

        $refund = OrderPaymentTransactionQuery::create()->findJournal((int) $journaled->getId())->getFirst();
        self::assertSame(PaymentTransactionType::REFUND->value, $refund->getType());
        self::assertSame(PaymentRefundService::ERROR_CODE_OFFLINE, $refund->getErrorCode());
    }

    public function testAReturnSettledAfterARefundTheProviderRefusedIsNoLongerRefundable(): void
    {
        $order = $this->order(OrderStatus::CODE_SENT);
        $this->captureWrittenBeforeTheUpdate($order, '84');
        $this->getService(PaymentTransactionRecorder::class)->recordRefund($order, 30, 'REFUSED-1', PaymentTransactionState::FAILED);
        $this->orderReturn($order, OrderReturnStatus::CODE_SETTLED, '30');

        $this->runTheUpdateStep();

        self::assertSame('54.000000', $this->getService(PaymentTransactionTotalsReader::class)->forOrder((int) $order->getId())->refundable());
    }

    public function testAReturnThatGaveNoMoneyBackLeavesTheJournalAlone(): void
    {
        $exchanged = $this->order(OrderStatus::CODE_SENT);
        $this->orderReturn($exchanged, OrderReturnStatus::CODE_SETTLED, '30', OrderReturn::RESOLUTION_EXCHANGE);
        $received = $this->order(OrderStatus::CODE_SENT);
        $this->orderReturn($received, OrderReturnStatus::CODE_RECEIVED, '30');
        $refundedByItsModule = $this->order(OrderStatus::CODE_SENT);
        $this->captureWrittenBeforeTheUpdate($refundedByItsModule, '84');
        $this->getService(PaymentTransactionRecorder::class)->recordRefund($refundedByItsModule, 30, 'REFUND-1');
        $this->orderReturn($refundedByItsModule, OrderReturnStatus::CODE_SETTLED, '30');

        $this->runTheUpdateStep();

        self::assertSame(['84.000000'], $this->amountsJournaledOn($exchanged));
        self::assertSame(['84.000000'], $this->amountsJournaledOn($received));
        self::assertSame(['30.000000', '84.000000'], $this->amountsJournaledOn($refundedByItsModule));
    }

    public function testAReferenceThatWouldHideTextIsLeftOut(): void
    {
        $order = $this->order(OrderStatus::CODE_PAID, "PSP-\u{202E}1");

        $this->runTheUpdateStep();

        $lines = OrderPaymentTransactionQuery::create()->findJournal((int) $order->getId());
        self::assertCount(1, $lines, 'The capture is written all the same.');
        self::assertNull($lines[0]->getPspReference());
    }

    public function testOrdersNotPaidOrAlreadyJournaledAreLeftAlone(): void
    {
        $unpaid = $this->order(OrderStatus::CODE_NOT_PAID);
        $cancelled = $this->order(OrderStatus::CODE_CANCELED);
        $refunded = $this->order(OrderStatus::CODE_REFUNDED);
        $journaled = $this->order(OrderStatus::CODE_PAID);
        $this->getService(PaymentTransactionRecorder::class)->recordCapture($journaled, 84, 'CAP-NEW', moduleCode: 'Cheque');

        $this->runTheUpdateStep();

        foreach ([$unpaid, $cancelled, $refunded] as $order) {
            self::assertCount(0, OrderPaymentTransactionQuery::create()->findJournal((int) $order->getId()), (string) $order->getOrderStatus()->getCode());
        }

        self::assertCount(1, OrderPaymentTransactionQuery::create()->findJournal((int) $journaled->getId()));
    }

    public function testAnOrderOnAccountShippedAndNotSettledIsLeftAloneWhenTheUpdateIsReplayed(): void
    {
        $order = $this->order(OrderStatus::CODE_SENT);
        $order->setOutstanding(1)->save();

        $this->runTheUpdateStep();

        self::assertSame([], $this->amountsJournaledOn($order));
    }

    public function testRunningTheUpdateAgainWritesNothingMore(): void
    {
        $order = $this->order(OrderStatus::CODE_PAID);

        $this->runTheUpdateStep();
        $this->runTheUpdateStep();

        self::assertCount(1, OrderPaymentTransactionQuery::create()->findJournal((int) $order->getId()));
    }

    public function testTheUpdateKeepsNoRowInMemoryOnceItsBatchIsWritten(): void
    {
        $order = $this->order(OrderStatus::CODE_PAID);
        $this->paymentPart($order, '84', true, (int) $order->getPaymentModuleId());
        $wasPooling = Propel::isInstancePoolingEnabled();
        Propel::enableInstancePooling();

        try {
            $this->runTheUpdateStep();

            self::assertSame([], OrderPaymentTransactionTableMap::$instances);
            self::assertSame([], OrderTableMap::$instances);
            self::assertSame([], OrderPaymentPartTableMap::$instances);
        } finally {
            OrderPaymentTransactionTableMap::clearInstancePool();
            $wasPooling || Propel::disableInstancePooling();
        }

        self::assertSame(['84.000000'], $this->amountsJournaledOn($order));
    }

    public function testAnOrderPaidWithoutReferenceGetsALineWithoutOne(): void
    {
        $order = $this->order(OrderStatus::CODE_PAID, '  ');

        $this->runTheUpdateStep();

        $lines = OrderPaymentTransactionQuery::create()->findJournal((int) $order->getId());
        self::assertCount(1, $lines);
        self::assertNull($lines[0]->getPspReference());
    }

    /**
     * @return list<string>
     */
    private function amountsJournaledOn(Order $order): array
    {
        $amounts = [];

        foreach (OrderPaymentTransactionQuery::create()->findJournal((int) $order->getId()) as $line) {
            $amounts[] = (string) $line->getAmount();
        }

        return $amounts;
    }

    private function paymentPart(Order $order, string $amount, bool $isPrimary, int $moduleId): void
    {
        (new OrderPaymentPart())
            ->setOrderId((int) $order->getId())
            ->setPaymentModuleId($moduleId)
            ->setAmount($amount)
            ->setState(OrderPaymentPartState::SETTLED->value)
            ->setIsPrimary($isPrimary ? 1 : 0)
            ->setPosition($isPrimary ? 1 : 0)
            ->save($this->getPropelConnection());
    }

    private function order(string $statusCode, ?string $transactionRef = null): Order
    {
        $order = $this->factory->order(null, ['postage' => 84, 'statusCode' => $statusCode]);
        $order->setTransactionRef($transactionRef)->save();

        return $order;
    }

    private function orderReturn(Order $order, string $statusCode, string $refundAmount, ?string $resolution = null): OrderReturn
    {
        $return = (new OrderReturn())
            ->setOrderId((int) $order->getId())
            ->setCustomerId((int) $order->getCustomerId())
            ->setStatusId((int) OrderReturnStatusQuery::create()->findIdByCode($statusCode))
            ->setExpectedResolution($resolution)
            ->setRefundAmount($refundAmount);
        $return->save($this->getPropelConnection());

        return $return;
    }

    private function captureWrittenBeforeTheUpdate(Order $order, string $amount): void
    {
        $this->getService(PaymentTransactionRecorder::class)->recordImmediateCaptureIfNone($order, $amount, null, 'Cheque');
    }

    private function runTheUpdateStep(): void
    {
        // What Update::updateToVersion() hands the PHP scripts of setup/update/php.
        $database = new Database(Propel::getConnection(OrderTableMap::DATABASE_NAME));

        include \dirname(__DIR__, 3).'/setup/update/php/3.5.0.php';
    }
}
