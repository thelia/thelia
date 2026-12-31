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

namespace Thelia\Tests\Integration\Domain\Purchasing;

use PHPUnit\Framework\Attributes\DataProvider;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Propel;
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\Event\Payment\ManageStockOnCreationEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Template\TemplateHelperInterface;
use Thelia\Domain\Catalog\Stock\OutOfStockPolicy;
use Thelia\Domain\Invoice\InvoiceRefAllocator;
use Thelia\Domain\Order\DTO\OrderEdit;
use Thelia\Domain\Order\Service\OrderEditor;
use Thelia\Domain\Purchasing\Enum\SupplierOrderAlert;
use Thelia\Domain\Purchasing\Enum\SupplierOrderState;
use Thelia\Domain\Purchasing\Enum\SupplierSendingMode;
use Thelia\Domain\Purchasing\Replenishment\OverstockCalculator;
use Thelia\Domain\Purchasing\Replenishment\OverstockRow;
use Thelia\Domain\Purchasing\Replenishment\ReplenishmentSettings;
use Thelia\Domain\Purchasing\SupplierOrder\Exception\SupplierOrderRefusedException;
use Thelia\Domain\Purchasing\SupplierOrder\SaleTriggeredSupplierOrders;
use Thelia\Domain\Purchasing\SupplierOrder\SaleTriggeredSupplierOrdersListener;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierAcknowledgement;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderReceiver;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderRefAllocator;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderService;
use Thelia\Domain\Sequence\GaplessSequenceGenerator;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Map\OrderProductTableMap;
use Thelia\Model\Map\OrderTableMap;
use Thelia\Model\Map\ProductSaleElementsSupplierTableMap;
use Thelia\Model\Map\SupplierOrderTableMap;
use Thelia\Model\Order;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderProductQuery;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderStatus;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Model\ProductSaleElementsSupplierQuery;
use Thelia\Model\Supplier;
use Thelia\Model\SupplierOrder;
use Thelia\Model\SupplierOrderLineQuery;
use Thelia\Model\SupplierOrderQuery;
use Thelia\Test\ActionIntegrationTestCase;
use Thelia\Tests\Support\Order\MovesOrders;
use Thelia\Tests\Support\Order\PlacesBundleOrders;
use Thelia\Tests\Support\Stock\TestCallerTransaction;

/**
 * The supplier orders a paid customer order creates, without a request: the way a payment module,
 * the back office, the API or a command moves an order.
 */
final class SaleTriggeredSupplierOrdersTest extends ActionIntegrationTestCase
{
    use MovesOrders;
    use PlacesBundleOrders;
    use PurchasingFixtures;

    /** @var array{0: string, 1: callable}|null */
    private ?array $stockOnCreationListener = null;

    protected function setUp(): void
    {
        parent::setUp();
        ConfigQuery::write('store_name', 'Acme Shop');
        ConfigQuery::write('store_email', 'shop@acme.example');
        ConfigQuery::resetCache();
        $this->getService(TestCallerTransaction::class)->ignoreTheLevelsOpenOn(Propel::getConnection(SupplierOrderTableMap::DATABASE_NAME));
        $this->stockIsManagedOnOrderCreation(false);
    }

    protected function tearDown(): void
    {
        if (null !== $this->stockOnCreationListener) {
            $this->dispatcher->removeListener(...$this->stockOnCreationListener);
        }

        $this->getService(TestCallerTransaction::class)->reset();
        $this->getService(SaleTriggeredSupplierOrdersListener::class)->reset();
        ConfigQuery::resetCache();

        parent::tearDown();
    }

    public function testAPaidOrderLeavesADraftWithTheArticleAndTheCustomerOrder(): void
    {
        $supplier = $this->supplier();
        $saleElements = $this->orderedFromSupplier($supplier, 0.0);
        $order = $this->orderOf([[$saleElements, 2.0]]);

        $this->moveOrderTo($order, OrderStatus::CODE_PAID);

        $supplierOrder = $this->onlySupplierOrderOf($order, $supplier);
        self::assertSame(SupplierOrderState::Draft->value, $supplierOrder->getState(), 'The manual mode leaves a draft.');
        self::assertSame([(int) $saleElements->getId() => 2.0], $this->linesOf($supplierOrder));
        self::assertNull($supplierOrder->getAlert());
    }

    public function testAnUnpaidOrderCreatesNothingAndASecondPaymentNoDuplicate(): void
    {
        $supplier = $this->supplier();
        $order = $this->orderOf([[$this->orderedFromSupplier($supplier, 0.0), 1.0]]);

        $this->moveOrderTo($order, OrderStatus::CODE_CANCELED);
        self::assertSame(0, SupplierOrderQuery::create()->filterByOrderId($order->getId())->count(), 'A cancelled order never paid orders nothing.');

        $order = $this->orderOf([[$this->orderedFromSupplier($supplier, 0.0), 1.0]]);
        $this->moveOrderTo($order, OrderStatus::CODE_PAID);
        $this->moveOrderTo($order, OrderStatus::CODE_NOT_PAID);
        $this->moveOrderTo($order, OrderStatus::CODE_PAID);
        $this->getService(SaleTriggeredSupplierOrders::class)->createFor($order);

        self::assertSame(1, SupplierOrderQuery::create()->filterByOrderId($order->getId())->count(), 'One supplier order per customer order and supplier.');
    }

    public function testTwoSuppliersGiveTwoOrdersAndAnArticleKeptInStockIsLeftOut(): void
    {
        $first = $this->supplier();
        $second = $this->supplier();
        $fromFirst = $this->orderedFromSupplier($first, 0.0);
        $fromSecond = $this->orderedFromSupplier($second, 0.0);
        $inStock = $this->saleElements($this->factory)[0];
        $inStock->setQuantity(50)->setOutOfStockPolicy(OutOfStockPolicy::Refuse->value)->save();
        $this->link($first, $inStock, ['isMain' => 1]);
        $order = $this->orderOf([[$fromFirst, 1.0], [$fromSecond, 4.0], [$inStock, 3.0]]);

        $this->moveOrderTo($order, OrderStatus::CODE_PAID);

        self::assertSame([(int) $fromFirst->getId() => 1.0], $this->linesOf($this->onlySupplierOrderOf($order, $first)));
        self::assertSame([(int) $fromSecond->getId() => 4.0], $this->linesOf($this->onlySupplierOrderOf($order, $second)));
    }

    public function testTwoInStockSoldByThreeOrderOneWhenThePaymentTakesTheStock(): void
    {
        $supplier = $this->supplier();
        $saleElements = $this->orderedFromSupplier($supplier, 2.0);
        $order = $this->orderOf([[$saleElements, 3.0]]);

        $this->moveOrderTo($order, OrderStatus::CODE_PAID);

        self::assertSame(-1.0, $this->stockOf($saleElements), 'The payment took the stock.');
        self::assertSame([(int) $saleElements->getId() => 1.0], $this->linesOf($this->onlySupplierOrderOf($order, $supplier)));
    }

