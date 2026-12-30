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

namespace Thelia\Tests\Integration\Domain\Payment;

use PHPUnit\Framework\Attributes\DataProvider;
use Thelia\Core\Event\OrderReturn\OrderReturnEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Order\Enum\OrderStatusActionTrigger;
use Thelia\Domain\Order\StatusAction\Effect\AdjustStockAction;
use Thelia\Domain\Payment\Enum\RefundReason;
use Thelia\Domain\Payment\Service\PaymentRefundService;
use Thelia\Domain\Payment\Service\PaymentTransactionRecorder;
use Thelia\Domain\Shipping\DTO\ShipmentLine;
use Thelia\Domain\Shipping\Service\OrderShipmentManager;
use Thelia\Model\Map\OrderTableMap;
use Thelia\Model\Order;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderReturn;
use Thelia\Model\OrderReturnLine;
use Thelia\Model\OrderReturnStatus;
use Thelia\Model\OrderReturnStatusQuery;
use Thelia\Model\OrderShipment;
use Thelia\Model\OrderShipmentQuery;
use Thelia\Model\OrderStatus;
use Thelia\Model\OrderStatusAction;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Test\ActionIntegrationTestCase;
use Thelia\Tests\Support\Order\MovesOrders;

/**
 * A full refund moves the order to refunded by itself, whoever holds the goods: what never left
 * goes back in stock, what the buyer still has does not, and comes back with its return. A status
 * the merchant changes by hand puts everything back, as it always did.
 */
final class RefundedOrderStockTest extends ActionIntegrationTestCase
{
    use MovesOrders;

    private const float STOCK = 10.0;

    private Order $order;

    private OrderProduct $line;

    private ProductSaleElements $saleElements;

