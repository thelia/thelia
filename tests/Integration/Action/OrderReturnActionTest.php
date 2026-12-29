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
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Mailer\MailerInterface;
use Thelia\Action\OrderReturn as OrderReturnAction;
use Thelia\Core\Event\OrderReturn\OrderReturnEvent;
use Thelia\Core\Event\ProductSaleElement\LowStockReachedEvent;
use Thelia\Core\Event\ProductSaleElement\StockLevelChange;
use Thelia\Core\Event\ProductSaleElement\StockLevelChangedEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Template\Parser\ParserResolver;
use Thelia\Core\Template\TemplateHelperInterface;
use Thelia\Domain\Catalog\Stock\StockLevelAnnouncer;
use Thelia\Domain\OrderReturn\EventListener\SendOrderReturnStatusEmailListener;
use Thelia\Domain\OrderReturn\Exception\ReturnNotAllowedException;
use Thelia\Domain\OrderReturn\OrderReturnStateMachine;
use Thelia\Domain\OrderReturn\Service\OrderReturnComposer;
use Thelia\Domain\OrderReturn\Service\OrderReturnStatusEmailDispatcher;
use Thelia\Domain\OrderReturn\Service\RefundAmountCalculator;
use Thelia\Domain\OrderReturn\Service\ReturnEligibilityChecker;
use Thelia\Domain\OrderReturn\Service\StockIncrementer;
use Thelia\Domain\Purchasing\Margin\MarginCalculator;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Map\ProductSaleElementsTableMap;
use Thelia\Model\Order;
use Thelia\Model\OrderProduct as OrderProductModel;
use Thelia\Model\OrderReturn;
use Thelia\Model\OrderReturnLine;
use Thelia\Model\OrderReturnLineQuery;
use Thelia\Model\OrderReturnStatus;
use Thelia\Model\OrderReturnStatusQuery;
use Thelia\Model\OrderStatus;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Test\ActionIntegrationTestCase;
use Thelia\Test\RecordingMailerFactory;
use Thelia\Tests\Support\Stock\TestCallerTransaction;

/**
 * Drives a return through the state machine and checks the side effects the
 * merchant relies on: the reception restocks the resellable goods, recomputes
 * the refund, and an illegal transition is rejected.
 */
final class OrderReturnActionTest extends ActionIntegrationTestCase
{
    private ?RecordingMailerFactory $mailer = null;

    /** @var list<StockLevelChange> */
    private array $stockChanges = [];

    /** @var list<LowStockReachedEvent> */
    private array $lowStockSignals = [];

    /** @var array<string, \Closure> */
    private array $stockListeners = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->stockListeners = [
            TheliaEvents::PRODUCT_SALE_ELEMENTS_STOCK_CHANGED => function (StockLevelChangedEvent $event): void {
                $this->stockChanges = [...$this->stockChanges, ...$event->getChanges()];
            },
            TheliaEvents::PRODUCT_SALE_ELEMENTS_LOW_STOCK_REACHED => function (LowStockReachedEvent $event): void {
                $this->lowStockSignals[] = $event;
                // Stops the signal before the default e-mail listener.
                $event->stopPropagation();
            },
        ];

        foreach ($this->stockListeners as $eventName => $listener) {
            $this->dispatcher->addListener($eventName, $listener, 1000);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->stockListeners as $eventName => $listener) {
            $this->dispatcher->removeListener($eventName, $listener);
        }

        $this->getService(TestCallerTransaction::class)->reset();
        $this->getService(StockLevelAnnouncer::class)->reset();
        ConfigQuery::resetCache();
        OrderReturnStatusQuery::resetCache();