    public function testTwoInStockSoldByThreeOrderOneWhenTheOrderTookTheStockAtItsCreation(): void
    {
        $this->stockIsManagedOnOrderCreation(true);
        $supplier = $this->supplier();
        // What the placement of the order left: 2 in stock, 3 sold.
        $saleElements = $this->orderedFromSupplier($supplier, -1.0);
        $order = $this->orderOf([[$saleElements, 3.0]]);

        $this->moveOrderTo($order, OrderStatus::CODE_PAID);

        self::assertSame(-1.0, $this->stockOf($saleElements), 'The stock was taken once, at the creation.');
        self::assertSame([(int) $saleElements->getId() => 1.0], $this->linesOf($this->onlySupplierOrderOf($order, $supplier)));
    }

    public function testTwoOrdersPaidAtTheSameTimeOnTwoInStockOrderWhatEachLacked(): void
    {
        $supplier = $this->supplier();
        $saleElements = $this->orderedFromSupplier($supplier, 2.0);
        $first = $this->orderOf([[$saleElements, 3.0]]);
        $second = $this->orderOf([[$saleElements, 3.0]]);

        // The second payment runs whole while the first is on its way, before the first took its units.
        $paidMeanwhile = false;
        $meanwhile = function (OrderEvent $event) use ($first, $second, &$paidMeanwhile): void {
            if (!$paidMeanwhile && (int) $event->getOrder()->getId() === (int) $first->getId()) {
                $paidMeanwhile = true;
                $this->moveOrderTo($second, OrderStatus::CODE_PAID);
            }
        };
        $this->dispatcher->addListener(TheliaEvents::ORDER_UPDATE_STATUS, $meanwhile, 150);

        try {
            $this->moveOrderTo($first, OrderStatus::CODE_PAID);
        } finally {
            $this->dispatcher->removeListener(TheliaEvents::ORDER_UPDATE_STATUS, $meanwhile);
        }

        self::assertSame(-4.0, $this->stockOf($saleElements));
        self::assertSame([(int) $saleElements->getId() => 1.0], $this->linesOf($this->onlySupplierOrderOf($second, $supplier)), 'The second found 2 and lacked 1.');
        self::assertSame([(int) $saleElements->getId() => 4.0], $this->linesOf($this->onlySupplierOrderOf($first, $supplier)), 'The first lacks 4: the draft of the second does not count.');
    }

    public function testADraftDoesNotCoverTheSecondSaleBelowTheMinimum(): void
    {
        [$saleElements, $first, $second, $supplier] = $this->twoSalesBelowTheMinimum();

        self::assertSame([(int) $saleElements->getId() => 10.0], $this->linesOf($this->onlySupplierOrderOf($first, $supplier)), 'One sold, ten at least.');
        self::assertSame([(int) $saleElements->getId() => 10.0], $this->linesOf($this->onlySupplierOrderOf($second, $supplier)), 'A draft is not sent: it does not cover the second sale.');
    }

    public function testTheTenSentCoverTheSecondSale(): void
    {
        [, $first, $second, $supplier] = $this->twoSalesBelowTheMinimum(true);

        self::assertSame(0, SupplierOrderQuery::create()->filterByOrderId($second->getId())->count(), 'The ten on their way cover the second sale.');
        self::assertSame(1, SupplierOrderQuery::create()->filterByOrderId($first->getId())->count());
    }

    /**
     * @return array{0: ProductSaleElements, 1: Order, 2: Order, 3: Supplier}
     */
    private function twoSalesBelowTheMinimum(bool $sendTheFirst = false): array
    {
        $supplier = $this->supplier();
        $saleElements = $this->saleElements($this->factory)[0];
        $this->link($supplier, $saleElements, ['isMain' => 1])->setMinimumQuantity(10.0)->save();
        $saleElements->setQuantity(0)->setOutOfStockPolicy(OutOfStockPolicy::OrderFromSupplier->value)->save();
        $first = $this->orderOf([[$saleElements, 1.0]]);
        $second = $this->orderOf([[$saleElements, 1.0]]);

        $this->moveOrderTo($first, OrderStatus::CODE_PAID);
        if ($sendTheFirst) {
            $this->getService(SupplierOrderService::class)->markSent((int) $this->onlySupplierOrderOf($first, $supplier)->getId(), new \DateTimeImmutable());
        }
        $this->moveOrderTo($second, OrderStatus::CODE_PAID);

        return [$saleElements, $first, $second, $supplier];
    }

    public function testTheNationalStockIsCountedNotTheOwnStockOfASaleUnit(): void
    {
        $supplier = $this->supplier();
        // Ten in the national stock, none in the shop of the sale unit.
        $saleElements = $this->orderedFromSupplier($supplier, 10.0);
        $saleUnit = $this->factory->saleUnit();
        $this->factory->saleUnitProductSaleElements($saleUnit, $saleElements, 0.0);

        $orderIds = [];

        foreach ([1, 2] as $sale) {
            $order = $this->orderOf([[$saleElements, 2.0]]);
            $order->setSaleUnitId($saleUnit->getId())->save();
            $this->moveOrderTo($order, OrderStatus::CODE_PAID);
            $orderIds[] = (int) $order->getId();
        }

        self::assertSame(10.0, $this->stockOf($saleElements), 'The sale unit sold from its own stock.');
        self::assertSame(0, SupplierOrderQuery::create()->filterByOrderId($orderIds, Criteria::IN)->count(), 'The national stock covers both sales: nothing ordered, twice nothing.');
    }

    public function testAPaymentAfterAReceptionOrdersNothing(): void
    {
        $this->stockIsManagedOnOrderCreation(true);
        $supplier = $this->supplier();
        // What the placement of the order left: none in stock, one sold.
        $saleElements = $this->orderedFromSupplier($supplier, -1.0);
        $order = $this->orderOf([[$saleElements, 1.0]]);
        // Five received before the payment.
        $saleElements->setQuantity(4.0)->save();

        $this->moveOrderTo($order, OrderStatus::CODE_PAID);

        self::assertSame(0, SupplierOrderQuery::create()->filterByOrderId($order->getId())->count(), 'The stock is back above zero when the order is paid.');
    }

    public function testACreationThatFailedIsDoneAgainAtTheNextPayment(): void
    {
        $supplier = $this->supplier();
        $saleElements = $this->orderedFromSupplier($supplier, 0.0);
        $order = $this->orderOf([[$saleElements, 2.0]]);
        // Every reference the next numbers give is taken: the draft cannot be written.
        ConfigQuery::write(SupplierOrderRefAllocator::CONFIG_FORMAT, 'TAKEN%d');
        ConfigQuery::resetCache();
        (new GaplessSequenceGenerator())->set(SupplierOrderRefAllocator::SEQUENCE_NAME, 0, Propel::getWriteConnection(SupplierOrderTableMap::DATABASE_NAME));

        foreach (range(1, 5) as $number) {
            (new SupplierOrder())->setRef('TAKEN'.$number)->setSupplierId((int) $supplier->getId())->setCurrencyId((int) $supplier->getCurrencyId())->setState(SupplierOrderState::Cancelled->value)->save();
        }

        $this->moveOrderTo($order, OrderStatus::CODE_PAID);
        self::assertSame(0, SupplierOrderQuery::create()->filterByOrderId($order->getId())->count(), 'Nothing written, the customer order paid all the same.');

        ConfigQuery::write(SupplierOrderRefAllocator::CONFIG_FORMAT, SupplierOrderRefAllocator::DEFAULT_FORMAT);
        ConfigQuery::resetCache();
        $this->moveOrderTo($order, OrderStatus::CODE_NOT_PAID);
        $this->moveOrderTo($order, OrderStatus::CODE_PAID);

        self::assertSame([(int) $saleElements->getId() => 2.0], $this->linesOf($this->onlySupplierOrderOf($order, $supplier)));
    }

