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

use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Propel;
use Thelia\Core\Event\Payment\ManageStockOnCreationEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Catalog\Stock\OutOfStockPolicy;
use Thelia\Domain\Invoice\InvoiceRefAllocator;
use Thelia\Domain\Order\DTO\OrderEdit;
use Thelia\Domain\Order\Service\OrderEditor;
use Thelia\Domain\Purchasing\SupplierOrder\SaleTriggeredSupplierOrdersListener;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderService;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Map\SupplierOrderTableMap;
use Thelia\Model\Order;
use Thelia\Model\OrderProductQuery;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderStatus;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Model\Supplier;
use Thelia\Model\SupplierOrderLineQuery;
use Thelia\Model\SupplierOrderQuery;
use Thelia\Test\ActionIntegrationTestCase;
use Thelia\Tests\Support\Order\MovesOrders;
use Thelia\Tests\Support\Stock\TestCallerTransaction;

/**
 * The way back of the drafts the sales fill: what a paid order cancelled, edited down or served from
 * the stock takes off them, and what stays for the other orders and the merchant.
 */
final class SaleDraftWithdrawalTest extends ActionIntegrationTestCase
{
    use MovesOrders;
    use PurchasingFixtures;

    /** @var array{0: string, 1: callable}|null */
    private ?array $stockOnCreation = null;

    protected function setUp(): void
    {
        parent::setUp();
        ConfigQuery::write(InvoiceRefAllocator::CONFIG_ENABLED, '0');
        ConfigQuery::resetCache();
        $this->getService(TestCallerTransaction::class)->ignoreTheLevelsOpenOn(Propel::getConnection(SupplierOrderTableMap::DATABASE_NAME));
        $listener = static function (ManageStockOnCreationEvent $event): void {
            $event->setManageStock(false);
        };
        $this->stockOnCreation = [TheliaEvents::getModuleEvent(TheliaEvents::MODULE_PAYMENT_MANAGE_STOCK, 'Cheque'), $listener];
        $this->dispatcher->addListener($this->stockOnCreation[0], $listener, -1024);
    }

    protected function tearDown(): void
    {
        if (null !== $this->stockOnCreation) {
            $this->dispatcher->removeListener(...$this->stockOnCreation);
        }
        $this->getService(TestCallerTransaction::class)->reset();
        $this->getService(SaleTriggeredSupplierOrdersListener::class)->reset();
        ConfigQuery::resetCache();
        parent::tearDown();
    }

    public function testCancellingAnOrderThatAskedOfTwoDraftsKeepsWhatAnotherPaidOrderStillAsks(): void
    {
        $first = $this->supplier();
        $second = $this->supplier();
        $saleElements = $this->ordered($first);
        $this->link($second, $saleElements, ['position' => 1]);
        $cancelled = $this->orderOf([[$saleElements, 1.0]]);
        $kept = $this->orderOf([[$saleElements, 2.0]]);
        $this->moveOrderTo($cancelled, OrderStatus::CODE_PAID);
        $this->moveOrderTo($kept, OrderStatus::CODE_PAID);
        // The article is ordered from another supplier from now on: what the edit adds goes to a second draft.
        $first->setActive(0)->save();
        $this->edit($cancelled, 4.0);
        self::assertSame([[(int) $first->getId(), 'draft', 3.0], [(int) $second->getId(), 'draft', 3.0]], $this->all($saleElements), 'precondition: the order to cancel asked of both drafts');

        $this->moveOrderTo($cancelled, OrderStatus::CODE_CANCELED);

        self::assertSame(-2.0, $this->stock($saleElements), 'precondition: the paid order kept still lacks 2');
        self::assertSame(2.0, $this->live($saleElements), 'The 2 the other paid order lacks stay on a supplier order.');
    }

