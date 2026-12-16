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

namespace Thelia\Tests\Integration\Domain\Order;

use Thelia\Core\Event\Payment\ManageStockOnCreationEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Catalog\Stock\StockSettings;
use Thelia\Domain\Order\Enum\OrderHistoryEventType;
use Thelia\Domain\Order\Enum\OrderStatusActionTrigger;
use Thelia\Domain\Order\Service\OrderHistoryPurger;
use Thelia\Domain\Order\StatusAction\Effect\AdjustStockAction;
use Thelia\Domain\Order\StatusAction\OrderStatusActionRunner;
use Thelia\Exception\TheliaProcessException;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Event\OrderHistoryEvent;
use Thelia\Model\Order;
use Thelia\Model\OrderHistoryQuery;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderStatus;
use Thelia\Model\OrderStatusAction;
use Thelia\Model\Product;
use Thelia\Test\ActionIntegrationTestCase;
use Thelia\Tests\Support\Order\MovesOrders;
use Thelia\Tests\Support\Order\PlacesBundleOrders;

/**
 * A stock action fired by entering the status an order is placed in decides whether its stock
 * leaves when it is placed, whatever the payment module says, and the order keeps that decision
 * for every later status change. The orders are paid by cheque, whose module leaves the stock
 * for the payment.
 */
final class StockDecidedAtCreationTest extends ActionIntegrationTestCase
{
    use MovesOrders;
    use PlacesBundleOrders;

    /** @var array{string, callable}|null */
    private ?array $stockOnCreationListener = null;

    protected function setUp(): void
    {
        parent::setUp();

        ConfigQuery::write('check_available_stock', '1');
        ConfigQuery::write('allow_negative_stock', '0');
        ConfigQuery::write(StockSettings::RESERVATION_ENABLED, '0');
        ConfigQuery::resetCache();

        $listener = static function (ManageStockOnCreationEvent $event): void {
            $event->setManageStock(false);
        };
        $eventName = TheliaEvents::getModuleEvent(TheliaEvents::MODULE_PAYMENT_MANAGE_STOCK, 'Cheque');
        $this->dispatcher->addListener($eventName, $listener, -1024);
        $this->stockOnCreationListener = [$eventName, $listener];
    }

    protected function tearDown(): void
    {
        if (null !== $this->stockOnCreationListener) {
            $this->dispatcher->removeListener(...$this->stockOnCreationListener);
        }

        ConfigQuery::resetCache();
        parent::tearDown();
    }

    public function testAStockActionOnEnteringNotPaidTakesTheStockWhenTheOrderIsPlacedAndThePaymentTakesNothingMore(): void
    {
        $action = $this->takeOutOnEnteringNotPaid();
        [$order, $product] = $this->placedOrderOf(stock: 10, quantity: 3);

        self::assertSame(7.0, $this->stockOfProduct($product), 'The stock leaves when the order is placed.');
        self::assertSame(
            [['from' => null, 'to' => OrderStatus::CODE_NOT_PAID, 'stock' => 'decrease', 'stock_action_id' => $action->getId()]],
            $this->statusLinesOf($order),
            'The decision is kept with the order, with the action that took it.',
        );

        $this->moveOrderTo($order, OrderStatus::CODE_PAID);

        self::assertSame(7.0, $this->stockOfProduct($product), 'The payment does not take the stock a second time.');
    }

    public function testAnOrderWhoseStockAnActionTookWhenPlacedPutsItBackOnceWhenCancelled(): void
    {
        $this->takeOutOnEnteringNotPaid();
        [$order, $product] = $this->placedOrderOf(stock: 10, quantity: 3);
        self::assertSame(7.0, $this->stockOfProduct($product), 'Precondition: the stock left when the order was placed.');

        $this->moveOrderTo($order, OrderStatus::CODE_CANCELED);

        self::assertSame(10.0, $this->stockOfProduct($product), 'The stock taken when the order was placed comes back, once.');
    }

    public function testTheDecisionTakenWhenTheOrderWasPlacedOutlivesTheAction(): void
    {
        $action = $this->takeOutOnEnteringNotPaid();
        [$order, $product] = $this->placedOrderOf(stock: 10, quantity: 3);
        self::assertSame(7.0, $this->stockOfProduct($product), 'Precondition: the stock left when the order was placed.');

        // The shop then switches the action off, and takes the stock at payment instead: a stock
        // action on "Paid" takes out the stock of every order that did not take it when placed.
        $action->setActive(false)->save();
        $this->takeOutOnEntering(OrderStatus::CODE_PAID);
        $this->getService(OrderStatusActionRunner::class)->reset();
        $order = OrderQuery::create()->findPk($order->getId());
        self::assertNotNull($order);

        $this->moveOrderTo($order, OrderStatus::CODE_PAID);

        self::assertSame(7.0, $this->stockOfProduct($product), 'The order took its stock when placed, as its history says: the action on "Paid" does not take it again.');
    }