    public function testAPaidOrderEditedOrdersWhatItsNewQuantityLacksOnTheSameDraft(): void
    {
        // A shop that numbers its invoices later: a paid order is still editable.
        ConfigQuery::write(InvoiceRefAllocator::CONFIG_ENABLED, '0');
        ConfigQuery::resetCache();
        $supplier = $this->supplier();
        $saleElements = $this->orderedFromSupplier($supplier, 0.0);
        $order = $this->orderOf([[$saleElements, 1.0]]);
        $this->moveOrderTo($order, OrderStatus::CODE_PAID);
        $line = OrderProductQuery::create()->filterByOrderId($order->getId())->findOne();

        $this->getService(OrderEditor::class)->edit(OrderQuery::create()->findPk($order->getId()), new OrderEdit(quantities: [(int) $line?->getId() => 3.0]));

        self::assertSame(-3.0, $this->stockOf($saleElements), 'The edit took the two more.');
        self::assertSame([(int) $saleElements->getId() => 3.0], $this->linesOf($this->onlySupplierOrderOf($order, $supplier)), 'The two more are added to the draft of the order.');
    }

    public function testAnOrderPaidAgainAfterItsCancellationOrdersAgain(): void
    {
        $supplier = $this->supplier();
        $saleElements = $this->orderedFromSupplier($supplier, 0.0);
        $order = $this->orderOf([[$saleElements, 2.0]]);
        $this->moveOrderTo($order, OrderStatus::CODE_PAID);
        $this->moveOrderTo($order, OrderStatus::CODE_CANCELED);

        $event = (new OrderEvent($order))->forceStatusTransition();
        $event->setStatus($this->orderStatus(OrderStatus::CODE_PAID)->getId());
        $this->dispatch($event, TheliaEvents::ORDER_UPDATE_STATUS);

        SupplierOrderTableMap::clearInstancePool();
        $states = SupplierOrderQuery::create()->filterByOrderId($order->getId())->orderById()->find()->getColumnValues('State');
        self::assertSame([SupplierOrderState::Cancelled->value, SupplierOrderState::Draft->value], $states);
        self::assertSame(1, SupplierOrderQuery::create()->filterByOrderId($order->getId())->filterByState(SupplierOrderState::Draft->value)->count());
    }

    public function testARefundedCustomerOrderCancelsItsDrafts(): void
    {
        $supplier = $this->supplier();
        $order = $this->orderOf([[$this->orderedFromSupplier($supplier, 0.0), 1.0]]);
        $this->moveOrderTo($order, OrderStatus::CODE_PAID);

        $event = (new OrderEvent($order))->forceStatusTransition();
        $event->setStatus($this->orderStatus(OrderStatus::CODE_REFUNDED)->getId());
        $this->dispatch($event, TheliaEvents::ORDER_UPDATE_STATUS);

        self::assertSame(SupplierOrderState::Cancelled->value, $this->onlySupplierOrderOf($order, $supplier)->getState());
    }

    public function testASupplierSetAsideSinceTheModeWasChosenStillGetsTheDraftFlagged(): void
    {
        $supplier = $this->supplier();
        $saleElements = $this->orderedFromSupplier($supplier, 0.0);
        ProductSaleElementsSupplierQuery::create()->filterByProductSaleElementsId($saleElements->getId())->update(['DoNotReorder' => 1]);
        $order = $this->orderOf([[$saleElements, 1.0]]);

        $this->moveOrderTo($order, OrderStatus::CODE_PAID);

        $draft = $this->onlySupplierOrderOf($order, $supplier);
        self::assertSame(SupplierOrderAlert::SupplierInactive->value, $draft->getAlert(), 'Told to the merchant, never only logged.');
        self::assertSame([(int) $saleElements->getId() => 1.0], $this->linesOf($draft));
    }

    public function testADraftWhoseLineFailsIsNotWrittenAtAll(): void
    {
        $supplier = $this->supplier();
        [$first, $second] = $this->saleElements($this->factory, 2);
        $order = $this->orderOf([[$first, 1.0], [$second, 1.0]]);

        try {
            $this->getService(SupplierOrderService::class)->createDraftWithLines(
                (int) $supplier->getId(),
                (int) $order->getId(),
                static fn (): array => [(int) $first->getId() => 1.0, (int) $second->getId() => \INF],
                'en_US',
            );
            self::fail('A line that cannot be written refuses the draft.');
        } catch (SupplierOrderRefusedException) {
        }

        self::assertSame(0, SupplierOrderQuery::create()->filterByOrderId($order->getId())->count(), 'No draft left without its lines.');
    }

    public function testAnOrderTheStockCoversOrdersNothing(): void
    {
        $supplier = $this->supplier();
        $order = $this->orderOf([[$this->orderedFromSupplier($supplier, 5.0), 3.0]]);

        $this->moveOrderTo($order, OrderStatus::CODE_PAID);

        self::assertSame(0, SupplierOrderQuery::create()->filterByOrderId($order->getId())->count());
    }

    public function testTheQuantityFollowsTheMinimumAndThePackOfTheSupplier(): void
    {
        $supplier = $this->supplier();
        $saleElements = $this->orderedFromSupplier($supplier, 0.0);
        ProductSaleElementsSupplierQuery::create()->filterBySupplierId($supplier->getId())->filterByProductSaleElementsId($saleElements->getId())->update(['MinimumQuantity' => 5.0, 'PackQuantity' => 6.0]);
        $order = $this->orderOf([[$saleElements, 1.0]]);

        $this->moveOrderTo($order, OrderStatus::CODE_PAID);

        self::assertSame([(int) $saleElements->getId() => 6.0], $this->linesOf($this->onlySupplierOrderOf($order, $supplier)));
    }

    public function testTheComponentsOfAPackAreOrderedAndThePackLineIsNot(): void
    {
        $supplier = $this->supplier();
        $component = $this->orderedFromSupplier($supplier, 0.0);
        $pack = $this->orderedFromSupplier($supplier, 0.0);
        $order = $this->orderOf([[$pack, 1.0, OrderProduct::LINE_TYPE_BUNDLE], [$component, 2.0, OrderProduct::LINE_TYPE_BUNDLE_COMPONENT]]);

        $this->moveOrderTo($order, OrderStatus::CODE_PAID);

        self::assertSame([(int) $component->getId() => 2.0], $this->linesOf($this->onlySupplierOrderOf($order, $supplier)));
    }

    public function testAFailedSendingLeavesTheDraftFlaggedAndTheCustomerOrderPaid(): void
    {
        $supplier = $this->supplier();
        // Automatic, with no order address: the e-mail cannot leave.
        $supplier->setSendingMode(SupplierSendingMode::Automatic->value)->setOrderEmail(null)->save();
        $order = $this->orderOf([[$this->orderedFromSupplier($supplier, 0.0), 1.0]]);

        $this->moveOrderTo($order, OrderStatus::CODE_PAID);

        $supplierOrder = $this->onlySupplierOrderOf($order, $supplier);
        self::assertSame(SupplierOrderState::Draft->value, $supplierOrder->getState());
        self::assertSame(SupplierOrderAlert::SendFailed->value, $supplierOrder->getAlert());
        self::assertTrue(OrderQuery::create()->findPk($order->getId())?->isPaid(false), 'The customer order is paid whatever the supplier order.');

        $this->getService(SupplierOrderService::class)->markSent((int) $supplierOrder->getId(), new \DateTimeImmutable());
        self::assertNull(SupplierOrderQuery::create()->findPk($supplierOrder->getId())?->getAlert(), 'Sent another way, the alert is settled.');
    }