    public function testASalePaidThenCancelledLeavesTheQuantityTheMerchantSet(): void
    {
        $supplier = $this->supplier();
        $saleElements = $this->ordered($supplier);
        $other = $this->ordered($supplier);
        $this->moveOrderTo($this->orderOf([[$other, 1.0]]), OrderStatus::CODE_PAID);
        $draft = SupplierOrderQuery::create()->filterBySupplierId($supplier->getId())->findOne();
        self::assertNotNull($draft);
        $this->getService(SupplierOrderService::class)->addLine((int) $draft->getId(), (int) $saleElements->getId(), 5.0, 'en_US');
        self::assertSame(5.0, $this->live($saleElements), 'precondition: 5 set by the merchant, no sale asked for the article');
        $sale = $this->orderOf([[$saleElements, 3.0]]);
        $this->moveOrderTo($sale, OrderStatus::CODE_PAID);
        self::assertGreaterThanOrEqual(5.0, $this->live($saleElements), 'precondition: never below what the merchant set');

        $this->moveOrderTo($sale, OrderStatus::CODE_CANCELED);

        self::assertSame(5.0, $this->live($saleElements), 'The sale is gone: the 5 of the merchant are still there.');
    }

    public function testTheUnitsACancelledOrderGivesBackLeaveTheDraftOfTheSaleTheyCover(): void
    {
        $supplier = $this->supplier();
        $saleElements = $this->ordered($supplier, 3.0);
        $served = $this->orderOf([[$saleElements, 3.0]]);
        $short = $this->orderOf([[$saleElements, 3.0]]);
        $this->moveOrderTo($served, OrderStatus::CODE_PAID);
        $this->moveOrderTo($short, OrderStatus::CODE_PAID);
        self::assertSame(3.0, $this->live($saleElements), 'precondition: the stock served the first, the second asked for 3');

        $this->moveOrderTo($served, OrderStatus::CODE_CANCELED);

        self::assertSame(0.0, $this->stock($saleElements), 'precondition: the 3 given back cover the paid order');
        self::assertSame(0.0, $this->live($saleElements), 'Nothing is short any more: nothing is left to order.');
    }

    public function testTheLineAnotherPaidOrderAskedForIsNotCancelledBecauseItsCombinationWasDeleted(): void
    {
        $supplier = $this->supplier();
        $saleElements = $this->ordered($supplier);
        $deleted = $this->ordered($supplier);
        $cancelled = $this->orderOf([[$saleElements, 1.0]]);
        $kept = $this->orderOf([[$deleted, 2.0]]);
        $this->moveOrderTo($cancelled, OrderStatus::CODE_PAID);
        $this->moveOrderTo($kept, OrderStatus::CODE_PAID);
        ProductSaleElementsQuery::create()->findPk($deleted->getId())?->delete();

        $this->moveOrderTo($cancelled, OrderStatus::CODE_CANCELED);

        self::assertSame('draft', SupplierOrderQuery::create()->filterBySupplierId($supplier->getId())->findOne()?->getState(), 'The draft still holds what a paid order asked for.');
    }

    public function testWhatACancelledOrderAskedOfADeletedCombinationLeavesTheDraft(): void
    {
        $supplier = $this->supplier();
        $deleted = $this->ordered($supplier);
        $cancelled = $this->orderOf([[$deleted, 2.0]]);
        $this->moveOrderTo($cancelled, OrderStatus::CODE_PAID);
        ProductSaleElementsQuery::create()->findPk($deleted->getId())?->delete();

        $this->moveOrderTo($cancelled, OrderStatus::CODE_CANCELED);

        self::assertSame('cancelled', SupplierOrderQuery::create()->filterBySupplierId($supplier->getId())->findOne()?->getState(), 'No paid order asks for anything on this draft any more.');
    }

    public function testAPaidOrderEditedDownTakesOffTheDraftWhatItNoLongerAsks(): void
    {
        $supplier = $this->supplier();
        $saleElements = $this->ordered($supplier);
        $order = $this->orderOf([[$saleElements, 3.0]]);
        $this->moveOrderTo($order, OrderStatus::CODE_PAID);
        self::assertSame(3.0, $this->live($saleElements), 'precondition');

        $this->edit($order, 1.0);

        self::assertSame(-1.0, $this->stock($saleElements), 'precondition: the edit gave 2 back');
        self::assertSame(1.0, $this->live($saleElements), 'Only 1 is still short: the 2 nobody asks for any more leave the draft.');
    }

    public function testASaleAddsToWhatTheMerchantRaisedAndItsCancellationTakesOnlyItsOwnPart(): void
    {
        $supplier = $this->supplier();
        $saleElements = $this->ordered($supplier);
        $this->moveOrderTo($this->orderOf([[$saleElements, 3.0]]), OrderStatus::CODE_PAID);
        $this->setByTheMerchant($saleElements, 10.0);
        $sale = $this->orderOf([[$saleElements, 2.0]]);

        $this->moveOrderTo($sale, OrderStatus::CODE_PAID);
        self::assertSame(12.0, $this->live($saleElements), 'The 7 the merchant added are his: the sale asks for its own 2.');

        $this->moveOrderTo($sale, OrderStatus::CODE_CANCELED);
        self::assertSame(10.0, $this->live($saleElements));
    }

