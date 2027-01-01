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

namespace Thelia\Tests\Integration\Action;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Contracts\EventDispatcher\Event;
use Thelia\Action\OrderReturn as OrderReturnAction;
use Thelia\Core\Event\OrderReturn\OrderReturnEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Catalog\Quantity\QuantityScale;
use Thelia\Domain\Catalog\Stock\OutOfStockPolicy;
use Thelia\Domain\OrderReturn\Exception\ReturnNotAllowedException;
use Thelia\Domain\OrderReturn\Service\OrderReturnComposer;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Customer;
use Thelia\Model\Map\ProductSaleElementsTableMap;
use Thelia\Model\Order;
use Thelia\Model\OrderProduct as OrderProductModel;
use Thelia\Model\OrderReturn;
use Thelia\Model\OrderReturnLine;
use Thelia\Model\OrderReturnQuery;
use Thelia\Model\OrderReturnStatus;
use Thelia\Model\OrderReturnStatusQuery;
use Thelia\Model\OrderStatus;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Test\ActionIntegrationTestCase;
use Thelia\Tests\Support\Order\MovesOrders;

/**
 * Opening a return and pointing its reception are domain gestures, not database
 * writes a controller is free to improvise: ORDER_RETURN_CREATE and
 * ORDER_RETURN_RECEIVE are the two events every caller goes through, so the
 * eligibility gate, the numbering, the refundable amount and the restock are
 * applied once and the same way wherever the gesture comes from.
 */
final class OrderReturnCreateReceiveTest extends ActionIntegrationTestCase
{
    use MovesOrders;

    protected function setUp(): void
    {
        parent::setUp();
        // The figures of this class are the ones of the historical rounding, not of a new shop.
        ConfigQuery::write('order_rounding_mode', (string) ConfigQuery::ROUNDING_MODE_SUM_OF_ROUNDINGS);

        ConfigQuery::write('order_return_enabled', '1');
        ConfigQuery::write('order_return_window_days', '14');
    }

    protected function tearDown(): void
    {
        ConfigQuery::resetCache();
        OrderReturnStatusQuery::resetCache();

        parent::tearDown();
    }

    public function testOpeningAReturnByDispatchPricesItAndNumbersIt(): void
    {
        [$customer, $order, $orderProduct] = $this->paidOrder(quantity: 3.0);

        $return = $this->pendingReturn($customer, $order, $orderProduct, quantity: 2.0);

        $this->dispatch(new OrderReturnEvent($return), TheliaEvents::ORDER_RETURN_CREATE);

        self::assertNotNull($return->getId(), 'The return was not written.');
        self::assertMatchesRegularExpression('/^RET\d{12}$/', (string) $return->getRef());
        self::assertSame(
            OrderReturnStatusQuery::create()->findIdByCode(OrderReturnStatus::CODE_REQUESTED),
            $return->getStatusId(),
            'A return opens in the requested status, whatever the caller asked for.',
        );

        // Two units at 10.00, no tax and no discount on this order.
        self::assertSame(20.0, (float) $return->getRefundAmount());

        $line = $return->getOrderReturnLines()->getFirst();
        self::assertSame(20.0, (float) $line->getRefundAmount(), 'The single line carries the whole refund.');
        self::assertSame(
            (int) $orderProduct->getProductSaleElementsId(),
            (int) $line->getProductSaleElementsId(),
            'The line must snapshot the sale element it will put back in stock.',
        );
    }

    /**
     * Two lines of 1.25 kg at 14.82 are charged 37.05, the order rounding their
     * sum: each line refunds the 18.53 it shows, and the return the 37.05 paid.
     */
    public function testOpeningAReturnOfLinesSoldByMeasureRefundsTheAmountCharged(): void
    {
        $customer = $this->factory->customer($this->factory->customerTitle());
        $order = $this->factory->order($customer, ['statusCode' => OrderStatus::CODE_PAID]);
        $first = $this->orderProduct($order, null, 1.25, price: '14.820000');
        $second = $this->orderProduct($order, null, 1.25, price: '14.820000');

        $return = $this->pendingReturn($customer, $order, $first, quantity: 1.25);
        $return->addOrderReturnLine((new OrderReturnLine())->setOrderProduct($second)->setQuantity(1.25));

        $this->dispatch(new OrderReturnEvent($return), TheliaEvents::ORDER_RETURN_CREATE);

        self::assertSame(37.05, $order->getTotalAmount(), 'The fixture is not the order this test needs.');
        self::assertSame(37.05, (float) $return->getRefundAmount());

        foreach ($return->getOrderReturnLines() as $line) {
            self::assertSame(18.53, (float) $line->getRefundAmount());
        }
    }