    public function testAStockActionLimitedToThePaymentModuleOfTheOrderTakesItsStockWhenItIsPlaced(): void
    {
        $action = $this->takeOutOnEnteringNotPaid([AdjustStockAction::FIELD_PAYMENT_MODULES => ['Cheque']]);
        [$order, $product] = $this->placedOrderOf(stock: 10, quantity: 3);

        self::assertSame(7.0, $this->stockOfProduct($product));
        self::assertSame(
            [['from' => null, 'to' => OrderStatus::CODE_NOT_PAID, 'stock' => 'decrease', 'stock_action_id' => $action->getId()]],
            $this->statusLinesOf($order),
        );
    }

    public function testTheHistoryPurgeKeepsTheStockDecisionOfAnOrderWaitingForItsPayment(): void
    {
        $this->takeOutOnEnteringNotPaid();
        [$order, $product] = $this->placedOrderOf(stock: 10, quantity: 3);
        self::assertSame(7.0, $this->stockOfProduct($product), 'Precondition: the stock left when the order was placed.');

        // The cheque takes forty days to arrive, and the shop keeps thirty days of history.
        OrderHistoryQuery::create()
            ->filterByOrderId($order->getId())
            ->update(['CreatedAt' => (new \DateTime())->modify('-40 days')]);
        $this->getService(OrderHistoryPurger::class)->purgeOrderHistory(30);

        $order = OrderQuery::create()->findPk($order->getId());
        self::assertNotNull($order);
        $this->moveOrderTo($order, OrderStatus::CODE_PAID);

        self::assertSame(7.0, $this->stockOfProduct($product), 'The decision outlives the retention period: the payment does not take the stock a second time.');
    }

    public function testADecisionLineThatCannotBeWrittenRefusesTheOrder(): void
    {
        $this->takeOutOnEnteringNotPaid();
        $listener = static function (OrderHistoryEvent $event): void {
            $event->stopPropagation();
        };
        $this->dispatcher->addListener(OrderHistoryEvent::PRE_INSERT, $listener, 1024);

        try {
            $this->placedOrderOf(stock: 10, quantity: 3);
            self::fail('An order whose stock decision is not kept would have its stock moved twice: it must be refused.');
        } catch (TheliaProcessException $refusal) {
            self::assertStringContainsString('stock decision', $refusal->getMessage());
        } finally {
            $this->dispatcher->removeListener(OrderHistoryEvent::PRE_INSERT, $listener);
        }
    }

    public function testAStockActionLimitedToAnotherPaymentModuleDecidesNothingWhenTheOrderIsPlaced(): void
    {
        $this->takeOutOnEnteringNotPaid([AdjustStockAction::FIELD_PAYMENT_MODULES => ['FreeOrder']]);
        [$order, $product] = $this->placedOrderOf(stock: 10, quantity: 3);

        self::assertSame(10.0, $this->stockOfProduct($product), 'The order paid by cheque leaves the stock for the payment, as its module says.');
        self::assertSame([], $this->statusLinesOf($order));

        $this->moveOrderTo($order, OrderStatus::CODE_PAID);

        self::assertSame(7.0, $this->stockOfProduct($product));
    }

    public function testWithoutStockActionThePaymentModuleStillDecidesWhenTheStockLeaves(): void
    {
        [$order, $product] = $this->placedOrderOf(stock: 10, quantity: 3);

        self::assertSame(10.0, $this->stockOfProduct($product));
        self::assertSame([], $this->statusLinesOf($order), 'Nothing is written for an order no action decided.');

        $this->moveOrderTo($order, OrderStatus::CODE_PAID);

        self::assertSame(7.0, $this->stockOfProduct($product));
    }

    /**
     * @param array<string, mixed> $limits
     */
    private function takeOutOnEnteringNotPaid(array $limits = []): OrderStatusAction
    {
        return $this->takeOutOnEntering(OrderStatus::CODE_NOT_PAID, $limits);
    }

    /**
     * @param array<string, mixed> $limits
     */
    private function takeOutOnEntering(string $statusCode, array $limits = []): OrderStatusAction
    {
        $action = (new OrderStatusAction())
            ->setTriggerType(OrderStatusActionTrigger::ENTER->value)
            ->setToStatusId($this->orderStatus($statusCode)->getId())
            ->setActionType(AdjustStockAction::getType())
            ->setDecodedPayload([AdjustStockAction::FIELD_OPERATION => AdjustStockAction::OPERATION_DECREASE] + $limits)
            ->setPosition(1)
            ->setActive(true);
        $action->save();

        return $action;
    }

    /**
     * @return array{0: Order, 1: Product}
     */
    private function placedOrderOf(int $stock, int $quantity): array
    {
        [$customer, $currency, $lang] = $this->aBuyer();
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), $currency, ['baseQuantity' => $stock]);
        $cart = $this->aCart($customer, $currency);
        $this->addSimpleLine($cart, $product, (float) $quantity);

        $order = $this->placeOrder($cart, $customer, $currency, $lang);

        return [$order, $product];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function statusLinesOf(Order $order): array
    {
        $lines = OrderHistoryQuery::create()
            ->filterByOrderId($order->getId())
            ->filterByEventType(OrderHistoryEventType::STATUS_CHANGED->value)
            ->orderById()
            ->find();

        $payloads = [];

        foreach ($lines as $line) {
            $payloads[] = $line->getDecodedPayload();
        }

        return $payloads;
    }
}