    public function testTheMinimumAndThePackApplyToThePartOfTheMerchantAndTheSalesTogether(): void
    {
        $supplier = $this->supplier();
        $saleElements = $this->ordered($supplier, 0.0, ['minimumQuantity' => 12.0, 'packQuantity' => 6.0]);
        $first = $this->orderOf([[$saleElements, 1.0]]);
        $second = $this->orderOf([[$saleElements, 8.0]]);
        $this->moveOrderTo($first, OrderStatus::CODE_PAID);
        self::assertSame(12.0, $this->live($saleElements), 'precondition: the minimum');
        $this->setByTheMerchant($saleElements, 24.0);

        $this->moveOrderTo($second, OrderStatus::CODE_PAID);
        self::assertSame(36.0, $this->live($saleElements), '23 of the merchant, 1 and 8 sold: 32, in packs of 6.');

        $this->moveOrderTo($second, OrderStatus::CODE_CANCELED);
        self::assertSame(24.0, $this->live($saleElements));
    }

    public function testThePriceOfALineSavedAloneMakesNothingOfItTheMerchants(): void
    {
        $supplier = $this->supplier();
        $saleElements = $this->ordered($supplier, 0.0, ['packQuantity' => 6.0]);
        $sale = $this->orderOf([[$saleElements, 1.0]]);
        $this->moveOrderTo($sale, OrderStatus::CODE_PAID);
        $this->setByTheMerchant($saleElements, 6.0, '4.50');

        $this->moveOrderTo($sale, OrderStatus::CODE_CANCELED);

        self::assertSame(0.0, $this->live($saleElements));
    }

    public function testAnOrderServedFromTheStockAndCancelledFlagsNoSupplierOrderItDidNotAskFor(): void
    {
        $supplier = $this->supplier();
        $saleElements = $this->ordered($supplier, 3.0);
        $served = $this->orderOf([[$saleElements, 3.0]]);
        $this->moveOrderTo($served, OrderStatus::CODE_PAID);
        $this->moveOrderTo($this->orderOf([[$saleElements, 3.0]]), OrderStatus::CODE_PAID);
        $sent = SupplierOrderQuery::create()->filterBySupplierId($supplier->getId())->findOne();
        self::assertNotNull($sent);
        $this->getService(SupplierOrderService::class)->markSent((int) $sent->getId(), new \DateTimeImmutable());

        $this->moveOrderTo($served, OrderStatus::CODE_CANCELED);

        SupplierOrderTableMap::clearInstancePool();
        self::assertNull(SupplierOrderQuery::create()->findPk($sent->getId())?->getAlert());
        self::assertSame(3.0, $this->live($saleElements), 'Already sent: left as it is.');
    }

    public function testAnArticleServedFromTheStockAndTakenOffAPaidOrderCoversTheSaleThatWaitsForIt(): void
    {
        $supplier = $this->supplier();
        $saleElements = $this->ordered($supplier, 3.0);
        $other = $this->ordered($supplier, 5.0);
        $edited = $this->orderOf([[$saleElements, 3.0], [$other, 1.0]]);
        $this->moveOrderTo($edited, OrderStatus::CODE_PAID);
        $this->moveOrderTo($this->orderOf([[$saleElements, 3.0]]), OrderStatus::CODE_PAID);
        self::assertSame(3.0, $this->live($saleElements), 'precondition');
        $line = OrderProductQuery::create()->filterByOrderId($edited->getId())->filterByProductSaleElementsId($saleElements->getId())->findOne();

        $this->getService(OrderEditor::class)->edit(OrderQuery::create()->findPk($edited->getId()), new OrderEdit(removedLines: [(int) $line?->getId()]));

        self::assertSame(0.0, $this->stock($saleElements), 'precondition: the 3 taken off the order cover the other');
        self::assertSame(0.0, $this->live($saleElements));
    }