    /**
     * 2.5 kg at 14.82 were charged 37.05. Each half refunds the 18.53 of a line
     * of 1.25 kg on its own, and the second one would hand back a cent the
     * customer never paid: it refunds what is left, 18.52.
     */
    public function testTheReturnsOfALineSoldByMeasureRefundNoMoreThanItCost(): void
    {
        [$customer, $order, $orderProduct] = $this->orderSoldByMeasure();

        $first = $this->openedReturn($customer, $order, $orderProduct, 1.25);
        $second = $this->openedReturn($customer, $order, $orderProduct, 1.25);

        self::assertSame(37.05, $order->getTotalAmount(), 'The fixture is not the order this test needs.');
        self::assertSame(18.53, (float) $first->getRefundAmount());
        self::assertSame(18.52, (float) $second->getRefundAmount());
        self::assertSame(18.52, (float) $second->getOrderReturnLines()->getFirst()->getRefundAmount(), 'The line carries the amount it refunds, which caps the next return.');
    }

    /**
     * The screens show what a return refunds without writing it: the figure
     * carries the same ceiling as the amount recorded, on both quantities.
     */
    public function testReadingWhatAReturnRefundsCapsItAndChangesNothing(): void
    {
        [$customer, $order, $orderProduct] = $this->orderSoldByMeasure();
        $composer = $this->getService(OrderReturnComposer::class);

        $first = $this->openedReturn($customer, $order, $orderProduct, 1.25);
        $second = $this->openedReturn($customer, $order, $orderProduct, 1.25);
        $line = $second->getOrderReturnLines()->getFirst();

        self::assertSame(18.53, round($composer->refundOf($first), 2));
        self::assertSame(18.52, round($composer->refundOf($second), 2));
        self::assertSame(0.0, $composer->refundOf($second, true), 'Nothing came back yet.');
        self::assertFalse($line->isModified(), 'Reading an amount must not price the line again.');

        $this->receive($second, 1.25);

        self::assertSame(18.52, round($composer->refundOf($second, true), 2));
    }

    public function testTheReturnsOfALineSoldByThePieceAreNotCapped(): void
    {
        [$customer, $order, $orderProduct] = $this->paidOrder(quantity: 3.0);

        self::assertSame(10.0, (float) $this->openedReturn($customer, $order, $orderProduct, 1.0)->getRefundAmount());
        self::assertSame(20.0, (float) $this->openedReturn($customer, $order, $orderProduct, 2.0)->getRefundAmount());
    }

    /**
     * The ceiling takes its cent off the return, not off the rounding of the
     * sum of its lines: the capped 18.52 and another line of 18.525 are 37.04.
     */
    public function testACappedLineTakesItsCentOffAReturnOfSeveralLines(): void
    {
        [$customer, $order, $orderProduct] = $this->orderSoldByMeasure();
        $other = $this->orderProduct($order, null, 1.25, price: '14.820000');

        $this->openedReturn($customer, $order, $orderProduct, 1.25);

        $return = $this->pendingReturn($customer, $order, $orderProduct, quantity: 1.25);
        $return->addOrderReturnLine((new OrderReturnLine())->setOrderProduct($other)->setQuantity(1.25));
        $this->dispatch(new OrderReturnEvent($return), TheliaEvents::ORDER_RETURN_CREATE);

        self::assertSame(37.04, (float) $return->getRefundAmount());
    }

    /**
     * A return received in part refunds what came back, and holds no more of
     * the line than that: 0.75 kg came back of the first 1.25 kg, refunded
     * 11.12, and the second return refunds its 18.53 in full.
     */
    public function testAReturnReceivedInPartCapsTheNextOneByWhatItRefunds(): void
    {
        [$customer, $order, $orderProduct] = $this->orderSoldByMeasure();

        $first = $this->openedReturn($customer, $order, $orderProduct, 1.25);
        $this->receive($first, 0.75);

        $line = $first->getOrderReturnLines()->getFirst();
        $line->reload(false, $this->getPropelConnection());
        self::assertSame(11.12, (float) $first->getRefundAmount());
        self::assertSame(11.12, (float) $line->getRefundAmount(), 'The line follows the received quantity.');

        self::assertSame(18.53, (float) $this->openedReturn($customer, $order, $orderProduct, 1.25)->getRefundAmount());
    }

