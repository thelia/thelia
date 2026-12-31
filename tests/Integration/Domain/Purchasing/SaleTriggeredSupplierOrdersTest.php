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
use Symfony\Component\Clock\MockClock;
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
use Thelia\Domain\Purchasing\Supplier\OrderingSupplierResolver;
use Thelia\Domain\Purchasing\SupplierOrder\Exception\SupplierOrderRefusedException;
use Thelia\Domain\Purchasing\SupplierOrder\ExpectedQuantityReader;
use Thelia\Domain\Purchasing\SupplierOrder\SaleTriggeredSupplierOrders;
use Thelia\Domain\Purchasing\SupplierOrder\SaleTriggeredSupplierOrdersListener;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierAcknowledgement;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderReceiver;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderRefAllocator;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderSender;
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
use Thelia\Model\SupplierOrderLineOrderQuery;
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
        self::assertSame(1, (int) $supplierOrder->getSaleTriggered());
        self::assertSame([(int) $saleElements->getId() => 2.0], $this->linesOf($supplierOrder));
        self::assertSame([(int) $saleElements->getId() => [(int) $order->getId() => 2.0]], $this->askedOf($supplierOrder));
        self::assertNull($supplierOrder->getAlert());
    }

    public function testThreeSalesOfTheSameArticleInTheDayFillOneLineOfOneDraft(): void
    {
        $supplier = $this->supplier();
        $saleElements = $this->orderedFromSupplier($supplier, 0.0);
        $orders = [$this->orderOf([[$saleElements, 1.0]]), $this->orderOf([[$saleElements, 2.0]]), $this->orderOf([[$saleElements, 1.0]])];

        foreach ($orders as $order) {
            $this->moveOrderTo($order, OrderStatus::CODE_PAID);
        }

        $draft = $this->onlySupplierOrderOf($orders[0], $supplier);
        self::assertSame(1, SupplierOrderQuery::create()->filterBySupplierId($supplier->getId())->count(), 'One draft for the supplier, whatever the number of sales.');
        self::assertSame([(int) $saleElements->getId() => 4.0], $this->linesOf($draft), 'One line, what the three sales lack together.');
        self::assertSame(
            [(int) $saleElements->getId() => [(int) $orders[0]->getId() => 1.0, (int) $orders[1]->getId() => 2.0, (int) $orders[2]->getId() => 1.0]],
            $this->askedOf($draft),
            'The line keeps the three customer orders and what each asked.',
        );
    }

    public function testCancellingTheSecondSaleKeepsWhatTheTwoOthersStillAsk(): void
    {
        $supplier = $this->supplier();
        $saleElements = $this->orderedFromSupplier($supplier, 0.0);
        $orders = [$this->orderOf([[$saleElements, 1.0]]), $this->orderOf([[$saleElements, 2.0]]), $this->orderOf([[$saleElements, 1.0]])];

        foreach ($orders as $order) {
            $this->moveOrderTo($order, OrderStatus::CODE_PAID);
        }

        $this->moveOrderTo($orders[1], OrderStatus::CODE_CANCELED);

        $draft = $this->onlySupplierOrderOf($orders[0], $supplier);
        self::assertSame(-2.0, $this->stockOf($saleElements), 'The cancellation gave the two units back.');
        self::assertSame(SupplierOrderState::Draft->value, $draft->getState());
        self::assertSame([(int) $saleElements->getId() => 2.0], $this->linesOf($draft), 'The line keeps what the first and the third still ask.');
        self::assertSame([(int) $saleElements->getId() => [(int) $orders[0]->getId() => 1.0, (int) $orders[2]->getId() => 1.0]], $this->askedOf($draft));
        self::assertSame(0, $this->supplierOrderCountOf($orders[1]));
    }

    public function testTheMinimumAndThePackApplyToTheLineNotToEachSale(): void
    {
        $supplier = $this->supplier();
        $saleElements = $this->orderedFromSupplier($supplier, 0.0);
        ProductSaleElementsSupplierQuery::create()->filterBySupplierId($supplier->getId())->filterByProductSaleElementsId($saleElements->getId())->update(['PackQuantity' => 6.0]);
        $orders = [];

        foreach (range(1, 7) as $sale) {
            $orders[] = $order = $this->orderOf([[$saleElements, 1.0]]);
            $this->moveOrderTo($order, OrderStatus::CODE_PAID);
        }

        $draft = $this->onlySupplierOrderOf($orders[0], $supplier);
        self::assertSame([(int) $saleElements->getId() => 12.0], $this->linesOf($draft), 'Seven sold: two packs of 6, not seven packs.');
        self::assertCount(7, $this->askedOf($draft)[(int) $saleElements->getId()], 'Every sale is kept on the line, those the pack already covered too.');
    }

    public function testASaleAfterTheDraftWasSentOpensANewDraft(): void
    {
        $supplier = $this->supplier();
        $saleElements = $this->orderedFromSupplier($supplier, 0.0);
        $first = $this->orderOf([[$saleElements, 1.0]]);
        $this->moveOrderTo($first, OrderStatus::CODE_PAID);
        $sent = $this->onlySupplierOrderOf($first, $supplier);
        $this->getService(SupplierOrderService::class)->markSent((int) $sent->getId(), new \DateTimeImmutable());
        $second = $this->orderOf([[$saleElements, 2.0]]);

        $this->moveOrderTo($second, OrderStatus::CODE_PAID);

        $next = $this->onlySupplierOrderOf($second, $supplier);
        self::assertNotSame((int) $sent->getId(), (int) $next->getId());
        self::assertSame([(int) $saleElements->getId() => 1.0], $this->linesOf($sent), 'A sent order never gets a new line.');
        self::assertSame([(int) $saleElements->getId() => 2.0], $this->linesOf($next));
    }

    public function testADraftTheMerchantMadeIsLeftToHimAndNeverSentByTheSchedule(): void
    {
        $supplier = $this->supplier();
        $saleElements = $this->orderedFromSupplier($supplier, 0.0);
        $supplier->setSendingMode(SupplierSendingMode::Automatic->value)->setOrderEmail('achats@martin.example')->save();
        $handMade = $this->getService(SupplierOrderService::class)->createDraft((int) $supplier->getId());
        $this->getService(SupplierOrderService::class)->addLine((int) $handMade->getId(), (int) $saleElements->getId(), 2.0, 'en_US');
        $order = $this->orderOf([[$saleElements, 1.0]]);

        $this->moveOrderTo($order, OrderStatus::CODE_PAID);
        $saleDraft = $this->onlySupplierOrderOf($order, $supplier);
        $this->openedAt($handMade, '2026-12-21 09:00:00');
        $this->openedAt($saleDraft, '2026-12-21 09:00:00');
        $sent = $this->ordersAt('2026-12-21 18:00:00')->sendDue();

        self::assertNotSame((int) $handMade->getId(), (int) $saleDraft->getId());
        self::assertSame([(int) $saleElements->getId() => 2.0], $this->linesOf($handMade), 'The sale adds nothing to the draft of the merchant.');
        self::assertSame([(int) $saleDraft->getId()], array_map(static fn ($order): int => (int) $order->getId(), $sent), 'Only the draft of the sales leaves at the hour.');
        $handMade->reload();
        self::assertSame(SupplierOrderState::Draft->value, $handMade->getState());
    }

    public function testAnUnpaidOrderCreatesNothingAndASecondPaymentNoDuplicate(): void
    {
        $supplier = $this->supplier();
        $order = $this->orderOf([[$this->orderedFromSupplier($supplier, 0.0), 1.0]]);

        $this->moveOrderTo($order, OrderStatus::CODE_CANCELED);
        self::assertSame(0, $this->supplierOrderCountOf($order), 'A cancelled order never paid orders nothing.');

        $order = $this->orderOf([[$this->orderedFromSupplier($supplier, 0.0), 1.0]]);
        $this->moveOrderTo($order, OrderStatus::CODE_PAID);
        $this->moveOrderTo($order, OrderStatus::CODE_NOT_PAID);
        $this->moveOrderTo($order, OrderStatus::CODE_PAID);
        $this->getService(SaleTriggeredSupplierOrders::class)->createFor($order);

        self::assertSame(1, $this->supplierOrderCountOf($order), 'One supplier order per customer order and supplier.');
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
        $draft = $this->onlySupplierOrderOf($second, $supplier);
        self::assertSame((int) $draft->getId(), (int) $this->onlySupplierOrderOf($first, $supplier)->getId(), 'Paid at the same time, both go on one draft.');
        self::assertSame([(int) $saleElements->getId() => 4.0], $this->linesOf($draft), 'Nothing counted twice: what the two sales lack together.');
        self::assertSame([(int) $saleElements->getId() => [(int) $second->getId() => 1.0, (int) $first->getId() => 3.0]], $this->askedOf($draft), 'The second found 2 and lacked 1, the first lacks the 3 left.');
    }

    public function testTheSecondSaleBelowTheMinimumJoinsTheLineOfTheFirst(): void
    {
        [$saleElements, $first, $second, $supplier] = $this->twoSalesBelowTheMinimum();

        $draft = $this->onlySupplierOrderOf($first, $supplier);
        self::assertSame((int) $draft->getId(), (int) $this->onlySupplierOrderOf($second, $supplier)->getId());
        self::assertSame([(int) $saleElements->getId() => 10.0], $this->linesOf($draft), 'Two sold, ten at least, once.');
        self::assertSame([(int) $saleElements->getId() => [(int) $first->getId() => 1.0, (int) $second->getId() => 1.0]], $this->askedOf($draft));
    }

    public function testTheTenSentCoverTheSecondSale(): void
    {
        [, $first, $second, $supplier] = $this->twoSalesBelowTheMinimum(true);

        self::assertSame(0, $this->supplierOrderCountOf($second), 'The ten on their way cover the second sale.');
        self::assertSame(1, $this->supplierOrderCountOf($first));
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

        $orders = [];

        foreach ([1, 2] as $sale) {
            $order = $this->orderOf([[$saleElements, 2.0]]);
            $order->setSaleUnitId($saleUnit->getId())->save();
            $this->moveOrderTo($order, OrderStatus::CODE_PAID);
            $orders[] = $order;
        }

        self::assertSame(10.0, $this->stockOf($saleElements), 'The sale unit sold from its own stock.');
        self::assertSame(0, array_sum(array_map($this->supplierOrderCountOf(...), $orders)), 'The national stock covers both sales: nothing ordered, twice nothing.');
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

        self::assertSame(0, $this->supplierOrderCountOf($order), 'The stock is back above zero when the order is paid.');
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
        self::assertSame(0, $this->supplierOrderCountOf($order), 'Nothing written, the customer order paid all the same.');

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
        $draft = $this->onlySupplierOrderOf($order, $supplier);
        self::assertSame([(int) $saleElements->getId() => 3.0], $this->linesOf($draft), 'The two more are added to the draft of the order.');
        self::assertSame([(int) $saleElements->getId() => [(int) $order->getId() => 3.0]], $this->askedOf($draft));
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
        $states = SupplierOrderQuery::create()->filterBySupplierId($supplier->getId())->orderById()->find()->getColumnValues('State');
        self::assertSame([SupplierOrderState::Cancelled->value, SupplierOrderState::Draft->value], $states, 'The draft left empty was cancelled, the next payment opened another.');
        $draft = SupplierOrderQuery::create()->filterBySupplierId($supplier->getId())->filterByState(SupplierOrderState::Draft->value)->findOne();
        self::assertSame([(int) $saleElements->getId() => 2.0], $this->linesOf($draft));
        self::assertSame([(int) $saleElements->getId() => [(int) $order->getId() => 2.0]], $this->askedOf($draft));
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
            $this->getService(SupplierOrderService::class)->addSaleToDraft(
                (int) $supplier->getId(),
                (int) $order->getId(),
                static fn (): array => [(int) $first->getId() => 1.0, (int) $second->getId() => \INF],
                'en_US',
            );
            self::fail('A line that cannot be written refuses the draft.');
        } catch (SupplierOrderRefusedException) {
        }

        self::assertSame(0, $this->supplierOrderCountOf($order), 'No draft left without its lines.');
    }

    public function testAnOrderTheStockCoversOrdersNothing(): void
    {
        $supplier = $this->supplier();
        $order = $this->orderOf([[$this->orderedFromSupplier($supplier, 5.0), 3.0]]);

        $this->moveOrderTo($order, OrderStatus::CODE_PAID);

        self::assertSame(0, $this->supplierOrderCountOf($order));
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
        $this->openedAt($this->onlySupplierOrderOf($order, $supplier), '2026-12-21 10:00:00');
        $this->ordersAt('2026-12-21 17:05:00')->sendDue();

        $supplierOrder = $this->onlySupplierOrderOf($order, $supplier);
        self::assertSame(SupplierOrderState::Draft->value, $supplierOrder->getState());
        self::assertSame(SupplierOrderAlert::SendFailed->value, $supplierOrder->getAlert());
        self::assertTrue(OrderQuery::create()->findPk($order->getId())?->isPaid(false), 'The customer order is paid whatever the supplier order.');

        $this->getService(SupplierOrderService::class)->markSent((int) $supplierOrder->getId(), new \DateTimeImmutable());
        self::assertNull(SupplierOrderQuery::create()->findPk($supplierOrder->getId())?->getAlert(), 'Sent another way, the alert is settled.');
    }

    public function testTheAutomaticModeSendsOnceAtTheHourOfTheSupplierAndTheNextSaleOpensANewDraft(): void
    {
        $this->skipWithoutTheTemplates();
        $supplier = $this->supplier();
        $supplier->setSendingMode(SupplierSendingMode::Automatic->value)->setOrderEmail('achats@martin.example')->setSendingTime('17:00:00')->save();
        $saleElements = $this->orderedFromSupplier($supplier, 0.0);
        $morning = $this->orderOf([[$saleElements, 1.0]]);
        $afternoon = $this->orderOf([[$saleElements, 1.0]]);

        $this->moveOrderTo($morning, OrderStatus::CODE_PAID);
        self::assertSame(SupplierOrderState::Draft->value, $this->onlySupplierOrderOf($morning, $supplier)->getState(), 'Nothing leaves at the sale.');
        $this->moveOrderTo($afternoon, OrderStatus::CODE_PAID);
        $draft = $this->onlySupplierOrderOf($morning, $supplier);
        $this->openedAt($draft, '2026-12-21 09:30:00');

        self::assertSame([], $this->ordersAt('2026-12-21 16:55:00')->sendDue(), 'Before the hour of the supplier, nothing leaves.');
        $sent = $this->ordersAt('2026-12-21 17:00:00')->sendDue();
        self::assertCount(1, $sent, 'One e-mail at five, for the two sales.');
        self::assertSame([], $this->ordersAt('2026-12-21 17:05:00')->sendDue(), 'Sent once only.');
        self::assertSame(SupplierOrderState::Sent->value, $this->onlySupplierOrderOf($afternoon, $supplier)->getState());

        $evening = $this->orderOf([[$saleElements, 1.0]]);
        $this->moveOrderTo($evening, OrderStatus::CODE_PAID);
        $next = $this->onlySupplierOrderOf($evening, $supplier);
        self::assertNotSame((int) $draft->getId(), (int) $next->getId(), 'The sale of six opens a new draft.');
        self::assertSame([(int) $saleElements->getId() => 1.0], $this->linesOf($next), 'The two sent cover the first two sales.');
        $this->openedAt($next, '2026-12-21 18:00:00');

        self::assertSame([], $this->ordersAt('2026-12-21 18:05:00')->sendDue(), 'Opened after five: it waits for the next day.');
        self::assertCount(1, $this->ordersAt('2026-12-22 17:00:00')->sendDue());
    }

    public function testTheLastSendingSlotIsTodayOnceTheHourHasComeElseYesterday(): void
    {
        $supplier = $this->supplier();
        $supplier->setSendingTime('17:30:00');

        self::assertSame('2026-12-20 17:30:00', SaleTriggeredSupplierOrders::lastSendingSlot($supplier, new \DateTimeImmutable('2026-12-21 17:29:59'))->format('Y-m-d H:i:s'));
        self::assertSame('2026-12-21 17:30:00', SaleTriggeredSupplierOrders::lastSendingSlot($supplier, new \DateTimeImmutable('2026-12-21 17:30:00'))->format('Y-m-d H:i:s'));
    }

    public function testTheManualModeAndAFlaggedDraftAreNeverSentByTheSchedule(): void
    {
        $manual = $this->supplier();
        $manual->setOrderEmail('achats@manuel.example')->save();
        $flagged = $this->supplier();
        $flagged->setSendingMode(SupplierSendingMode::Automatic->value)->setOrderEmail('achats@martin.example')->save();
        $order = $this->orderOf([[$this->orderedFromSupplier($manual, 0.0), 1.0], [$this->orderedFromSupplier($flagged, 0.0), 1.0]]);
        $this->moveOrderTo($order, OrderStatus::CODE_PAID);
        $this->openedAt($this->onlySupplierOrderOf($order, $manual), '2026-12-21 09:00:00');
        $this->openedAt($this->onlySupplierOrderOf($order, $flagged)->setAlert(SupplierOrderAlert::SupplierInactive->value), '2026-12-21 09:00:00');

        self::assertSame([], $this->ordersAt('2026-12-21 18:00:00')->sendDue());
    }

    public function testAnInactiveSupplierReceivesNothingAndTheDraftIsFlagged(): void
    {
        $supplier = $this->supplier();
        $saleElements = $this->orderedFromSupplier($supplier, 0.0);
        $supplier->setActive(0)->setSendingMode(SupplierSendingMode::Automatic->value)->setOrderEmail('achats@martin.example')->save();
        $order = $this->orderOf([[$saleElements, 1.0]]);

        $this->moveOrderTo($order, OrderStatus::CODE_PAID);
        $this->openedAt($this->onlySupplierOrderOf($order, $supplier), '2026-12-21 09:00:00');
        $this->ordersAt('2026-12-21 18:00:00')->sendDue();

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
        self::assertSame(0, $this->supplierOrderCountOf($rolledBack), 'Nothing while the caller may still give up.');
        // What a rollback of the caller leaves: the order is not paid. The test transaction cannot
        // really roll a nested level back, so the status is put back by hand.
        OrderQuery::create()->filterById($rolledBack->getId())->update(['StatusId' => $this->orderStatus(OrderStatus::CODE_NOT_PAID)->getId()]);
        OrderTableMap::clearInstancePool();
        $connection->commit();
        $listener->flush();
        self::assertSame(0, $this->supplierOrderCountOf($rolledBack), 'A payment rolled back orders nothing.');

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
        $this->openedAt($this->onlySupplierOrderOf($order, $supplier), '2026-12-21 09:00:00');
        $this->ordersAt('2026-12-21 18:00:00')->sendDue();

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
        self::assertSame([(int) $saleElements->getId() => 6.0], $this->linesOf($this->onlySupplierOrderOf($second, $supplier)), 'precondition: one pack of 6 for both sales');

        $this->moveOrderTo($first, OrderStatus::CODE_CANCELED);

        $draft = $this->onlySupplierOrderOf($second, $supplier);
        self::assertSame(-1.0, $this->stockOf($saleElements));
        self::assertSame([(int) $saleElements->getId() => 6.0], $this->linesOf($draft), 'The paid second order still lacks one: the pack of 6 stays ordered.');
        self::assertSame([(int) $saleElements->getId() => [(int) $second->getId() => 1.0]], $this->askedOf($draft));
    }

    public function testWhatTheStockGotBackBeforeACancellationIsNotAskedAgainByTheOtherSalesOfTheLine(): void
    {
        $supplier = $this->supplier();
        $saleElements = $this->orderedFromSupplier($supplier, 0.0);
        $orders = [$this->orderOf([[$saleElements, 1.0]]), $this->orderOf([[$saleElements, 1.0]]), $this->orderOf([[$saleElements, 1.0]])];

        foreach ($orders as $order) {
            $this->moveOrderTo($order, OrderStatus::CODE_PAID);
        }

        // One unit came back to the stock meanwhile: a return, a count.
        ProductSaleElementsQuery::create()->filterById($saleElements->getId())->update(['Quantity' => -2.0]);
        $this->moveOrderTo($orders[1], OrderStatus::CODE_CANCELED);

        $draft = $this->onlySupplierOrderOf($orders[0], $supplier);
        self::assertSame(-1.0, $this->stockOf($saleElements));
        self::assertSame([(int) $saleElements->getId() => 1.0], $this->linesOf($draft), 'One unit is still short.');
        self::assertSame([(int) $saleElements->getId() => [(int) $orders[0]->getId() => 1.0]], $this->askedOf($draft), 'The other sales of the line ask no more than it holds: the last one let go.');

        $next = $this->orderOf([[$saleElements, 1.0]]);
        $this->moveOrderTo($next, OrderStatus::CODE_PAID);

        self::assertSame([(int) $saleElements->getId() => 2.0], $this->linesOf($this->onlySupplierOrderOf($next, $supplier)), 'Two units short: the next sale asks for its own.');
    }

    public function testACancellationKeepsWhatTheMerchantAddedToTheLine(): void
    {
        $supplier = $this->supplier();
        $saleElements = $this->orderedFromSupplier($supplier, 0.0);
        $orders = [$this->orderOf([[$saleElements, 1.0]]), $this->orderOf([[$saleElements, 1.0]]), $this->orderOf([[$saleElements, 1.0]])];

        foreach ($orders as $order) {
            $this->moveOrderTo($order, OrderStatus::CODE_PAID);
        }

        $this->getService(SupplierOrderService::class)->updateLine($this->lineIdOf($this->onlySupplierOrderOf($orders[0], $supplier)), 10.0, null);
        $this->moveOrderTo($orders[1], OrderStatus::CODE_CANCELED);

        $draft = $this->onlySupplierOrderOf($orders[0], $supplier);
        self::assertSame(SupplierOrderState::Draft->value, $draft->getState());
        self::assertSame([(int) $saleElements->getId() => 9.0], $this->linesOf($draft), 'Only the unit the cancelled sale asked for goes: the seven the merchant added stay.');
    }

    public function testACancellationNeverRaisesBackALineTheMerchantCutDown(): void
    {
        $supplier = $this->supplier();
        $saleElements = $this->orderedFromSupplier($supplier, 0.0);
        $orders = [$this->orderOf([[$saleElements, 1.0]]), $this->orderOf([[$saleElements, 1.0]]), $this->orderOf([[$saleElements, 1.0]])];

        foreach ($orders as $order) {
            $this->moveOrderTo($order, OrderStatus::CODE_PAID);
        }

        $this->getService(SupplierOrderService::class)->updateLine($this->lineIdOf($this->onlySupplierOrderOf($orders[0], $supplier)), 1.0, null);
        $this->moveOrderTo($orders[1], OrderStatus::CODE_CANCELED);

        self::assertSame([(int) $saleElements->getId() => 1.0], $this->linesOf($this->onlySupplierOrderOf($orders[0], $supplier)));
    }

    public function testACancellationInsideTheTransactionOfACallerIsTakenOffOnceItIsCommittedAndNeverWhenRolledBack(): void
    {
        $supplier = $this->supplier();
        $saleElements = $this->orderedFromSupplier($supplier, 0.0);
        $listener = $this->getService(SaleTriggeredSupplierOrdersListener::class);
        $connection = Propel::getConnection(SupplierOrderTableMap::DATABASE_NAME);
        $orders = [$this->orderOf([[$saleElements, 1.0]]), $this->orderOf([[$saleElements, 1.0]]), $this->orderOf([[$saleElements, 1.0]])];

        foreach ($orders as $order) {
            $this->moveOrderTo($order, OrderStatus::CODE_PAID);
        }

        $connection->beginTransaction();
        $this->moveOrderTo($orders[1], OrderStatus::CODE_CANCELED);
        $listener->flush();
        self::assertCount(3, $this->askedOf($this->onlySupplierOrderOf($orders[0], $supplier))[(int) $saleElements->getId()], 'Nothing while the caller holds the order and its stock.');
        // What a rollback of the caller leaves: the order is paid, its unit still sold. The test
        // transaction cannot really roll a nested level back, so both are put back by hand.
        OrderQuery::create()->filterById($orders[1]->getId())->update(['StatusId' => $this->orderStatus(OrderStatus::CODE_PAID)->getId()]);
        ProductSaleElementsQuery::create()->filterById($saleElements->getId())->update(['Quantity' => -3.0]);
        OrderTableMap::clearInstancePool();
        $connection->commit();
        $listener->flush();
        self::assertCount(3, $this->askedOf($this->onlySupplierOrderOf($orders[0], $supplier))[(int) $saleElements->getId()], 'A cancellation rolled back takes nothing off.');

        $connection->beginTransaction();
        $this->moveOrderTo($orders[2], OrderStatus::CODE_CANCELED);
        $connection->commit();
        $listener->flush();
        self::assertSame(
            [(int) $saleElements->getId() => [(int) $orders[0]->getId() => 1.0, (int) $orders[1]->getId() => 1.0]],
            $this->askedOf($this->onlySupplierOrderOf($orders[0], $supplier)),
        );
    }

    public function testADraftLeftEmptyAtTheHourIsNeitherSentNorFlagged(): void
    {
        $supplier = $this->supplier();
        $supplier->setSendingMode(SupplierSendingMode::Automatic->value)->setOrderEmail('achats@martin.example')->save();
        $order = $this->orderOf([[$this->orderedFromSupplier($supplier, 0.0), 1.0]]);
        $this->moveOrderTo($order, OrderStatus::CODE_PAID);
        $draft = $this->onlySupplierOrderOf($order, $supplier);
        $this->getService(SupplierOrderService::class)->removeLine($this->lineIdOf($draft));
        $this->openedAt($draft, '2026-12-21 09:00:00');

        self::assertSame([], $this->ordersAt('2026-12-21 18:00:00')->sendDue());

        SupplierOrderTableMap::clearInstancePool();
        $draft = SupplierOrderQuery::create()->findPk($draft->getId());
        self::assertSame(SupplierOrderState::Draft->value, $draft?->getState());
        self::assertNull($draft?->getAlert(), 'Nothing failed: there was nothing to send.');
    }

    public function testADraftIsOpenedAtTheSecond(): void
    {
        $supplier = $this->supplier();
        $saleElements = $this->orderedFromSupplier($supplier, 0.0);

        $draft = $this->draftFor($supplier, $this->orderOf([[$saleElements, 1.0]]), $saleElements, 1.0);

        self::assertSame('000000', $draft->getCreatedAt('u'), 'MySQL rounds a fraction of a second up: a draft opened just before the hour would be stored after it.');
    }

    public function testWhatAnotherSaleAskedOfTheDraftIsNotAskedAgain(): void
    {
        $supplier = $this->supplier();
        // Two sold before, asked of the draft; three sold now.
        $saleElements = $this->orderedFromSupplier($supplier, -5.0);
        $other = $this->orderOf([[$saleElements, 2.0]]);
        $this->draftFor($supplier, $other, $saleElements, 2.0);
        $order = $this->orderOf([[$saleElements, 3.0]]);
        $this->moveOrderTo($order, OrderStatus::CODE_PAID);

        $draft = $this->onlySupplierOrderOf($order, $supplier);
        self::assertSame([(int) $saleElements->getId() => 5.0], $this->linesOf($draft), 'Five short, two already asked: three more on the same line.');
        self::assertSame([(int) $saleElements->getId() => [(int) $other->getId() => 2.0, (int) $order->getId() => 3.0]], $this->askedOf($draft));
    }

    public function testAUnitFoundBetweenTwoSalesIsNotOrderedAgain(): void
    {
        $supplier = $this->supplier();
        $saleElements = $this->orderedFromSupplier($supplier, 0.0);
        $first = $this->orderOf([[$saleElements, 2.0]]);
        $this->moveOrderTo($first, OrderStatus::CODE_PAID);
        // One unit found in the shop: one short instead of two.
        $saleElements->setQuantity(-1.0)->save();
        $second = $this->orderOf([[$saleElements, 3.0]]);

        $this->moveOrderTo($second, OrderStatus::CODE_PAID);

        $draft = $this->onlySupplierOrderOf($second, $supplier);
        self::assertSame([(int) $saleElements->getId() => 4.0], $this->linesOf($draft), 'Four short: the two the first sale asked and two more, not three.');
        self::assertSame([(int) $saleElements->getId() => [(int) $first->getId() => 2.0, (int) $second->getId() => 2.0]], $this->askedOf($draft));
    }

    public function testAForgottenDraftOfTheMerchantDoesNotStopTheSale(): void
    {
        $supplier = $this->supplier();
        $saleElements = $this->orderedFromSupplier($supplier, 0.0);
        $handMade = $this->getService(SupplierOrderService::class)->createDraft((int) $supplier->getId());
        $this->getService(SupplierOrderService::class)->addLine((int) $handMade->getId(), (int) $saleElements->getId(), 6.0, 'en_US');
        $order = $this->orderOf([[$saleElements, 3.0]]);

        $this->moveOrderTo($order, OrderStatus::CODE_PAID);

        self::assertSame([(int) $saleElements->getId() => 3.0], $this->linesOf($this->onlySupplierOrderOf($order, $supplier)), 'A draft is not ordered: the sale still asks its 3.');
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
        $draft = $this->onlySupplierOrderOf($first, $supplier);

        if ($firstIsSent) {
            $this->getService(SupplierOrderService::class)->markSent((int) $draft->getId(), new \DateTimeImmutable());
        }

        $this->moveOrderTo($second, OrderStatus::CODE_PAID);
        $this->getService(SaleTriggeredSupplierOrders::class)->createFor(OrderQuery::create()->findPk($first->getId()));

        self::assertSame(8.0, $this->orderedFor($supplier), 'A recall of the first asks nothing more: its 3 and the 5 of the second, whether its draft is open or sent.');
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
        self::assertSame([(int) $saleElements->getId() => 2.0], $this->linesOf($this->onlySupplierOrderOf($second, $supplier)));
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

        SupplierOrderTableMap::clearInstancePool();
        $draft = SupplierOrderQuery::create()->findPk($draft->getId());
        self::assertSame(SupplierOrderState::Draft->value, $draft?->getState(), 'The merchant still orders what they added.');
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
        self::assertSame([(int) $saleElements->getId() => 1.0], $this->linesOf($this->onlySupplierOrderOf($first, $supplier)), 'precondition: kept for the first order');

        $this->moveOrderTo($first, OrderStatus::CODE_CANCELED);

        self::assertSame(0.0, $this->stockOf($saleElements));
        self::assertSame(SupplierOrderState::Cancelled->value, $this->onlySupplierOrderOf($first, $supplier)->getState());
        self::assertSame(0, SupplierOrderQuery::create()->filterBySupplierId($supplier->getId())->filterByState(SupplierOrderState::Draft->value)->count(), 'Nothing is short any more: no draft left open.');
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
        $this->payAgain($sales['paid again']);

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
        self::assertEqualsWithDelta(1.255, $this->orderedFor($supplier), 1e-9);

        $this->editTo($order, [$line => 0.852]);
        self::assertEqualsWithDelta(0.752, $this->orderedFor($supplier), 1e-9, 'The draft is cut to the gram.');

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

    public function testTheCancelledAlertStaysWhileAnotherSaleOfTheSupplierOrderIsStillCancelled(): void
    {
        $supplier = $this->supplier();
        $saleElements = $this->orderedFromSupplier($supplier, 0.0);
        $first = $this->orderOf([[$saleElements, 1.0]]);
        $second = $this->orderOf([[$saleElements, 1.0]]);
        $this->moveOrderTo($first, OrderStatus::CODE_PAID);
        $this->moveOrderTo($second, OrderStatus::CODE_PAID);
        $this->getService(SupplierOrderService::class)->markSent((int) $this->onlySupplierOrderOf($first, $supplier)->getId(), new \DateTimeImmutable());
        $this->moveOrderTo($first, OrderStatus::CODE_CANCELED);
        $this->moveOrderTo($second, OrderStatus::CODE_CANCELED);

        $this->payAgain($first);
        self::assertSame(SupplierOrderAlert::SourceOrderCancelled->value, $this->onlySupplierOrderOf($first, $supplier)->getAlert(), 'The second is still cancelled: the supplier is still to be told.');

        $this->payAgain($second);
        self::assertNull($this->onlySupplierOrderOf($first, $supplier)->getAlert());
    }

    public function testALoweredSaleDoesNotHideThatAnotherOneOfTheSupplierOrderWasCancelled(): void
    {
        ConfigQuery::write(InvoiceRefAllocator::CONFIG_ENABLED, '0');
        ConfigQuery::resetCache();
        $supplier = $this->supplier();
        $saleElements = $this->orderedFromSupplier($supplier, 0.0);
        $cancelled = $this->orderOf([[$saleElements, 1.0]]);
        $lowered = $this->orderOf([[$saleElements, 5.0]]);
        $this->moveOrderTo($cancelled, OrderStatus::CODE_PAID);
        $this->moveOrderTo($lowered, OrderStatus::CODE_PAID);
        $this->getService(SupplierOrderService::class)->markSent((int) $this->onlySupplierOrderOf($lowered, $supplier)->getId(), new \DateTimeImmutable());
        $this->moveOrderTo($cancelled, OrderStatus::CODE_CANCELED);

        $this->editTo($lowered, [(int) OrderProductQuery::create()->filterByOrderId($lowered->getId())->findOne()?->getId() => 2.0]);

        self::assertSame(SupplierOrderAlert::SourceOrderCancelled->value, $this->onlySupplierOrderOf($lowered, $supplier)->getAlert());
    }

    public function testWhatTheMerchantAddedToASentLineIsNoExcessOfTheLoweredSale(): void
    {
        ConfigQuery::write(InvoiceRefAllocator::CONFIG_ENABLED, '0');
        ConfigQuery::resetCache();
        $supplier = $this->supplier();
        $order = $this->orderOf([[$this->orderedFromSupplier($supplier, 0.0), 3.0]]);
        $this->moveOrderTo($order, OrderStatus::CODE_PAID);
        $service = $this->getService(SupplierOrderService::class);
        $supplierOrder = $this->onlySupplierOrderOf($order, $supplier);
        $service->updateLine($this->lineIdOf($supplierOrder), 8.0, null);
        $service->markSent((int) $supplierOrder->getId(), new \DateTimeImmutable());

        $this->editTo($order, [(int) OrderProductQuery::create()->filterByOrderId($order->getId())->findOne()?->getId() => 1.0]);
        self::assertSame(SupplierOrderAlert::SourceOrderReduced->value, $this->onlySupplierOrderOf($order, $supplier)->getAlert());

        $service->updateLine($this->lineIdOf($supplierOrder), 6.0, null);
        self::assertNull($this->onlySupplierOrderOf($order, $supplier)->getAlert(), 'One for the sale and the five of the merchant.');
    }

    private function payAgain(Order $order): void
    {
        $event = (new OrderEvent($order))->forceStatusTransition();
        $event->setStatus($this->orderStatus(OrderStatus::CODE_PAID)->getId());
        $this->dispatch($event, TheliaEvents::ORDER_UPDATE_STATUS);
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

    private function orderedFor(Supplier $supplier): float
    {
        $ordered = 0.0;
        foreach (SupplierOrderQuery::create()->filterBySupplierId($supplier->getId())->filterByState(SupplierOrderState::Cancelled->value, Criteria::NOT_EQUAL)->find() as $supplierOrder) {
            $ordered += array_sum($this->linesOf($supplierOrder));
        }

        return $ordered;
    }

    private function supplierOrderCountOf(Order $order): int
    {
        return \count($this->getService(SaleTriggeredSupplierOrders::class)->supplierOrdersAskedBy((int) $order->getId()));
    }

    /**
     * @return array<int, array<int, float>> what each customer order asked, by product sale element id then order id
     */
    private function askedOf(SupplierOrder $supplierOrder): array
    {
        $asked = [];

        foreach (SupplierOrderLineOrderQuery::create()->useSupplierOrderLineQuery()->filterBySupplierOrderId($supplierOrder->getId())->endUse()->with('SupplierOrderLine')->orderById()->find() as $each) {
            $asked[(int) $each->getSupplierOrderLine()?->getProductSaleElementsId()][(int) $each->getOrderId()] = (float) $each->getQuantity();
        }

        return $asked;
    }

    private function openedAt(SupplierOrder $supplierOrder, string $moment): void
    {
        $supplierOrder->setCreatedAt($moment)->keepUpdateDateUnchanged()->save();
    }

    private function ordersAt(string $moment): SaleTriggeredSupplierOrders
    {
        return new SaleTriggeredSupplierOrders(
            $this->getService(SupplierOrderService::class),
            $this->getService(SupplierOrderSender::class),
            $this->getService(OrderingSupplierResolver::class),
            $this->getService(ExpectedQuantityReader::class),
            new MockClock($moment, date_default_timezone_get()),
        );
    }

    private function draftFor(Supplier $supplier, Order $order, ProductSaleElements $saleElements, float $quantity): SupplierOrder
    {
        return $this->getService(SupplierOrderService::class)->addSaleToDraft(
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
        $orders = array_values(array_filter(
            $this->getService(SaleTriggeredSupplierOrders::class)->supplierOrdersAskedBy((int) $order->getId()),
            static fn (SupplierOrder $each): bool => (int) $each->getSupplierId() === (int) $supplier->getId(),
        ));
        self::assertCount(1, $orders);

        return $orders[0];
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

    private function lineIdOf(SupplierOrder $supplierOrder): int
    {
        return (int) SupplierOrderLineQuery::create()->filterBySupplierOrderId($supplierOrder->getId())->select('Id')->findOne();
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