    public function testTheAutomaticModeSendsTheOrderAtOnce(): void
    {
        $this->skipWithoutTheTemplates();
        $supplier = $this->supplier();
        $supplier->setSendingMode(SupplierSendingMode::Automatic->value)->setOrderEmail('achats@martin.example')->save();
        $order = $this->orderOf([[$this->orderedFromSupplier($supplier, 0.0), 1.0]]);

        $this->moveOrderTo($order, OrderStatus::CODE_PAID);

        $supplierOrder = $this->onlySupplierOrderOf($order, $supplier);
        self::assertSame(SupplierOrderState::Sent->value, $supplierOrder->getState());
        self::assertNull($supplierOrder->getAlert());
    }

    public function testAnInactiveSupplierReceivesNothingAndTheDraftIsFlagged(): void
    {
        $supplier = $this->supplier();
        $saleElements = $this->orderedFromSupplier($supplier, 0.0);
        $supplier->setActive(0)->setSendingMode(SupplierSendingMode::Automatic->value)->setOrderEmail('achats@martin.example')->save();
        $order = $this->orderOf([[$saleElements, 1.0]]);

        $this->moveOrderTo($order, OrderStatus::CODE_PAID);

        $supplierOrder = $this->onlySupplierOrderOf($order, $supplier);
        self::assertSame(SupplierOrderState::Draft->value, $supplierOrder->getState());
        self::assertSame(SupplierOrderAlert::SupplierInactive->value, $supplierOrder->getAlert());
    }

    public function testACancelledCustomerOrderCancelsItsDraftsAndFlagsWhatWasSent(): void
    {
        $drafted = $this->supplier();
        $sent = $this->supplier();
        $order = $this->orderOf([[$this->orderedFromSupplier($drafted, 0.0), 1.0], [$this->orderedFromSupplier($sent, 0.0), 1.0]]);
        $this->moveOrderTo($order, OrderStatus::CODE_PAID);
        $this->getService(SupplierOrderService::class)->markSent((int) $this->onlySupplierOrderOf($order, $sent)->getId(), new \DateTimeImmutable());

        $this->moveOrderTo($order, OrderStatus::CODE_CANCELED);

        self::assertSame(SupplierOrderState::Cancelled->value, $this->onlySupplierOrderOf($order, $drafted)->getState());
        $flagged = $this->onlySupplierOrderOf($order, $sent);
        self::assertSame(SupplierOrderState::Sent->value, $flagged->getState(), 'The shop tells the supplier, not the core.');
        self::assertSame(SupplierOrderAlert::SourceOrderCancelled->value, $flagged->getAlert());

        $this->getService(SupplierOrderService::class)->cancel((int) $flagged->getId());
        self::assertNull(SupplierOrderQuery::create()->findPk($flagged->getId())?->getAlert(), 'Cancelled at last, nothing is left to look at.');
    }

    public function testAPaymentInsideTheTransactionOfACallerOrdersOnceItIsCommittedAndNeverWhenRolledBack(): void
    {
        $supplier = $this->supplier();
        $listener = $this->getService(SaleTriggeredSupplierOrdersListener::class);
        $connection = Propel::getConnection(SupplierOrderTableMap::DATABASE_NAME);

        $rolledBack = $this->orderOf([[$this->orderedFromSupplier($supplier, 0.0), 1.0]]);
        $connection->beginTransaction();
        $this->moveOrderTo($rolledBack, OrderStatus::CODE_PAID);
        $listener->flush();
        self::assertSame(0, SupplierOrderQuery::create()->filterByOrderId($rolledBack->getId())->count(), 'Nothing while the caller may still give up.');
        // What a rollback of the caller leaves: the order is not paid. The test transaction cannot
        // really roll a nested level back, so the status is put back by hand.
        OrderQuery::create()->filterById($rolledBack->getId())->update(['StatusId' => $this->orderStatus(OrderStatus::CODE_NOT_PAID)->getId()]);
        OrderTableMap::clearInstancePool();
        $connection->commit();
        $listener->flush();
        self::assertSame(0, SupplierOrderQuery::create()->filterByOrderId($rolledBack->getId())->count(), 'A payment rolled back orders nothing.');

        $committed = $this->orderOf([[$this->orderedFromSupplier($supplier, 0.0), 2.0]]);
        $connection->beginTransaction();
        $this->moveOrderTo($committed, OrderStatus::CODE_PAID);
        $connection->commit();
        $listener->flush();
        self::assertCount(1, $this->linesOf($this->onlySupplierOrderOf($committed, $supplier)));
    }

    public function testAnAutomaticSupplierMarkedNotToReorderFromKeepsTheFlaggedDraft(): void
    {
        $this->skipWithoutTheTemplates();
        $supplier = $this->supplier();
        $supplier->setSendingMode(SupplierSendingMode::Automatic->value)->setOrderEmail('achats@martin.example')->save();
        $saleElements = $this->orderedFromSupplier($supplier, 0.0);
        ProductSaleElementsSupplierQuery::create()->filterByProductSaleElementsId($saleElements->getId())->update(['DoNotReorder' => 1]);
        $order = $this->orderOf([[$saleElements, 1.0]]);

        $this->moveOrderTo($order, OrderStatus::CODE_PAID);

        $supplierOrder = $this->onlySupplierOrderOf($order, $supplier);
        self::assertSame(SupplierOrderState::Draft->value, $supplierOrder->getState(), 'A link marked not to reorder from is not sent automatically.');
        self::assertSame(SupplierOrderAlert::SupplierInactive->value, $supplierOrder->getAlert());
    }

    public function testCancellingAnOrderKeepsWhatAnotherPaidOrderStillLacks(): void
    {
        $supplier = $this->supplier();
        $saleElements = $this->orderedFromSupplier($supplier, 0.0);
        ProductSaleElementsSupplierQuery::create()->filterBySupplierId($supplier->getId())->filterByProductSaleElementsId($saleElements->getId())->update(['PackQuantity' => 6.0]);
        $first = $this->orderOf([[$saleElements, 1.0]]);
        $second = $this->orderOf([[$saleElements, 1.0]]);
        $this->moveOrderTo($first, OrderStatus::CODE_PAID);
        $this->moveOrderTo($second, OrderStatus::CODE_PAID);
        self::assertSame(1, SupplierOrderQuery::create()->filterByOrderId($second->getId())->count(), 'precondition: a draft of 6 for the second too');

        $this->moveOrderTo($first, OrderStatus::CODE_CANCELED);

        SupplierOrderTableMap::clearInstancePool();
        $open = 0.0;
        foreach (SupplierOrderLineQuery::create()->filterByProductSaleElementsId($saleElements->getId())->useSupplierOrderQuery()->filterByState(SupplierOrderState::Cancelled->value, Criteria::NOT_EQUAL)->endUse()->find() as $line) {
            $open += (float) $line->getQuantity();
        }
        $pse = ProductSaleElementsQuery::create()->findPk($saleElements->getId());
        self::assertSame(-1.0, (float) $pse->getQuantity());
        self::assertSame(12.0, $open, 'the paid second order still lacks one: the pack of 6 of each order stays ordered');
    }