    public function testMovingAReturnToReceivedPricesItsLinesOnWhatCameBack(): void
    {
        [$customer, $order, $orderProduct] = $this->orderSoldByMeasure();

        $first = $this->openedReturn($customer, $order, $orderProduct, 1.25);
        $line = $first->getOrderReturnLines()->getFirst();
        $line->setQuantityReceived(0.75)->save($this->getPropelConnection());
        $this->inStatus($first, OrderReturnStatus::CODE_ACCEPTED);

        $event = (new OrderReturnEvent($first))->setTargetStatusId((int) OrderReturnStatusQuery::create()->findIdByCode(OrderReturnStatus::CODE_RECEIVED));
        $this->dispatch($event, TheliaEvents::ORDER_RETURN_UPDATE_STATUS);

        $line->reload(false, $this->getPropelConnection());
        self::assertSame(11.12, (float) $first->getRefundAmount());
        self::assertSame(11.12, (float) $line->getRefundAmount());
    }

    /**
     * Once a return no longer holds the units, it no longer holds what it
     * would have refunded for them.
     */
    #[DataProvider('freeingStatuses')]
    public function testAReturnThatNoLongerHoldsTheLineDoesNotCapTheNextOne(string $statusCode): void
    {
        [$customer, $order, $orderProduct] = $this->orderSoldByMeasure();

        $first = $this->openedReturn($customer, $order, $orderProduct, 1.25);
        $this->inStatus($first, $statusCode);

        self::assertSame(18.53, (float) $this->openedReturn($customer, $order, $orderProduct, 1.25)->getRefundAmount());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function freeingStatuses(): iterable
    {
        yield 'refused' => [OrderReturnStatus::CODE_REFUSED];
        yield 'expired' => [OrderReturnStatus::CODE_EXPIRED];
    }

    /**
     * Two lines of 1.25 kg at 14.82 were charged 37.05 together, the order
     * rounding their sum. Returned one at a time, each refunds the 18.53 of
     * its line: the second return refunds what is left of the order, 18.52.
     */
    public function testTheReturnsOfAnOrderRefundNoMoreThanItsLinesCost(): void
    {
        [$customer, $order, $first, $second] = $this->orderOfTwoLinesSoldByMeasure();

        self::assertSame(18.53, (float) $this->openedReturn($customer, $order, $first, 1.25)->getRefundAmount());

        $return = $this->openedReturn($customer, $order, $second, 1.25);

        self::assertSame(18.52, (float) $return->getRefundAmount());
        self::assertSame(18.53, (float) $return->getOrderReturnLines()->getFirst()->getRefundAmount(), 'The cent comes off the return, the line keeps its own amount.');
    }

    /**
     * The postage a return carries is refunded on top of the lines, it does
     * not use up what is left of them.
     */
    public function testThePostageOfAnotherReturnDoesNotCountAgainstTheLines(): void
    {
        [$customer, $order, $first, $second] = $this->orderOfTwoLinesSoldByMeasure();
        $order->setPostage('5.000000')->save($this->getPropelConnection());

        $withPostage = $this->pendingReturn($customer, $order, $first, quantity: 1.25);
        $withPostage->setIncludePostage(true);
        $this->dispatch(new OrderReturnEvent($withPostage), TheliaEvents::ORDER_RETURN_CREATE);

        self::assertSame(23.53, (float) $withPostage->getRefundAmount(), 'The fixture is not the return this test needs.');
        self::assertSame(18.52, (float) $this->openedReturn($customer, $order, $second, 1.25)->getRefundAmount());
    }

    /**
     * A line that cannot be returned is not refunded, and leaves no room in
     * the order ceiling for the cent it would cover.
     */
    public function testALineThatCannotBeReturnedLeavesNoRoomForACent(): void
    {
        [$customer, $order, $first, $second] = $this->orderOfTwoLinesSoldByMeasure();
        $this->orderProduct($order, null, 1.0)->setVirtual(1)->save($this->getPropelConnection());

        $this->openedReturn($customer, $order, $first, 1.25);

        self::assertSame(18.52, (float) $this->openedReturn($customer, $order, $second, 1.25)->getRefundAmount());
    }

    #[DataProvider('freeingStatuses')]
    public function testAReturnThatNoLongerHoldsItsLinesLeavesTheOrderCeilingWhole(string $statusCode): void
    {
        [$customer, $order, $first, $second] = $this->orderOfTwoLinesSoldByMeasure();

        $this->inStatus($this->openedReturn($customer, $order, $first, 1.25), $statusCode);

        self::assertSame(18.53, (float) $this->openedReturn($customer, $order, $second, 1.25)->getRefundAmount());
    }

    /**
     * A shop that does not count the returns cumulatively bounds each one by
     * the ordered quantity alone: an exchange shipped again may come back in
     * turn, and is refunded in full.
     */
    public function testWithoutCumulativeReturnsEachReturnIsRefundedOnItsOwn(): void
    {
        ConfigQuery::write('order_return_cumulative_quantity', '0');

        [$customer, $order, $orderProduct] = $this->orderSoldByMeasure();

        $this->openedReturn($customer, $order, $orderProduct, 1.25);

        self::assertSame(18.53, (float) $this->openedReturn($customer, $order, $orderProduct, 1.25)->getRefundAmount());

        [$customer, $order, $first, $second] = $this->orderOfTwoLinesSoldByMeasure();

        $this->openedReturn($customer, $order, $first, 1.25);

        self::assertSame(18.53, (float) $this->openedReturn($customer, $order, $second, 1.25)->getRefundAmount(), 'Nor is the order capped.');
    }

    public function testOpeningAReturnByDispatchGoesThroughTheEligibilityGate(): void
    {
        [$customer, $order, $orderProduct] = $this->paidOrder(quantity: 1.0);

        $return = $this->pendingReturn($customer, $order, $orderProduct, quantity: 9.0);

        $this->expectException(ReturnNotAllowedException::class);
        $this->dispatch(new OrderReturnEvent($return), TheliaEvents::ORDER_RETURN_CREATE);
    }

    public function testARefusedOpeningWritesNothingAtAll(): void
    {
        [$customer, $order, $orderProduct] = $this->paidOrder(quantity: 1.0);

        $return = $this->pendingReturn($customer, $order, $orderProduct, quantity: 9.0);

        try {
            $this->dispatch(new OrderReturnEvent($return), TheliaEvents::ORDER_RETURN_CREATE);
        } catch (ReturnNotAllowedException) {
            // expected
        }

        self::assertSame(
            0,
            OrderReturnQuery::create()->filterByCustomerId($customer->getId())->count($this->getPropelConnection()),
            'A refused opening left a half-written return behind.',
        );
    }

    public function testPointingAPartialReceptionRestocksAndRecomputesTheRefund(): void
    {
        ConfigQuery::write('order_return_restock_mode', OrderReturnAction::RESTOCK_MODE_RESELLABLE);

        [$return, $pse, $line] = $this->acceptedReturn(ordered: 3.0, requested: 3.0);

        $event = (new OrderReturnEvent($return))->setReceivedLines([
            (int) $line->getId() => ['quantity' => 2.0, 'condition' => 'as new', 'resellable' => true],
        ]);

        $this->dispatch($event, TheliaEvents::ORDER_RETURN_RECEIVE);

        $line->reload(false, $this->getPropelConnection());
        self::assertSame(2.0, (float) $line->getQuantityReceived());
        self::assertSame('as new', $line->getReceivedCondition());

        self::assertSame(
            OrderReturnStatus::CODE_RECEIVED,
            $return->getStatusCode(),
            'Pointing the reception moves the return to received.',
        );

        // Ten in stock, two of the three requested units came back.
        self::assertSame(12.0, $this->stockOf($pse));

        // The refund follows what was received, not what was asked for.
        self::assertSame(20.0, (float) $return->getRefundAmount());
    }

    public function testANonResellableReceptionIsRecordedButNotRestocked(): void
    {
        ConfigQuery::write('order_return_restock_mode', OrderReturnAction::RESTOCK_MODE_RESELLABLE);

        [$return, $pse, $line] = $this->acceptedReturn(ordered: 3.0, requested: 3.0);

        $event = (new OrderReturnEvent($return))->setReceivedLines([
            (int) $line->getId() => ['quantity' => 2.0, 'resellable' => false],
        ]);

        $this->dispatch($event, TheliaEvents::ORDER_RETURN_RECEIVE);

        $line->reload(false, $this->getPropelConnection());
        self::assertSame(2.0, (float) $line->getQuantityReceived());
        self::assertSame(10.0, $this->stockOf($pse), 'Goods the merchant cannot sell again must not go back in stock.');
    }

    public function testReceivingMoreThanTheCustomerAskedForIsRefused(): void
    {
        [$return, $pse, $line] = $this->acceptedReturn(ordered: 3.0, requested: 2.0);

        $event = (new OrderReturnEvent($return))->setReceivedLines([
            (int) $line->getId() => ['quantity' => 20.0, 'resellable' => true],
        ]);

        try {
            $this->dispatch($event, TheliaEvents::ORDER_RETURN_RECEIVE);
            self::fail('A reception above the requested quantity was accepted.');
        } catch (ReturnNotAllowedException $exception) {
            self::assertStringContainsString('received quantity', $exception->getMessage());
        }

        $line->reload(false, $this->getPropelConnection());
        self::assertSame(0.0, (float) $line->getQuantityReceived(), 'The refused quantity was written anyway.');
        self::assertSame(10.0, $this->stockOf($pse), 'The refused reception still moved the stock.');
        self::assertSame(OrderReturnStatus::CODE_ACCEPTED, $return->getStatusCode());
    }

    public function testHalfAPieceIsNeitherAskedBackNorReceived(): void
    {
        [$return, $pse, $line] = $this->acceptedReturn(ordered: 5.0, requested: 2.0);
        $order = $return->getOrder();
        $customer = $return->getCustomer();
        $orderProduct = $line->getOrderProduct();
        self::assertInstanceOf(Order::class, $order);
        self::assertInstanceOf(Customer::class, $customer);
        self::assertInstanceOf(OrderProductModel::class, $orderProduct);

        foreach ([
            'a request' => fn (): OrderReturn => $this->openedReturn($customer, $order, $orderProduct, 1.5),
            'a reception' => fn (): Event => $this->dispatch((new OrderReturnEvent($return))->setReceivedLines([(int) $line->getId() => ['quantity' => 0.3, 'resellable' => true]]), TheliaEvents::ORDER_RETURN_RECEIVE),
        ] as $case => $gesture) {
            try {
                $gesture();
                self::fail($case.': part of a piece was accepted.');
            } catch (ReturnNotAllowedException $refused) {
                self::assertSame('The quantity must be a whole number.', $refused->getMessage(), $case);
            }
        }

        self::assertSame(10.0, $this->stockOf($pse));
        self::assertSame(OrderReturnStatus::CODE_ACCEPTED, $return->getStatusCode());
    }

    public function testAnOlderLineOfTwoAndAHalfComesBackForExactlyWhatIsLeft(): void
    {
        [$return, $pse, $line] = $this->acceptedReturn(ordered: 2.5, requested: 2.5);
        $orderProduct = $line->getOrderProduct();
        self::assertInstanceOf(OrderProductModel::class, $orderProduct);
        $orderProduct->setQuantityDecimals(0)->save($this->getPropelConnection());

        $this->dispatch((new OrderReturnEvent($return))->setReceivedLines([(int) $line->getId() => ['quantity' => 2.5, 'resellable' => true]]), TheliaEvents::ORDER_RETURN_RECEIVE);

        self::assertSame(12.5, $this->stockOf($pse));
    }

    public function testAReceptionIsRefusedOnAReturnTheMerchantHasNotAcceptedYet(): void
    {
        [$return, , $line] = $this->acceptedReturn(ordered: 3.0, requested: 2.0, statusCode: OrderReturnStatus::CODE_REQUESTED);

        $event = (new OrderReturnEvent($return))->setReceivedLines([
            (int) $line->getId() => ['quantity' => 1.0, 'resellable' => true],
        ]);

        $this->expectException(ReturnNotAllowedException::class);
        $this->dispatch($event, TheliaEvents::ORDER_RETURN_RECEIVE);
    }

    /**
     * @return array{Customer, Order, OrderProductModel}
     */
    private function orderSoldByMeasure(): array
    {
        $customer = $this->factory->customer($this->factory->customerTitle());
        $order = $this->factory->order($customer, ['statusCode' => OrderStatus::CODE_PAID]);

        return [$customer, $order, $this->orderProduct($order, null, 2.5, price: '14.820000')];
    }

    /**
     * @return array{Customer, Order, OrderProductModel, OrderProductModel}
     */
    private function orderOfTwoLinesSoldByMeasure(): array
    {
        $customer = $this->factory->customer($this->factory->customerTitle());
        $order = $this->factory->order($customer, ['statusCode' => OrderStatus::CODE_PAID]);

        return [
            $customer,
            $order,
            $this->orderProduct($order, null, 1.25, price: '14.820000'),
            $this->orderProduct($order, null, 1.25, price: '14.820000'),
        ];
    }

    private function openedReturn(Customer $customer, Order $order, OrderProductModel $orderProduct, float $quantity): OrderReturn
    {
        $return = $this->pendingReturn($customer, $order, $orderProduct, $quantity);

        $this->dispatch(new OrderReturnEvent($return), TheliaEvents::ORDER_RETURN_CREATE);

        return $return;
    }

    private function inStatus(OrderReturn $return, string $statusCode): void
    {
        $return
            ->setStatusId((int) OrderReturnStatusQuery::create()->findIdByCode($statusCode))
            ->save($this->getPropelConnection());
    }

    private function receive(OrderReturn $return, float $quantity): void
    {
        $this->inStatus($return, OrderReturnStatus::CODE_ACCEPTED);

        $event = (new OrderReturnEvent($return))->setReceivedLines([
            (int) $return->getOrderReturnLines()->getFirst()->getId() => ['quantity' => $quantity],
        ]);

        $this->dispatch($event, TheliaEvents::ORDER_RETURN_RECEIVE);
    }

    /**
     * @return array{Customer, Order, OrderProductModel}
     */
    private function paidOrder(float $quantity): array
    {
        $customer = $this->factory->customer($this->factory->customerTitle());
        $order = $this->factory->order($customer, ['statusCode' => OrderStatus::CODE_PAID]);

        return [$customer, $order, $this->orderProduct($order, null, $quantity)];
    }

    /**
     * A return as a caller hands it over: the order, the customer and the lines
     * are theirs to set; the reference, the status and the amounts are not.
     */
    private function pendingReturn(Customer $customer, Order $order, OrderProductModel $orderProduct, float $quantity): OrderReturn
    {
        $return = (new OrderReturn())
            ->setOrder($order)
            ->setCustomer($customer)
            ->setCreatedByAdmin(true);

        $return->addOrderReturnLine(
            (new OrderReturnLine())
                ->setOrderProduct($orderProduct)
                ->setQuantity($quantity),
        );

        return $return;
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function givingBackStatuses(): iterable
    {
        yield 'refunded' => [OrderStatus::CODE_REFUNDED];
        yield 'cancelled' => [OrderStatus::CODE_CANCELED];
    }

    #[DataProvider('givingBackStatuses')]
    public function testGivingAnOrderUpPutsBackOnlyWhatItsReturnsDidNot(string $statusCode): void
    {
        [$return, $pse, $line] = $this->acceptedReturn(ordered: 2.0, requested: 1.0);
        $this->receiveLine($return, $line, 1.0);

        self::assertSame(11.0, $this->stockOf($pse));

        $this->moveOrderTo($return->getOrder(), $statusCode);

        self::assertSame(12.0, $this->stockOf($pse), 'The unit the return put back does not go back a second time.');
    }

    #[DataProvider('givingBackStatuses')]
    public function testAReturnReceivedOnceTheOrderIsGivenUpRestocksNothing(string $statusCode): void
    {
        [$return, $pse, $line] = $this->acceptedReturn(ordered: 2.0, requested: 1.0);
        $this->moveOrderTo($return->getOrder(), $statusCode);

        self::assertSame(12.0, $this->stockOf($pse));

        $this->receiveLine($return, $line, 1.0);

        self::assertSame(12.0, $this->stockOf($pse), 'The status gave the whole line back already.');
    }

    public function testAUnitReceivedOnAGivenUpOrderStaysInStockWhenItIsPaidAgain(): void
    {
        [$return, $pse, $line] = $this->acceptedReturn(ordered: 2.0, requested: 1.0);
        $order = $return->getOrder();

        $this->moveOrderTo($order, OrderStatus::CODE_REFUNDED);
        $this->receiveLine($return, $line, 1.0);
        self::assertSame(12.0, $this->stockOf($pse));

        $this->moveOrderTo($order, OrderStatus::CODE_NOT_PAID);
        $this->moveOrderTo($order, OrderStatus::CODE_PAID);
        self::assertSame(11.0, $this->stockOf($pse), 'The unit that came back stays in stock.');

        $this->moveOrderTo($order, OrderStatus::CODE_REFUNDED);
        self::assertSame(12.0, $this->stockOf($pse));
    }

    public function testAnOrderPaidAgainTakesOnlyWhatTheStatusHadGivenBack(): void
    {
        [$return, $pse, $line] = $this->acceptedReturn(ordered: 3.0, requested: 1.0);
        $this->receiveLine($return, $line, 1.0);
        $order = $return->getOrder();

        $this->moveOrderTo($order, OrderStatus::CODE_REFUNDED);
        self::assertSame(13.0, $this->stockOf($pse));

        $this->moveOrderTo($order, OrderStatus::CODE_NOT_PAID);
        $this->moveOrderTo($order, OrderStatus::CODE_PAID);
        self::assertSame(11.0, $this->stockOf($pse), 'The unit that came back stays in stock.');

        $this->moveOrderTo($order, OrderStatus::CODE_REFUNDED);
        self::assertSame(13.0, $this->stockOf($pse));
    }

    /**
     * A shop that settles an exchange with a new parcel lets the line be returned again: what
     * comes back then is the replacement, which no return put back yet.
     */
    public function testTheReplacementOfAReturnedUnitGoesBackInStockWhenItIsReturnedInTurn(): void
    {
        ConfigQuery::write('order_return_cumulative_quantity', '0');
        [$return, $pse, $line] = $this->acceptedReturn(ordered: 1.0, requested: 1.0);
        $this->receiveLine($return, $line, 1.0);
        self::assertSame(11.0, $this->stockOf($pse));

        $order = $return->getOrder();
        $orderProduct = $line->getOrderProduct();
        $second = $this->openedReturn($order->getCustomer(), $order, $orderProduct, 1.0);
        $this->inStatus($second, OrderReturnStatus::CODE_ACCEPTED);
        $this->receiveLine($second, $second->getOrderReturnLines()->getFirst(), 1.0);
        self::assertSame(12.0, $this->stockOf($pse), 'The replacement is back too.');

        $this->moveOrderTo($order, OrderStatus::CODE_REFUNDED);
        self::assertSame(12.0, $this->stockOf($pse), 'Nothing of the order is left to give back.');
    }

    #[DataProvider('givingBackStatuses')]
    public function testGivingAnOrderUpDoesNotPutBackAUnitReceivedUnfitForSale(string $statusCode): void
    {
        [$return, $pse, $line] = $this->acceptedReturn(ordered: 2.0, requested: 1.0);
        $order = $return->getOrder();
        $this->receiveLine($return, $line, 1.0, resellable: false);
        self::assertSame(10.0, $this->stockOf($pse));

        $this->moveOrderTo($order, $statusCode);
        self::assertSame(11.0, $this->stockOf($pse), 'Only the unit that did not come back is given back.');

        $this->moveOrderTo($order, OrderStatus::CODE_NOT_PAID);
        $this->moveOrderTo($order, OrderStatus::CODE_PAID);
        self::assertSame(10.0, $this->stockOf($pse));

        $this->moveOrderTo($order, $statusCode);
        self::assertSame(11.0, $this->stockOf($pse));
    }

    #[DataProvider('givingBackStatuses')]
    public function testAUnitReceivedUnfitForSaleLeavesTheStockTheStatusHadPutItIn(string $statusCode): void
    {
        [$return, $pse, $line] = $this->acceptedReturn(ordered: 1.5, requested: 0.5);
        $order = $return->getOrder();
        $this->moveOrderTo($order, $statusCode);
        self::assertSame(11.5, $this->stockOf($pse));

        $this->receiveLine($return, $line, 0.5, resellable: false);
        self::assertSame(11.0, $this->stockOf($pse));

        $this->moveOrderTo($order, OrderStatus::CODE_NOT_PAID);
        $this->moveOrderTo($order, OrderStatus::CODE_PAID);
        self::assertSame(10.0, $this->stockOf($pse));

        $this->moveOrderTo($order, $statusCode);
        self::assertSame(11.0, $this->stockOf($pse));
    }

    /**
     * @return iterable<string, array{int, float}>
     */
    public static function stocksSoldOutSince(): iterable
    {
        yield 'refuses at zero' => [OutOfStockPolicy::Refuse->value, 0.0];
        yield 'sells below zero' => [OutOfStockPolicy::Unlimited->value, -1.0];
    }

    #[DataProvider('stocksSoldOutSince')]
    public function testAUnitUnfitForSaleTakesTheStockBelowZeroOnlyWhereTheArticleSellsThere(int $policy, float $expected): void
    {
        ConfigQuery::write('check_available_stock', '1');
        ConfigQuery::write('allow_negative_stock', '0');
        [$return, $pse, $line] = $this->acceptedReturn(ordered: 1.0, requested: 1.0);
        $this->moveOrderTo($return->getOrder(), OrderStatus::CODE_REFUNDED);
        $this->stockOf($pse);
        ProductSaleElementsQuery::create()->findPk($pse->getId())->setQuantity(0)->setOutOfStockPolicy($policy)->save();

        $this->receiveLine($return, $line, 1.0, resellable: false);

        self::assertSame($expected, $this->stockOf($pse));
    }

    /**
     * The shop that never restocks a return is not asked whether a unit is fit for sale.
     */
    public function testAShopThatNeverRestocksWritesNothingOff(): void
    {
        ConfigQuery::write('order_return_restock_mode', OrderReturnAction::RESTOCK_MODE_NEVER);
        [$return, $pse, $line] = $this->acceptedReturn(ordered: 2.0, requested: 1.0);
        $this->receiveLine($return, $line, 1.0, resellable: false);
        $this->moveOrderTo($return->getOrder(), OrderStatus::CODE_REFUNDED);

        self::assertSame(12.0, $this->stockOf($pse));
    }

    private function receiveLine(OrderReturn $return, OrderReturnLine $line, float $quantity, bool $resellable = true): void
    {
        $this->dispatch(
            (new OrderReturnEvent($return))->setReceivedLines([
                (int) $line->getId() => ['quantity' => $quantity, 'resellable' => $resellable],
            ]),
            TheliaEvents::ORDER_RETURN_RECEIVE,
        );
    }

    /**
     * @return array{OrderReturn, ProductSaleElements, OrderReturnLine}
     */
    private function acceptedReturn(float $ordered, float $requested, string $statusCode = OrderReturnStatus::CODE_ACCEPTED): array
    {
        $customer = $this->factory->customer($this->factory->customerTitle());
        $product = $this->factory->product(
            $this->factory->category(),
            $this->factory->taxRule(),
            $this->factory->currency(),
        );
        $pse = $this->factory->productSaleElement($product, ['quantity' => 10]);

        $order = $this->factory->order($customer, ['statusCode' => OrderStatus::CODE_PAID]);
        $orderProduct = $this->orderProduct($order, $pse, $ordered);

        $return = (new OrderReturn())
            ->setOrder($order)
            ->setCustomer($customer)
            ->setOrderReturnStatus(OrderReturnStatusQuery::create()->findOneByCode($statusCode));
        $return->save($this->getPropelConnection());

        $line = (new OrderReturnLine())
            ->setOrderReturn($return)
            ->setOrderProduct($orderProduct)
            ->setProductSaleElementsId((int) $pse->getId())
            ->setQuantity($requested)
            ->setQuantityReceived(0.0);
        $line->save($this->getPropelConnection());

        $return->clearOrderReturnLines();

        return [$return, $pse, $line];
    }

    private function orderProduct(Order $order, ?ProductSaleElements $pse, float $quantity, string $price = '10.000000'): OrderProductModel
    {
        $orderProduct = (new OrderProductModel())
            ->setOrderId((int) $order->getId())
            ->setProductRef('REF-'.uniqid())
            ->setProductSaleElementsRef((string) ($pse?->getRef() ?? 'PSE-'.uniqid()))
            ->setProductSaleElementsId((int) ($pse?->getId() ?? 1))
            ->setTitle('A returnable product')
            ->setQuantity($quantity)
            ->setQuantityDecimals(QuantityScale::fits($quantity, 0) ? 0 : 3)
            ->setPrice($price)
            ->setPromoPrice($price)
            ->setWasNew(1)
            ->setWasInPromo(0)
            ->setVirtual(0);
        $orderProduct->save($this->getPropelConnection());

        return $orderProduct;
    }

    private function stockOf(ProductSaleElements $pse): float
    {
        ProductSaleElementsTableMap::clearInstancePool();

        return (float) ProductSaleElementsQuery::create()
            ->findPk($pse->getId(), $this->getPropelConnection())
            ?->getQuantity();
    }
}