    public function testAnOrderEditedDownKeepsWhatTheOtherSalesAskAcrossTheirDrafts(): void
    {
        $first = $this->supplier();
        $second = $this->supplier();
        $saleElements = $this->ordered($first);
        $this->link($second, $saleElements, ['position' => 1]);
        $edited = $this->orderOf([[$saleElements, 1.0]]);
        $this->moveOrderTo($edited, OrderStatus::CODE_PAID);
        $this->moveOrderTo($this->orderOf([[$saleElements, 2.0]]), OrderStatus::CODE_PAID);
        $first->setActive(0)->save();
        $this->edit($edited, 4.0);
        self::assertSame(6.0, $this->live($saleElements), 'precondition: 3 on each draft');

        $this->edit($edited, 2.0);

        self::assertSame([[(int) $first->getId(), 'draft', 3.0], [(int) $second->getId(), 'draft', 1.0]], $this->all($saleElements), 'The last draft gives way first; 4 are short, 4 are ordered.');
    }

    public function testAnOrderEditedDownInsideTheTransactionOfACallerIsCountedOnceItIsOver(): void
    {
        $supplier = $this->supplier();
        $saleElements = $this->ordered($supplier);
        $order = $this->orderOf([[$saleElements, 3.0]]);
        $this->moveOrderTo($order, OrderStatus::CODE_PAID);
        $connection = Propel::getConnection(SupplierOrderTableMap::DATABASE_NAME);

        $connection->beginTransaction();
        $this->edit($order, 1.0);
        self::assertSame(3.0, $this->live($saleElements), 'Nothing while the caller holds the order.');
        $connection->commit();
        $this->getService(SaleTriggeredSupplierOrdersListener::class)->flush();

        self::assertSame(1.0, $this->live($saleElements));
    }

    private function setByTheMerchant(ProductSaleElements $pse, float $quantity, ?string $price = null): void
    {
        $line = SupplierOrderLineQuery::create()->filterByProductSaleElementsId($pse->getId())->findOne();
        self::assertNotNull($line);
        $this->getService(SupplierOrderService::class)->updateLine((int) $line->getId(), $quantity, $price);
    }

    private function edit(Order $order, float $quantity): void
    {
        $line = OrderProductQuery::create()->filterByOrderId($order->getId())->findOne();
        $this->getService(OrderEditor::class)->edit(OrderQuery::create()->findPk($order->getId()), new OrderEdit(quantities: [(int) $line->getId() => $quantity]));
    }

    private function live(ProductSaleElements $pse): float
    {
        return array_sum(array_map(static fn (array $l): float => 'cancelled' === $l[1] ? 0.0 : $l[2], $this->all($pse)));
    }

    /** @return list<array{0: int, 1: string, 2: float}> */
    private function all(ProductSaleElements $pse): array
    {
        $rows = [];
        foreach (SupplierOrderLineQuery::create()->filterByProductSaleElementsId($pse->getId())->orderById(Criteria::ASC)->find() as $line) {
            $rows[] = [(int) $line->getSupplierOrder()->getSupplierId(), (string) $line->getSupplierOrder()->getState(), (float) $line->getQuantity()];
        }

        return $rows;
    }

    private function stock(ProductSaleElements $pse): float
    {
        return (float) ProductSaleElementsQuery::create()->filterById($pse->getId())->select('Quantity')->findOne();
    }

    /** @param array{minimumQuantity?: float, packQuantity?: float} $link */
    private function ordered(Supplier $supplier, float $stock = 0.0, array $link = []): ProductSaleElements
    {
        $pse = $this->saleElements($this->factory)[0];
        $this->link($supplier, $pse, ['isMain' => 1])
            ->setMinimumQuantity($link['minimumQuantity'] ?? null)
            ->setPackQuantity($link['packQuantity'] ?? null)
            ->save();
        $pse->setQuantity($stock)->setOutOfStockPolicy(OutOfStockPolicy::OrderFromSupplier->value)->save();

        return $pse;
    }

    /** @param list<array{0: ProductSaleElements, 1: float}> $lines */
    private function orderOf(array $lines): Order
    {
        $order = $this->factory->order(null, ['statusCode' => OrderStatus::CODE_NOT_PAID]);
        foreach ($lines as [$pse, $quantity]) {
            $this->factory->orderProduct($order, ['productSaleElementsId' => $pse->getId(), 'productSaleElementsRef' => $pse->getRef(), 'quantity' => $quantity]);
        }

        return $order;
    }
}