    public function testADraftOfAnotherCustomerOrderOfTheSameSupplierIsNotDeductedAndTheWholeQuantityIsOrdered(): void
    {
        $supplier = $this->supplier();
        $saleElements = $this->orderedFromSupplier($supplier, 0.0);
        $other = $this->orderOf([[$saleElements, 2.0]]);
        $this->draftFor($supplier, $other, $saleElements, 2.0);
        $order = $this->orderOf([[$saleElements, 3.0]]);

        $this->moveOrderTo($order, OrderStatus::CODE_PAID);

        self::assertSame([(int) $saleElements->getId() => 3.0], $this->linesOf($this->onlySupplierOrderOf($order, $supplier)), 'Sold 3, 2 in the draft of another order: a draft is not deducted, the whole 3 is ordered.');
    }

    public function testWhatFiveAlreadySentCoverIsNotOrderedAgain(): void
    {
        $supplier = $this->supplier();
        $saleElements = $this->orderedFromSupplier($supplier, 0.0);
        $other = $this->orderOf([[$saleElements, 5.0]]);
        $sent = $this->draftFor($supplier, $other, $saleElements, 5.0);
        $this->getService(SupplierOrderService::class)->markSent((int) $sent->getId(), new \DateTimeImmutable());
        $order = $this->orderOf([[$saleElements, 8.0]]);

        $this->moveOrderTo($order, OrderStatus::CODE_PAID);

        self::assertSame([(int) $saleElements->getId() => 3.0], $this->linesOf($this->onlySupplierOrderOf($order, $supplier)), 'Sold 8, 5 sent: only the 3 not covered.');
    }

    public function testASecondPassAfterAnEditDoesNotDoubleTheLine(): void
    {
        ConfigQuery::write(InvoiceRefAllocator::CONFIG_ENABLED, '0');
        ConfigQuery::resetCache();
        $supplier = $this->supplier();
        $saleElements = $this->orderedFromSupplier($supplier, 0.0);
        $order = $this->orderOf([[$saleElements, 1.0]]);
        $this->moveOrderTo($order, OrderStatus::CODE_PAID);
        $line = OrderProductQuery::create()->filterByOrderId($order->getId())->findOne();
        $editor = $this->getService(OrderEditor::class);

        $editor->edit(OrderQuery::create()->findPk($order->getId()), new OrderEdit(quantities: [(int) $line?->getId() => 3.0]));
        $this->getService(SaleTriggeredSupplierOrders::class)->createFor(OrderQuery::create()->findPk($order->getId()));

        self::assertSame([(int) $saleElements->getId() => 3.0], $this->linesOf($this->onlySupplierOrderOf($order, $supplier)));
    }

    /**
     * @return iterable<string, array{0: bool}>
     */
    public static function theDraftOfTheFirstOrderIsOpenOrSent(): iterable
    {
        yield 'draft' => [false];
        yield 'sent' => [true];
    }

    #[DataProvider('theDraftOfTheFirstOrderIsOpenOrSent')]
    public function testARecallOfTheFirstOrderOrdersWhatTheStockStillLacks(bool $firstIsSent): void
    {
        ConfigQuery::write(InvoiceRefAllocator::CONFIG_ENABLED, '0');
        ConfigQuery::resetCache();
        $supplier = $this->supplier();
        $saleElements = $this->orderedFromSupplier($supplier, 0.0);
        $first = $this->orderOf([[$saleElements, 3.0]]);
        $second = $this->orderOf([[$saleElements, 5.0]]);
        $this->moveOrderTo($first, OrderStatus::CODE_PAID);
        $this->moveOrderTo($second, OrderStatus::CODE_PAID);
        $firstDraft = $this->onlySupplierOrderOf($first, $supplier);

        self::assertSame([(int) $saleElements->getId() => 8.0], $this->linesOf($this->onlySupplierOrderOf($second, $supplier)), 'The draft of the second is 8: accepted effect, a draft of another order is not deducted (grouping is #634).');

        if ($firstIsSent) {
            $this->getService(SupplierOrderService::class)->markSent((int) $firstDraft->getId(), new \DateTimeImmutable());
        }

        $this->getService(SaleTriggeredSupplierOrders::class)->createFor(OrderQuery::create()->findPk($first->getId()));

        self::assertSame(8.0, $this->orderedFor($first), 'A recall of the first orders what the stock still lacks: its 3 and the 5 of the second, whether its draft is open or sent (grouping is #634).');
    }

    public function testAPieceArticleWithAFractionalStockIsOrderedInWholePieces(): void
    {
        $supplier = $this->supplier();
        $saleElements = $this->orderedFromSupplier($supplier, 0.75);
        $order = $this->orderOf([[$saleElements, 1.0]]);

        $this->moveOrderTo($order, OrderStatus::CODE_PAID);

        self::assertSame(-0.25, $this->stockOf($saleElements));
        self::assertSame([(int) $saleElements->getId() => 1.0], $this->linesOf($this->onlySupplierOrderOf($order, $supplier)));
    }

    public function testCancellingCutsTheDraftOfAPieceArticleWithAFractionalStockInWholePieces(): void
    {
        $supplier = $this->supplier();
        $saleElements = $this->orderedFromSupplier($supplier, 0.5);
        $first = $this->orderOf([[$saleElements, 3.0]]);
        $second = $this->orderOf([[$saleElements, 2.0]]);
        $this->moveOrderTo($first, OrderStatus::CODE_PAID);
        $this->moveOrderTo($second, OrderStatus::CODE_PAID);

        $this->moveOrderTo($first, OrderStatus::CODE_CANCELED);

        self::assertSame(-1.5, $this->stockOf($saleElements));
        self::assertSame([(int) $saleElements->getId() => 2.0], $this->linesOf($this->onlySupplierOrderOf($first, $supplier)));
    }

    public function testCancellingAnOrderKeepsTheLinesTheMerchantAddedToItsDraft(): void
    {
        $supplier = $this->supplier();
        $sold = $this->orderedFromSupplier($supplier, 0.0);
        $added = $this->orderedFromSupplier($supplier, 0.0);
        $order = $this->orderOf([[$sold, 1.0]]);
        $this->moveOrderTo($order, OrderStatus::CODE_PAID);
        $draft = $this->onlySupplierOrderOf($order, $supplier);
        $this->getService(SupplierOrderService::class)->addLine((int) $draft->getId(), (int) $added->getId(), 40.0, 'en_US');

        $this->moveOrderTo($order, OrderStatus::CODE_CANCELED);

        $draft = $this->onlySupplierOrderOf($order, $supplier);
        self::assertSame(SupplierOrderState::Draft->value, $draft->getState(), 'The merchant still orders what they added.');
        self::assertSame([(int) $added->getId() => 40.0], $this->linesOf($draft));
    }