    protected function setUp(): void
    {
        parent::setUp();

        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), $this->factory->currency());
        $this->saleElements = $this->factory->productSaleElement($product, ['quantity' => self::STOCK]);
        // The units of the order already left the stock.
        $this->order = $this->factory->order(null, ['statusCode' => OrderStatus::CODE_PAID]);
        $this->line = $this->factory->orderProduct($this->order, ['productSaleElementsId' => $this->saleElements->getId(), 'quantity' => 5.0]);
        // Read again, as each request does: the instance that placed an order keeps no version of what it writes.
        OrderTableMap::clearInstancePool();
        $this->order = OrderQuery::create()->findPk($this->order->getId());
        $this->line = $this->order->getOrderProducts()->getFirst();
        $this->getService(PaymentTransactionRecorder::class)->recordCapture($this->order, 50.0, 'CAPTURE-'.$this->order->getId());
    }

    public function testAnOrderThatNeverLeftGoesBackInStock(): void
    {
        $this->refundEverything();

        self::assertSame(15.0, $this->stock());
    }

    public function testOnlyWhatNeverLeftGoesBackInStock(): void
    {
        $this->ship(3.0);

        $this->refundEverything();

        self::assertSame(12.0, $this->stock(), 'The three units shipped are still with the buyer.');
    }

    public function testAShipmentStillInTheWarehouseGoesBackInStock(): void
    {
        $manager = $this->getService(OrderShipmentManager::class);
        $manager->open($this->order, [new ShipmentLine((int) $this->line->getId(), 5.0)]);

        $this->refundEverything();

        self::assertSame(15.0, $this->stock());
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function sentOrders(): iterable
    {
        yield 'with its shipment' => [true];
        yield 'written sent without one' => [false];
    }

    #[DataProvider('sentOrders')]
    public function testASentOrderPutsNothingBack(bool $withItsShipment): void
    {
        $this->send($withItsShipment);

        $this->refundEverything();

        self::assertSame(self::STOCK, $this->stock());
    }

    public function testAReturnReceivedAfterTheRefundPutsItsUnitsBack(): void
    {
        $this->ship(3.0);
        $this->refundEverything();

        $this->receiveAReturnOf(2.0);
        self::assertSame(14.0, $this->stock());

        $this->receiveAReturnOf(1.0);
        self::assertSame(15.0, $this->stock());
    }

    public function testUnitsReturnedBeforeTheRefundAreNotCountedTwice(): void
    {
        $this->ship(3.0);
        $this->receiveAReturnOf(2.0);
        self::assertSame(12.0, $this->stock());

        $this->refundEverything();

        self::assertSame(14.0, $this->stock(), 'The two units that never left; the third one shipped is still with the buyer.');
    }

    public function testAUnitReturnedUnfitForSaleStaysOutOfTheStock(): void
    {
        $this->send();
        $this->receiveAReturnOf(1.0, resellable: false);

        $this->refundEverything();

        self::assertSame(self::STOCK, $this->stock());
    }

    #[DataProvider('sentOrders')]
    public function testAnOrderPaidAgainTakesOnlyWhatTheRefundPutBack(bool $withItsShipment): void
    {
        $this->send($withItsShipment);
        $this->refundEverything();

        $this->moveOrderTo($this->order, OrderStatus::CODE_NOT_PAID);
        $this->moveOrderTo($this->order, OrderStatus::CODE_PAID);

        self::assertSame(self::STOCK, $this->stock(), 'The units the buyer kept never came back: they are not taken twice.');
    }

    public function testAnOrderPaidAgainTakesTheUnitsThatHadNotLeft(): void
    {
        $this->ship(3.0);
        $this->refundEverything();

        $this->moveOrderTo($this->order, OrderStatus::CODE_NOT_PAID);
        $this->moveOrderTo($this->order, OrderStatus::CODE_PAID);

        self::assertSame(self::STOCK, $this->stock());
    }

    public function testAStatusChangedByHandPutsEverythingBack(): void
    {
        $this->send();

        $this->moveOrderTo($this->order, OrderStatus::CODE_REFUNDED);
        self::assertSame(15.0, $this->stock());

        $this->moveOrderTo($this->order, OrderStatus::CODE_NOT_PAID);
        $this->moveOrderTo($this->order, OrderStatus::CODE_PAID);
        self::assertSame(self::STOCK, $this->stock());
    }

    /** The merchant chose what this status does to the stock: that choice wins over the rule of the core. */
    #[DataProvider('sentOrders')]
    public function testAStockActionOnTheRefundedStatusPutsEverythingBack(bool $withItsShipment): void
    {
        $this->putTheStockBackOnRefund();
        $this->send($withItsShipment);

        $this->refundEverything();
        self::assertSame(15.0, $this->stock());

        $this->moveOrderTo($this->order, OrderStatus::CODE_NOT_PAID);
        $this->moveOrderTo($this->order, OrderStatus::CODE_PAID);
        self::assertSame(self::STOCK, $this->stock(), 'Paid again, the order takes what the action had put back.');
    }

    public function testAReturnReceivedAfterAStockActionPutEverythingBackAddsNothing(): void
    {
        $this->putTheStockBackOnRefund();
        $this->ship(3.0);
        $this->refundEverything();
        self::assertSame(15.0, $this->stock());

        $this->receiveAReturnOf(2.0);

        self::assertSame(15.0, $this->stock());
    }

    public function testAPackPutsBackTheComponentsThatNeverLeft(): void
    {
        $this->line->setQuantity(1.0)->setLineType(OrderProduct::LINE_TYPE_BUNDLE)->save($this->getPropelConnection());
        $component = $this->factory->orderProduct($this->order, ['productSaleElementsId' => $this->saleElements->getId(), 'quantity' => 4.0, 'lineType' => OrderProduct::LINE_TYPE_BUNDLE_COMPONENT]);
        $component->setParent((int) $this->line->getId())->save($this->getPropelConnection());
        $this->line = $component;
        $this->ship(1.0);

        $this->refundEverything();

        self::assertSame(13.0, $this->stock());
    }

    private function putTheStockBackOnRefund(): void
    {
        (new OrderStatusAction())
            ->setTriggerType(OrderStatusActionTrigger::ENTER->value)
            ->setToStatusId($this->orderStatus(OrderStatus::CODE_REFUNDED)->getId())
            ->setActionType(AdjustStockAction::getType())
            ->setDecodedPayload([AdjustStockAction::FIELD_OPERATION => AdjustStockAction::OPERATION_INCREASE])
            ->setPosition(1)
            ->setActive(true)
            ->save($this->getPropelConnection());
    }

    private function refundEverything(): void
    {
        $this->getService(PaymentRefundService::class)->recordOfflineRefund($this->order, 50.0, RefundReason::Returned);

        $this->order->reload();
        self::assertSame(OrderStatus::CODE_REFUNDED, $this->order->getOrderStatus()->getCode());
    }

    private function ship(float $quantity): OrderShipment
    {
        $manager = $this->getService(OrderShipmentManager::class);

        return $manager->ship($manager->open($this->order, [new ShipmentLine((int) $this->line->getId(), $quantity)]));
    }

    private function send(bool $withItsShipment = true): void
    {
        $this->moveOrderTo($this->order, OrderStatus::CODE_SENT);

        if (!$withItsShipment) {
            // An order an import or a module wrote as sent.
            OrderShipmentQuery::create()->filterByOrderId($this->order->getId())->delete($this->getPropelConnection());
        }
    }

    private function receiveAReturnOf(float $quantity, bool $resellable = true): void
    {
        $return = (new OrderReturn())
            ->setOrder($this->order)
            ->setCustomer($this->order->getCustomer())
            ->setOrderReturnStatus(OrderReturnStatusQuery::create()->findOneByCode(OrderReturnStatus::CODE_ACCEPTED));
        $return->save($this->getPropelConnection());
        $line = (new OrderReturnLine())
            ->setOrderReturn($return)
            ->setOrderProduct($this->line)
            ->setProductSaleElementsId((int) $this->saleElements->getId())
            ->setQuantity($quantity)
            ->setQuantityReceived(0.0);
        $line->save($this->getPropelConnection());
        $return->clearOrderReturnLines();

        $this->dispatch(
            (new OrderReturnEvent($return))->setReceivedLines([(int) $line->getId() => ['quantity' => $quantity, 'resellable' => $resellable]]),
            TheliaEvents::ORDER_RETURN_RECEIVE,
        );
    }

    private function stock(): float
    {
        return (float) ProductSaleElementsQuery::create()->filterById($this->saleElements->getId())->select(['Quantity'])->findOne($this->getPropelConnection());
    }
}