        parent::tearDown();
    }

    public function testReceivingARestocksTheResellableQuantity(): void
    {
        ConfigQuery::write('order_return_restock_mode', OrderReturnAction::RESTOCK_MODE_RESELLABLE);

        [$return, $pse] = $this->acceptedReturn(receivedQuantity: 2.0, resellable: true);

        $this->transition($return, OrderReturnStatus::CODE_RECEIVED);

        self::assertSame(
            OrderReturnStatus::CODE_RECEIVED,
            $return->getOrderReturnStatus()?->getCode(),
        );
        self::assertSame(12.0, $this->stockOf($pse));

        // Two units received at 10.00, no tax and no discount on this order:
        // any other number means the refund was computed on something else.
        self::assertSame(20.0, (float) $return->getRefundAmount());
    }

    /**
     * The stock goes up: the listeners of the stock levels hear of the change, and no low stock
     * signal follows a stock that rises.
     */
    public function testReceivingTellsWhatWentBackToTheStock(): void
    {
        $this->theTestIsNoCaller();
        ConfigQuery::write('order_return_restock_mode', OrderReturnAction::RESTOCK_MODE_RESELLABLE);
        [$return, $pse] = $this->acceptedReturn(receivedQuantity: 0.0, resellable: true);
        $pse->setLowStockThreshold(11.0)->save();
        $line = $return->getOrderReturnLines()->getFirst();

        $this->dispatch((new OrderReturnEvent($return))->setReceivedLines([
            (int) $line->getId() => ['quantity' => 2.0, 'condition' => 'as new', 'resellable' => true],
        ]), TheliaEvents::ORDER_RETURN_RECEIVE);

        self::assertEquals([new StockLevelChange((int) $pse->getId(), 10.0, 12.0)], $this->stockChanges);
        self::assertSame([], $this->lowStockSignals);
    }

    public function testMovingAReturnToReceivedTellsWhatWentBackToTheStock(): void
    {
        $this->theTestIsNoCaller();
        ConfigQuery::write('order_return_restock_mode', OrderReturnAction::RESTOCK_MODE_RESELLABLE);
        [$return, $pse] = $this->acceptedReturn(receivedQuantity: 2.0, resellable: true);

        $this->transition($return, OrderReturnStatus::CODE_RECEIVED);

        self::assertEquals([new StockLevelChange((int) $pse->getId(), 10.0, 12.0)], $this->stockChanges);
    }

    public function testAReturnThatRestocksNothingTellsNothing(): void
    {
        $this->theTestIsNoCaller();
        ConfigQuery::write('order_return_restock_mode', OrderReturnAction::RESTOCK_MODE_NEVER);
        [$return] = $this->acceptedReturn(receivedQuantity: 2.0, resellable: true);

        $this->transition($return, OrderReturnStatus::CODE_RECEIVED);

        self::assertSame([], $this->stockChanges);
    }

    /**
     * Inside the transaction of a caller nothing says the restocking will be kept: it is told when
     * that transaction is over.
     */
    public function testInsideTheTransactionOfACallerTheChangeWaitsForItsEnd(): void
    {
        ConfigQuery::write('order_return_restock_mode', OrderReturnAction::RESTOCK_MODE_RESELLABLE);
        [$return, $pse] = $this->acceptedReturn(receivedQuantity: 2.0, resellable: true);

        $this->transition($return, OrderReturnStatus::CODE_RECEIVED);

        self::assertSame([], $this->stockChanges);

        $this->theTestIsNoCaller();
        $this->getService(StockLevelAnnouncer::class)->flush();

        self::assertEquals([new StockLevelChange((int) $pse->getId(), 10.0, 12.0)], $this->stockChanges);
    }

    /**
     * Built without the shared announcer (a subclass, a module), the action still waits for the
     * transaction of its caller: nothing is told inside it, and the announcer it made is subscribed
     * to the end of the request, where it flushes.
     */
    public function testAnActionBuiltWithoutTheSharedAnnouncerWaitsForTheTransactionOfItsCaller(): void
    {
        ConfigQuery::write('order_return_restock_mode', OrderReturnAction::RESTOCK_MODE_RESELLABLE);
        [$return] = $this->acceptedReturn(receivedQuantity: 2.0, resellable: true);
        $told = [];
        $dispatcher = $this->recordingDispatcher();
        $dispatcher->addListener(TheliaEvents::PRODUCT_SALE_ELEMENTS_STOCK_CHANGED, static function (StockLevelChangedEvent $event) use (&$told): void {
            $told = [...$told, ...$event->getChanges()];
        });
        $target = OrderReturnStatusQuery::create()->findOneByCode(OrderReturnStatus::CODE_RECEIVED);

        $dispatcher->dispatch((new OrderReturnEvent($return))->setTargetStatusId((int) $target?->getId()), TheliaEvents::ORDER_RETURN_UPDATE_STATUS);

        self::assertSame([], $told, 'The test transaction stands for the one of a caller: nothing is told inside it.');
        self::assertTrue($dispatcher->hasListeners(KernelEvents::TERMINATE), 'The announcer made by the action flushes at the end of the request.');
    }

    public function testANonResellableLineIsNotRestockedInResellableMode(): void
    {
        ConfigQuery::write('order_return_restock_mode', OrderReturnAction::RESTOCK_MODE_RESELLABLE);

        [$return, $pse] = $this->acceptedReturn(receivedQuantity: 2.0, resellable: false);

        $this->transition($return, OrderReturnStatus::CODE_RECEIVED);

        self::assertSame(10.0, $this->stockOf($pse));
    }

    /**
     * The back office shows the box ticked and locked in this mode, and a locked box is not sent:
     * the line would read as kept out of the stock it went back to, and the margin keep its cost.
     */
    public function testALineRestockedByTheAutoModeIsRecordedAsResellable(): void
    {
        ConfigQuery::write('order_return_restock_mode', OrderReturnAction::RESTOCK_MODE_AUTO);
        [$return, $pse] = $this->acceptedReturn(receivedQuantity: 0.0, resellable: false);
        $line = $return->getOrderReturnLines()->getFirst();
        $line->getOrderProduct()->setUnitCost('4.000000')->save();

        $this->dispatch((new OrderReturnEvent($return))->setReceivedLines([
            (int) $line->getId() => ['quantity' => 2.0, 'resellable' => false],
        ]), TheliaEvents::ORDER_RETURN_RECEIVE);
        $this->transition($return, OrderReturnStatus::CODE_SETTLED);

        self::assertSame(12.0, $this->stockOf($pse));
        self::assertTrue((bool) OrderReturnLineQuery::create()->findPk($line->getId())?->getResellable());
        self::assertSame('4.000000', (new MarginCalculator())->forOrder((int) $return->getOrderId())->cost, 'The cost of the only article the customer kept.');
    }

    public function testTheNeverModeKeepsTheStockUntouched(): void
    {
        ConfigQuery::write('order_return_restock_mode', OrderReturnAction::RESTOCK_MODE_NEVER);

        [$return, $pse] = $this->acceptedReturn(receivedQuantity: 2.0, resellable: true);

        $this->transition($return, OrderReturnStatus::CODE_RECEIVED);

        self::assertSame(10.0, $this->stockOf($pse));
    }

    public function testAnIllegalTransitionIsRejected(): void
    {
        [$return] = $this->acceptedReturn(receivedQuantity: 0.0, resellable: false);

        // accepted -> settled is not an authorized edge.
        $this->expectException(ReturnNotAllowedException::class);
        $this->transition($return, OrderReturnStatus::CODE_SETTLED);
    }

    /**
     * The state machine is the contract the merchant screens and the API both
     * lean on. Testing the forbidden edges on the constant only proves the
     * table; what has to hold is that the action refuses them, under the row
     * lock it takes, whatever the caller.
     */
    #[DataProvider('forbiddenTransitions')]
    public function testAForbiddenTransitionIsRefusedByTheAction(string $from, string $to): void
    {
        [$return] = $this->returnInStatus($from);

        $this->expectException(ReturnNotAllowedException::class);
        $this->transition($return, $to);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function forbiddenTransitions(): iterable
    {
        yield 'requested -> received' => [OrderReturnStatus::CODE_REQUESTED, OrderReturnStatus::CODE_RECEIVED];
        yield 'requested -> settled' => [OrderReturnStatus::CODE_REQUESTED, OrderReturnStatus::CODE_SETTLED];
        yield 'info_awaited -> accepted' => [OrderReturnStatus::CODE_INFO_AWAITED, OrderReturnStatus::CODE_ACCEPTED];
        yield 'received -> accepted' => [OrderReturnStatus::CODE_RECEIVED, OrderReturnStatus::CODE_ACCEPTED];
        yield 'refused -> accepted' => [OrderReturnStatus::CODE_REFUSED, OrderReturnStatus::CODE_ACCEPTED];
        yield 'settled -> received' => [OrderReturnStatus::CODE_SETTLED, OrderReturnStatus::CODE_RECEIVED];
        yield 'expired -> received' => [OrderReturnStatus::CODE_EXPIRED, OrderReturnStatus::CODE_RECEIVED];
    }

    /**
     * The story asks for the customer to be told at every step. The mail is
     * dispatched by the transition itself, and what the core owes the template
     * is the set of variables below - the wording belongs to the theme.
     */
    public function testEveryStepOfTheCycleMailsTheCustomer(): void
    {
        [$return] = $this->returnInStatus(OrderReturnStatus::CODE_REQUESTED, receivedQuantity: 2.0, resellable: true);

        $this->recordedTransition($return, OrderReturnStatus::CODE_ACCEPTED);
        $this->recordedTransition($return, OrderReturnStatus::CODE_RECEIVED);
        $this->recordedTransition($return, OrderReturnStatus::CODE_SETTLED);

        $sent = $this->mailer->parametersOfMessagesSent('order_return_status_changed');

        self::assertCount(3, $sent, 'One mail is owed per status change.');
        self::assertSame(
            [
                OrderReturnStatus::CODE_ACCEPTED,
                OrderReturnStatus::CODE_RECEIVED,
                OrderReturnStatus::CODE_SETTLED,
            ],
            array_column($sent, 'status_code'),
        );
    }

    public function testTheStatusMailCarriesWhatTheTemplateNeeds(): void
    {
        [$return] = $this->returnInStatus(OrderReturnStatus::CODE_ACCEPTED, receivedQuantity: 2.0, resellable: true);

        $this->recordedTransition($return, OrderReturnStatus::CODE_RECEIVED);

        $sent = $this->mailer->parametersOfMessagesSent('order_return_status_changed');
        self::assertCount(1, $sent);

        self::assertSame($return->getId(), $sent[0]['return_id']);
        self::assertSame($return->getRef(), $sent[0]['return_ref']);
        self::assertSame($return->getOrderId(), $sent[0]['order_id']);
        self::assertSame($return->getOrder()?->getRef(), $sent[0]['order_ref']);
        self::assertSame(OrderReturnStatus::CODE_RECEIVED, $sent[0]['status_code']);
        self::assertNull($sent[0]['refusal_reason']);
    }

    /**
     * The only variable that is not always there: the reason a merchant refuses
     * a return, which the mail has to carry or the customer is told no without
     * being told why.
     */
    public function testTheRefusalMailCarriesTheReasonTheMerchantGave(): void
    {
        [$return] = $this->returnInStatus(OrderReturnStatus::CODE_REQUESTED);

        $this->recordedTransition($return, OrderReturnStatus::CODE_REFUSED, 'The item came back used.');

        $sent = $this->mailer->parametersOfMessagesSent('order_return_status_changed');
        self::assertCount(1, $sent);
        self::assertSame(OrderReturnStatus::CODE_REFUSED, $sent[0]['status_code']);
        self::assertSame('The item came back used.', $sent[0]['refusal_reason']);
    }

    /**
     * A request that expires unanswered and a parcel that never came both end expired: the
     * mail tells them apart by the status the return left.
     */
    public function testTheExpiryMailOfAnUnansweredRequestCarriesTheStatusItLeft(): void
    {
        [$return] = $this->returnInStatus(OrderReturnStatus::CODE_REQUESTED);

        $this->recordedTransition($return, OrderReturnStatus::CODE_EXPIRED);

        $sent = $this->mailer->parametersOfMessagesSent('order_return_status_changed');
        self::assertCount(1, $sent);
        self::assertSame(OrderReturnStatus::CODE_EXPIRED, $sent[0]['status_code']);
        self::assertSame(OrderReturnStatus::CODE_REQUESTED, $sent[0]['previous_status_code']);
    }

    /**
     * Opening and receiving go through their own events, and each owes the customer one
     * mail, no more: the mail is sent by a listener of its own, behind the one that does
     * the work, on the same event.
     */
    public function testOpeningAReturnMailsTheCustomerOnce(): void
    {
        ConfigQuery::write('order_return_enabled', '1');
        ConfigQuery::write('order_return_window_days', '14');

        $customer = $this->factory->customer($this->factory->customerTitle());
        $product = $this->factory->product(
            $this->factory->category(),
            $this->factory->taxRule(),
            $this->factory->currency(),
        );
        $pse = $this->factory->productSaleElement($product, ['quantity' => 10]);
        $order = $this->factory->order($customer, ['statusCode' => OrderStatus::CODE_PAID]);
        $orderProduct = $this->orderProduct($order, $pse, quantity: 3.0);

        $opened = (new OrderReturn())
            ->setOrder($order)
            ->setCustomer($customer)
            ->setCreatedByAdmin(true);
        $opened->addOrderReturnLine(
            (new OrderReturnLine())
                ->setOrderProduct($orderProduct)
                ->setQuantity(1.0),
        );

        $this->recordingDispatcher()->dispatch(new OrderReturnEvent($opened), TheliaEvents::ORDER_RETURN_CREATE);

        $sent = $this->mailer->parametersOfMessagesSent('order_return_status_changed');
        self::assertCount(1, $sent, 'Opening a return sends exactly one mail.');
        self::assertSame($opened->getRef(), $sent[0]['return_ref']);
    }

    public function testReceivingAReturnMailsTheCustomerOnce(): void
    {
        [$return] = $this->acceptedReturn(receivedQuantity: 0.0, resellable: true);
        $line = $return->getOrderReturnLines()->getFirst();

        $event = (new OrderReturnEvent($return))->setReceivedLines([
            (int) $line->getId() => ['quantity' => 2.0, 'condition' => 'as new', 'resellable' => true],
        ]);
        $this->recordingDispatcher()->dispatch($event, TheliaEvents::ORDER_RETURN_RECEIVE);

        $sent = $this->mailer->parametersOfMessagesSent('order_return_status_changed');
        self::assertCount(1, $sent, 'Pointing a reception sends exactly one mail.');
        self::assertSame($return->getRef(), $sent[0]['return_ref']);
    }

    /**
     * The mail leaves after the action has committed: a transition the state machine
     * refuses throws before any mail is owed.
     */
    public function testARefusedTransitionMailsNoOne(): void
    {
        [$return] = $this->returnInStatus(OrderReturnStatus::CODE_REQUESTED);

        try {
            $this->recordedTransition($return, OrderReturnStatus::CODE_SETTLED);
            self::fail('The transition requested -> settled must be refused.');
        } catch (ReturnNotAllowedException) {
        }

        self::assertCount(0, $this->mailer->parametersOfMessagesSent('order_return_status_changed'));
    }

    /**
     * Drives the transition through an action wired to a recording mailer, on a
     * dispatcher of its own so the mail the transition sends comes back here
     * rather than going out through the shop's.
     */
    private function recordedTransition(OrderReturn $return, string $toCode, ?string $refusalReason = null): void
    {
        $target = OrderReturnStatusQuery::create()->findOneByCode($toCode);

        $event = (new OrderReturnEvent($return))
            ->setTargetStatusId((int) $target?->getId())
            ->setRefusalReason($refusalReason);

        $this->recordingDispatcher()->dispatch($event, TheliaEvents::ORDER_RETURN_UPDATE_STATUS);
    }

    private function recordingDispatcher(): EventDispatcher
    {
        $this->mailer ??= new RecordingMailerFactory(
            $this->getService(TemplateHelperInterface::class),
            $this->getService(ParserResolver::class),
            $this->getService(MailerInterface::class),
        );

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new OrderReturnAction(
            $this->mailer,
            $this->getService(OrderReturnStateMachine::class),
            $this->getService(StockIncrementer::class),
            $this->getService(RefundAmountCalculator::class),
            $this->getService(ReturnEligibilityChecker::class),
            $this->getService(OrderReturnComposer::class),
        ));
        $statusEmailListener = new SendOrderReturnStatusEmailListener(new OrderReturnStatusEmailDispatcher($dispatcher));
        foreach ([TheliaEvents::ORDER_RETURN_CREATE, TheliaEvents::ORDER_RETURN_RECEIVE, TheliaEvents::ORDER_RETURN_UPDATE_STATUS] as $eventName) {
            $dispatcher->addListener($eventName, $statusEmailListener, 32);
        }

        return $dispatcher;
    }

    /** The transaction this test wraps itself in is not one of a caller. */
    private function theTestIsNoCaller(): void
    {
        $this->getService(TestCallerTransaction::class)->ignoreTheLevelsOpenOn($this->getPropelConnection());
    }

    private function transition(OrderReturn $return, string $toCode): void
    {
        $target = OrderReturnStatusQuery::create()->findOneByCode($toCode);

        $event = (new OrderReturnEvent($return))->setTargetStatusId((int) $target?->getId());

        $this->dispatch($event, TheliaEvents::ORDER_RETURN_UPDATE_STATUS);
    }

    /**
     * @return array{OrderReturn, ProductSaleElements}
     */
    private function acceptedReturn(float $receivedQuantity, bool $resellable): array
    {
        return $this->returnInStatus(OrderReturnStatus::CODE_ACCEPTED, $receivedQuantity, $resellable);
    }

    /**
     * @return array{OrderReturn, ProductSaleElements}
     */
    private function returnInStatus(string $statusCode, float $receivedQuantity = 0.0, bool $resellable = false): array
    {
        $customer = $this->factory->customer($this->factory->customerTitle());
        $product = $this->factory->product(
            $this->factory->category(),
            $this->factory->taxRule(),
            $this->factory->currency(),
        );
        $pse = $this->factory->productSaleElement($product, ['quantity' => 10]);

        $order = $this->factory->order($customer, ['statusCode' => OrderStatus::CODE_PAID]);
        $orderProduct = $this->orderProduct($order, $pse, quantity: 3.0);

        $status = OrderReturnStatusQuery::create()->findOneByCode($statusCode);

        $return = (new OrderReturn())
            ->setOrder($order)
            ->setCustomer($customer)
            ->setOrderReturnStatus($status);
        $return->save($this->getPropelConnection());

        (new OrderReturnLine())
            ->setOrderReturn($return)
            ->setOrderProduct($orderProduct)
            ->setProductSaleElementsId((int) $pse->getId())
            ->setQuantity(3.0)
            ->setQuantityReceived($receivedQuantity)
            ->setResellable($resellable)
            ->save($this->getPropelConnection());

        return [$return, $pse];
    }

    private function orderProduct(Order $order, ProductSaleElements $pse, float $quantity): OrderProductModel
    {
        $orderProduct = (new OrderProductModel())
            ->setOrderId((int) $order->getId())
            ->setProductRef('REF-'.uniqid())
            ->setProductSaleElementsRef((string) $pse->getRef())
            ->setProductSaleElementsId((int) $pse->getId())
            ->setTitle('A returnable product')
            ->setQuantity($quantity)
            ->setPrice('10.000000')
            ->setPromoPrice('10.000000')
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