    public function testADraftKeptForAnotherOrderIsGivenUpWhenThatOrderIsCancelledToo(): void
    {
        $supplier = $this->supplier();
        $saleElements = $this->orderedFromSupplier($supplier, 0.0);
        $first = $this->orderOf([[$saleElements, 1.0]]);
        $second = $this->orderOf([[$saleElements, 1.0]]);
        $this->moveOrderTo($first, OrderStatus::CODE_PAID);
        $this->moveOrderTo($second, OrderStatus::CODE_PAID);
        $this->moveOrderTo($second, OrderStatus::CODE_CANCELED);
        self::assertSame([(int) $saleElements->getId() => 1.0], $this->linesOf($this->onlySupplierOrderOf($second, $supplier)), 'precondition: kept for the first order');

        $this->moveOrderTo($first, OrderStatus::CODE_CANCELED);

        self::assertSame(0.0, $this->stockOf($saleElements));
        self::assertSame(SupplierOrderState::Cancelled->value, $this->onlySupplierOrderOf($first, $supplier)->getState());
        self::assertSame(SupplierOrderState::Cancelled->value, $this->onlySupplierOrderOf($second, $supplier)->getState(), 'Nothing is short any more: no draft left open.');
    }

    public function testARefundAfterTheGoodsWereReceivedLeavesNoAlert(): void
    {
        $supplier = $this->supplier();
        $order = $this->orderOf([[$this->orderedFromSupplier($supplier, 0.0), 1.0]]);
        $this->moveOrderTo($order, OrderStatus::CODE_PAID);
        $supplierOrderId = (int) $this->onlySupplierOrderOf($order, $supplier)->getId();
        $this->getService(SupplierOrderService::class)->markSent($supplierOrderId, new \DateTimeImmutable());
        $this->getService(SupplierOrderReceiver::class)->receiveAll($supplierOrderId, null);

        $event = (new OrderEvent($order))->forceStatusTransition();
        $event->setStatus($this->orderStatus(OrderStatus::CODE_REFUNDED)->getId());
        $this->dispatch($event, TheliaEvents::ORDER_UPDATE_STATUS);

        $received = $this->onlySupplierOrderOf($order, $supplier);
        self::assertSame(SupplierOrderState::Received->value, $received->getState());
        self::assertNull($received->getAlert(), 'A received order can neither be cancelled nor closed.');
    }

    public function testTheCancelledAlertGoesOnceTheGoodsAreInOrTheCustomerOrderIsPaidAgain(): void
    {
        $supplier = $this->supplier();
        $sales = [];

        foreach (['received', 'paid again'] as $case) {
            $order = $this->orderOf([[$this->orderedFromSupplier($supplier, 0.0), 1.0]]);
            $this->moveOrderTo($order, OrderStatus::CODE_PAID);
            $this->getService(SupplierOrderService::class)->markSent((int) $this->onlySupplierOrderOf($order, $supplier)->getId(), new \DateTimeImmutable());
            $this->moveOrderTo($order, OrderStatus::CODE_CANCELED);
            self::assertSame(SupplierOrderAlert::SourceOrderCancelled->value, $this->onlySupplierOrderOf($order, $supplier)->getAlert(), $case);
            $sales[$case] = $order;
        }

        $this->getService(SupplierOrderReceiver::class)->receiveAll((int) $this->onlySupplierOrderOf($sales['received'], $supplier)->getId(), null);
        $event = (new OrderEvent($sales['paid again']))->forceStatusTransition();
        $event->setStatus($this->orderStatus(OrderStatus::CODE_PAID)->getId());
        $this->dispatch($event, TheliaEvents::ORDER_UPDATE_STATUS);

        self::assertNull($this->onlySupplierOrderOf($sales['received'], $supplier)->getAlert());
        self::assertNull($this->onlySupplierOrderOf($sales['paid again'], $supplier)->getAlert());
    }

    public function testAPaidOrderLoweredCutsItsDraftToWhatIsStillShort(): void
    {
        ConfigQuery::write(InvoiceRefAllocator::CONFIG_ENABLED, '0');
        ConfigQuery::resetCache();
        $supplier = $this->supplier();
        $saleElements = $this->orderedFromSupplier($supplier, 0.0);
        $kept = $this->orderedFromSupplier($supplier, 0.0);
        $order = $this->orderOf([[$saleElements, 5.0], [$kept, 2.0]]);
        $this->moveOrderTo($order, OrderStatus::CODE_PAID);
        $line = OrderProductQuery::create()->filterByOrderId($order->getId())->filterByProductSaleElementsId($saleElements->getId())->findOne();

        $this->getService(OrderEditor::class)->edit(OrderQuery::create()->findPk($order->getId()), new OrderEdit(quantities: [(int) $line?->getId() => 1.0]));

        self::assertSame([(int) $saleElements->getId() => 1.0, (int) $kept->getId() => 2.0], $this->linesOf($this->onlySupplierOrderOf($order, $supplier)));
    }

    public function testAPaidOrderLoweredFlagsTheSupplierOrderAlreadySentUntilItIsRaisedAgain(): void
    {
        ConfigQuery::write(InvoiceRefAllocator::CONFIG_ENABLED, '0');
        ConfigQuery::resetCache();
        $supplier = $this->supplier();
        $saleElements = $this->orderedFromSupplier($supplier, 0.0);
        $order = $this->orderOf([[$saleElements, 5.0]]);
        $this->moveOrderTo($order, OrderStatus::CODE_PAID);
        $this->getService(SupplierOrderService::class)->markSent((int) $this->onlySupplierOrderOf($order, $supplier)->getId(), new \DateTimeImmutable());
        $lineId = (int) OrderProductQuery::create()->filterByOrderId($order->getId())->findOne()?->getId();
        $editor = $this->getService(OrderEditor::class);

        $editor->edit(OrderQuery::create()->findPk($order->getId()), new OrderEdit(quantities: [$lineId => 1.0]));

        self::assertSame('source_order_reduced', $this->onlySupplierOrderOf($order, $supplier)->getAlert());

        $editor->edit(OrderQuery::create()->findPk($order->getId()), new OrderEdit(quantities: [$lineId => 5.0]));

        self::assertNull($this->onlySupplierOrderOf($order, $supplier)->getAlert(), 'What is on its way is needed again.');
    }

    public function testAPaidOrderWhoseLineIsRemovedCancelsTheDraftThatOnlyHeldIt(): void
    {
        ConfigQuery::write(InvoiceRefAllocator::CONFIG_ENABLED, '0');
        ConfigQuery::resetCache();
        $supplier = $this->supplier();
        $removed = $this->orderedFromSupplier($supplier, 0.0);
        $other = $this->supplier();
        $kept = $this->orderedFromSupplier($other, 0.0);
        $order = $this->orderOf([[$removed, 1.0], [$kept, 1.0]]);
        $this->moveOrderTo($order, OrderStatus::CODE_PAID);
        $lineId = (int) OrderProductQuery::create()->filterByOrderId($order->getId())->filterByProductSaleElementsId($removed->getId())->findOne()?->getId();

        $this->getService(OrderEditor::class)->edit(OrderQuery::create()->findPk($order->getId()), new OrderEdit(removedLines: [$lineId]));

        self::assertSame(SupplierOrderState::Cancelled->value, $this->onlySupplierOrderOf($order, $supplier)->getState());
        self::assertSame(SupplierOrderState::Draft->value, $this->onlySupplierOrderOf($order, $other)->getState());
    }

    public function testTheReducedAlertStaysWhileAnotherArticleOfTheOrderIsStillInExcess(): void
    {
        [$order, $supplier, $lines] = $this->sentOrderOf([5.0, 5.0]);
        $this->editTo($order, [$lines[0] => 1.0, $lines[1] => 4.0]);
        self::assertSame('source_order_reduced', $this->onlySupplierOrderOf($order, $supplier)->getAlert());

        $this->editTo($order, [$lines[1] => 5.0]);

        self::assertSame('source_order_reduced', $this->onlySupplierOrderOf($order, $supplier)->getAlert(), 'Four of the first article are still not needed.');
    }

    public function testALineTakenOffAPaidOrderFlagsTheSupplierOrderAlreadySent(): void
    {
        [$order, $supplier, $lines] = $this->sentOrderOf([5.0, 2.0]);

        $this->getService(OrderEditor::class)->edit(OrderQuery::create()->findPk($order->getId()), new OrderEdit(removedLines: [$lines[0]]));

        self::assertSame('source_order_reduced', $this->onlySupplierOrderOf($order, $supplier)->getAlert());
    }

    public function testAnArticleNoLongerOrderedAtEachSaleIsStillFlagged(): void
    {
        [$order, $supplier, $lines] = $this->sentOrderOf([5.0]);
        ProductSaleElementsQuery::create()->filterById((int) array_key_first($this->linesOf($this->onlySupplierOrderOf($order, $supplier))))->update(['OutOfStockPolicy' => OutOfStockPolicy::Refuse->value]);

        $this->editTo($order, [$lines[0] => 1.0]);

        self::assertSame('source_order_reduced', $this->onlySupplierOrderOf($order, $supplier)->getAlert());
    }

    public function testAPackTheLoweredOrderStillNeedsWholeIsNotFlagged(): void
    {
        [$order, $supplier, $lines] = $this->sentOrderOf([5.0], ['pack' => 10.0]);

        $this->editTo($order, [$lines[0] => 4.0]);

        self::assertNull($this->onlySupplierOrderOf($order, $supplier)->getAlert(), 'One pack of ten is what four call for too.');
    }

    /**
     * @param \Closure(self, SupplierOrder): void $settle
     */
    #[DataProvider('whatLeavesNothingToTellTheSupplier')]
    public function testTheReducedAlertGoesOnceTheSupplierOrderBringsNoMoreThanNeeded(\Closure $settle): void
    {
        [$order, $supplier, $lines] = $this->sentOrderOf([5.0]);
        $this->editTo($order, [$lines[0] => 1.0]);
        $supplierOrder = $this->onlySupplierOrderOf($order, $supplier);
        self::assertSame('source_order_reduced', $supplierOrder->getAlert());

        $settle($this, $supplierOrder);

        self::assertNull($this->onlySupplierOrderOf($order, $supplier)->getAlert());
    }

    /**
     * @return iterable<string, array{\Closure(self, SupplierOrder): void}>
     */
    public static function whatLeavesNothingToTellTheSupplier(): iterable
    {
        yield 'the merchant lowered the line' => [static function (self $test, SupplierOrder $order): void {
            $test->getService(SupplierOrderService::class)->updateLine($test->lineIdOf($order), 1.0, null);
        }];
        yield 'the supplier confirmed what is needed' => [static function (self $test, SupplierOrder $order): void {
            $test->getService(SupplierOrderService::class)->confirm((int) $order->getId(), new SupplierAcknowledgement(null, null, [$test->lineIdOf($order) => ['quantity' => 1.0]]));
        }];
        yield 'another sale needs the rest' => [static function (self $test, SupplierOrder $order): void {
            $saleElements = ProductSaleElementsQuery::create()->findPk((int) array_key_first($test->linesOf($order)));
            $test->moveOrderTo($test->orderOf([[$saleElements, 4.0]]), OrderStatus::CODE_PAID);
        }];
    }

    public function testAnOrderSoldByWeightIsOrderedCutAndFlaggedToTheGram(): void
    {
        ConfigQuery::write(InvoiceRefAllocator::CONFIG_ENABLED, '0');
        ConfigQuery::resetCache();
        $supplier = $this->supplier();
        $saleElements = $this->orderedFromSupplier($supplier, 0.1);
        $saleElements->setQuantityDecimals(3)->save();
        $order = $this->orderOf([[$saleElements, 1.355]]);
        OrderProductQuery::create()->filterByOrderId($order->getId())->update(['QuantityDecimals' => 3]);
        OrderProductTableMap::clearInstancePool();
        $this->moveOrderTo($order, OrderStatus::CODE_PAID);
        $line = (int) OrderProductQuery::create()->filterByOrderId($order->getId())->findOne()?->getId();
        self::assertEqualsWithDelta(1.255, $this->orderedFor($order), 1e-9);

        $this->editTo($order, [$line => 0.852]);
        self::assertEqualsWithDelta(0.752, $this->orderedFor($order), 1e-9, 'The draft is cut to the gram.');

        $this->getService(SupplierOrderService::class)->markSent((int) $this->onlySupplierOrderOf($order, $supplier)->getId(), new \DateTimeImmutable());
        $this->editTo($order, [$line => 0.851]);
        self::assertSame('source_order_reduced', $this->onlySupplierOrderOf($order, $supplier)->getAlert(), 'One gram too many.');

        $this->editTo($order, [$line => 0.852]);
        self::assertNull($this->onlySupplierOrderOf($order, $supplier)->getAlert());
    }

    public function testAShortfallFinerThanWhatTheArticleIsSoldWithIsNeverRoundedDown(): void
    {
        self::assertSame(0.667, SaleTriggeredSupplierOrders::quantityToOrder(-0.6664, 0.0, 3));
        self::assertSame(1.0, SaleTriggeredSupplierOrders::quantityToOrder(-0.0004, 0.0, 0));
        self::assertSame(0.3, SaleTriggeredSupplierOrders::quantityToOrder(-(0.1 + 0.2), 0.0, 1), 'The noise of a float orders nothing more.');
    }

    /**
     * @param list<float>              $quantities one article each
     * @param array{pack?: float|null} $link
     *
     * @return array{0: Order, 1: Supplier, 2: list<int>} the paid order, its supplier and the ids of its lines, what they lack already sent
     */
    private function sentOrderOf(array $quantities, array $link = []): array
    {
        ConfigQuery::write(InvoiceRefAllocator::CONFIG_ENABLED, '0');
        ConfigQuery::resetCache();
        $supplier = $this->supplier();
        $order = $this->orderOf(array_map(fn (float $quantity): array => [$this->orderedFromSupplier($supplier, 0.0), $quantity], $quantities));
        ProductSaleElementsSupplierQuery::create()->filterBySupplierId($supplier->getId())->update(['PackQuantity' => $link['pack'] ?? null]);
        ProductSaleElementsSupplierTableMap::clearInstancePool();
        $this->moveOrderTo($order, OrderStatus::CODE_PAID);
        $this->getService(SupplierOrderService::class)->markSent((int) $this->onlySupplierOrderOf($order, $supplier)->getId(), new \DateTimeImmutable());
        $lines = [];

        foreach (OrderProductQuery::create()->filterByOrderId($order->getId())->orderById()->find() as $line) {
            $lines[] = (int) $line->getId();
        }

        return [$order, $supplier, $lines];
    }

    /**
     * @param array<int, float> $quantities by order line id
     */
    private function editTo(Order $order, array $quantities): void
    {
        $this->getService(OrderEditor::class)->edit(OrderQuery::create()->findPk($order->getId()), new OrderEdit(quantities: $quantities));
    }

    private function lineIdOf(SupplierOrder $supplierOrder): int
    {
        return (int) SupplierOrderLineQuery::create()->filterBySupplierOrderId($supplierOrder->getId())->findOne()?->getId();
    }

    public function testTheSafetyDaysDoNotChangeTheQuantityOfTheDraft(): void
    {
        $this->safetyDaysOfTheShop(3);
        $supplier = $this->supplier();
        $saleElements = $this->orderedFromSupplier($supplier, 0.0);
        // One sale a day: a margin counted here would show in the quantity.
        $this->soldTenDaysAgo($saleElements, 90.0);
        $order = $this->orderOf([[$saleElements, 2.0]]);

        $this->moveOrderTo($order, OrderStatus::CODE_PAID);

        self::assertSame([(int) $saleElements->getId() => 2.0], $this->linesOf($this->onlySupplierOrderOf($order, $supplier)));
    }

    public function testTheSafetyDaysDoNotChangeTheExpectedArrivalDate(): void
    {
        $this->safetyDaysOfTheShop(3);
        $supplier = $this->supplier(['leadTimeDays' => 5]);
        $supplier->setSafetyDays(3)->save();
        $order = $this->orderOf([[$this->orderedFromSupplier($supplier, 0.0), 1.0]]);
        $this->moveOrderTo($order, OrderStatus::CODE_PAID);
        $today = new \DateTimeImmutable('today');

        $sent = $this->getService(SupplierOrderService::class)->markSent((int) $this->onlySupplierOrderOf($order, $supplier)->getId(), $today);

        self::assertSame($today->modify('+5 days')->format('Y-m-d'), $sent->getExpectedOn()?->format('Y-m-d'));
    }

    public function testTheSafetyDaysDoNotChangeTheOverstockReport(): void
    {
        ConfigQuery::write('replenishment_forecast_days', '90');
        ConfigQuery::write('sales_forecast_mode', 'simple');
        $supplier = $this->supplier();
        $saleElements = $this->saleElements($this->factory)[0];
        $this->link($supplier, $saleElements, ['isMain' => 1]);
        $saleElements->setQuantity(400)->setOutOfStockPolicy(OutOfStockPolicy::Refuse->value)->save();
        $this->soldTenDaysAgo($saleElements, 90.0);
        $report = fn (): array => array_values(array_filter(
            $this->getService(OverstockCalculator::class)->compute(180, null, 'en_US'),
            static fn (OverstockRow $row): bool => $row->productSaleElementsId === (int) $saleElements->getId(),
        ));
        $without = $report();

        $this->safetyDaysOfTheShop(3);
        $supplier->setSafetyDays(3)->save();

        self::assertEqualsWithDelta(220.0, $without[0]->surplus ?? null, 0.0001, 'precondition: the article is in the report');
        self::assertEquals($without, $report());
    }

    private function safetyDaysOfTheShop(int $days): void
    {
        ConfigQuery::write(ReplenishmentSettings::SAFETY_DAYS, (string) $days);
        ConfigQuery::resetCache();
    }

    private function soldTenDaysAgo(ProductSaleElements $saleElements, float $quantity): void
    {
        $order = $this->factory->order(null, ['statusCode' => OrderStatus::CODE_PAID]);
        $order->setCreatedAt(new \DateTimeImmutable('today -10 days'))->save();
        $this->factory->orderProduct($order, ['productSaleElementsId' => $saleElements->getId(), 'quantity' => $quantity, 'lineType' => OrderProduct::LINE_TYPE_PRODUCT]);
    }

    private function orderedFor(Order $order): float
    {
        $ordered = 0.0;
        foreach (SupplierOrderQuery::create()->filterByOrderId($order->getId())->find() as $supplierOrder) {
            $ordered += array_sum($this->linesOf($supplierOrder));
        }

        return $ordered;
    }

    private function draftFor(Supplier $supplier, Order $order, ProductSaleElements $saleElements, float $quantity): SupplierOrder
    {
        return $this->getService(SupplierOrderService::class)->createDraftWithLines(
            (int) $supplier->getId(),
            (int) $order->getId(),
            static fn (): array => [(int) $saleElements->getId() => $quantity],
            'en_US',
        ) ?? throw new \LogicException('The draft was not written.');
    }

    private function orderedFromSupplier(Supplier $supplier, float $stock): ProductSaleElements
    {
        $saleElements = $this->saleElements($this->factory)[0];
        $this->link($supplier, $saleElements, ['isMain' => 1]);
        $saleElements->setQuantity($stock)->setOutOfStockPolicy(OutOfStockPolicy::OrderFromSupplier->value)->save();

        return $saleElements;
    }

    /**
     * @param list<array{0: ProductSaleElements, 1: float, 2?: string}> $lines
     */
    private function orderOf(array $lines): Order
    {
        $order = $this->factory->order(null, ['statusCode' => OrderStatus::CODE_NOT_PAID]);

        foreach ($lines as $line) {
            $this->factory->orderProduct($order, [
                'productSaleElementsId' => $line[0]->getId(),
                'productSaleElementsRef' => $line[0]->getRef(),
                'quantity' => $line[1],
                'lineType' => $line[2] ?? OrderProduct::LINE_TYPE_PRODUCT,
            ]);
        }

        return $order;
    }

    private function onlySupplierOrderOf(Order $order, Supplier $supplier): SupplierOrder
    {
        SupplierOrderTableMap::clearInstancePool();
        $orders = SupplierOrderQuery::create()->filterByOrderId($order->getId())->filterBySupplierId($supplier->getId())->find();
        self::assertCount(1, $orders);

        return $orders->getFirst();
    }

    /**
     * @return array<int, float> quantity by product sale element id
     */
    private function linesOf(SupplierOrder $supplierOrder): array
    {
        $lines = [];

        foreach (SupplierOrderLineQuery::create()->filterBySupplierOrderId($supplierOrder->getId())->orderById(Criteria::ASC)->find() as $line) {
            $lines[(int) $line->getProductSaleElementsId()] = (float) $line->getQuantity();
        }

        return $lines;
    }

    private function stockOf(ProductSaleElements $saleElements): float
    {
        return (float) ProductSaleElementsQuery::create()->filterById($saleElements->getId())->select('Quantity')->findOne();
    }

    private function stockIsManagedOnOrderCreation(bool $managed): void
    {
        if (null !== $this->stockOnCreationListener) {
            $this->dispatcher->removeListener(...$this->stockOnCreationListener);
        }

        $listener = static function (ManageStockOnCreationEvent $event) use ($managed): void {
            $event->setManageStock($managed);
        };
        $eventName = TheliaEvents::getModuleEvent(TheliaEvents::MODULE_PAYMENT_MANAGE_STOCK, 'Cheque');
        $this->dispatcher->addListener($eventName, $listener, -1024);
        $this->stockOnCreationListener = [$eventName, $listener];
    }

    private function skipWithoutTheTemplates(): void
    {
        $helper = $this->getService(TemplateHelperInterface::class);

        if (!is_file($helper->getActivePdfTemplate()->getAbsolutePath().\DIRECTORY_SEPARATOR.'supplier_order.html.twig')
            || !is_file($helper->getActiveMailTemplate()->getAbsolutePath().\DIRECTORY_SEPARATOR.'supplier_order.html.twig')) {
            self::markTestSkipped('The installed PDF and e-mail templates have no purchase order yet.');
        }
    }
}
