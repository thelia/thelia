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

use Propel\Runtime\Propel;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\ProductSaleElement\LowStockReachedEvent;
use Thelia\Core\Event\ProductSaleElement\StockLevelChangedEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Catalog\Stock\StockLevelAnnouncer;
use Thelia\Domain\Purchasing\Enum\SupplierOrderState;
use Thelia\Domain\Purchasing\SupplierOrder\Exception\SupplierOrderRefusedException;
use Thelia\Domain\Purchasing\SupplierOrder\ReceptionProgress;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierAcknowledgement;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderReceiver;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderService;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Map\ProductSaleElementsTableMap;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Model\SupplierOrder;
use Thelia\Model\SupplierOrderLine;
use Thelia\Model\SupplierOrderReceptionLineQuery;
use Thelia\Model\SupplierOrderReceptionQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;
use Thelia\Tests\Support\Stock\TestCallerTransaction;

final class SupplierOrderReceiverTest extends IntegrationTestCase
{
    use PurchasingFixtures;
    use SupplierOrderFixtures;

    private FixtureFactory $factory;

    private SupplierOrderService $service;

    private SupplierOrderReceiver $receiver;

    /** @var list<array{0: int, 1: float, 2: float}> */
    private array $stockChanges = [];

    private \Closure $stockSpy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->factory = $this->createFixtureFactory();
        $this->service = $this->getService(SupplierOrderService::class);
        $this->receiver = $this->getService(SupplierOrderReceiver::class);
        // The levels of the test transaction are not a caller's: a reception is told at once.
        $this->getService(TestCallerTransaction::class)->ignoreTheLevelsOpenOn(Propel::getWriteConnection(ProductSaleElementsTableMap::DATABASE_NAME));

        $this->stockChanges = [];
        $this->stockSpy = function (StockLevelChangedEvent $event): void {
            foreach ($event->getChanges() as $change) {
                $this->stockChanges[] = [$change->productSaleElementsId, $change->previousQuantity, $change->newQuantity];
            }
        };
        $this->getService(EventDispatcherInterface::class)->addListener(TheliaEvents::PRODUCT_SALE_ELEMENTS_STOCK_CHANGED, $this->stockSpy, 1000);
    }

    protected function tearDown(): void
    {
        $this->getService(EventDispatcherInterface::class)->removeListener(TheliaEvents::PRODUCT_SALE_ELEMENTS_STOCK_CHANGED, $this->stockSpy);
        $this->getService(StockLevelAnnouncer::class)->reset();
        $this->getService(TestCallerTransaction::class)->reset();
        ConfigQuery::resetCache();

        parent::tearDown();
    }

    public function testReceivingTwoLinesOfThreeRaisesTheirStockThenCancellingPutsItAllBack(): void
    {
        [$first, $second, $third] = $this->stocked([5.0, 0.0, 2.0]);
        $second->setQuantityDecimals(1)->save($this->getPropelConnection());
        [$order, $lines] = $this->sentOrderOf([[$first, 6.0], [$second, 4.0], [$third, 3.0]]);
        $admin = $this->factory->admin();

        $reception = $this->receiver->receive($order->getId(), [$lines[0]->getId() => 6, $lines[1]->getId() => '2.5'], $admin->getId());

        self::assertSame(11.0, $this->stockOf($first));
        self::assertSame(2.5, $this->stockOf($second));
        self::assertSame(2.0, $this->stockOf($third));
        self::assertSame(SupplierOrderState::PartiallyReceived->value, $this->freshOrder($order)->getState());
        self::assertSame(6.0, $this->freshLine($lines[0])->getReceivedQuantity());
        self::assertSame($admin->getId(), $reception->getAdminId(), 'signed');
        self::assertNotNull($reception->getReceivedAt(), 'dated');
        self::assertSame(2, SupplierOrderReceptionLineQuery::create()->filterBySupplierOrderReceptionId($reception->getId())->count());
        self::assertEqualsCanonicalizing([[$first->getId(), 5.0, 11.0], [$second->getId(), 0.0, 2.5]], $this->stockChanges);

        $cancelled = $this->receiver->cancelLastReception($order->getId(), $admin->getId());

        self::assertNotNull($cancelled->getCancelledAt());
        self::assertSame($admin->getId(), $cancelled->getCancelledByAdminId());
        self::assertSame(5.0, $this->stockOf($first));
        self::assertSame(0.0, $this->stockOf($second));
        self::assertSame(0.0, $this->freshLine($lines[0])->getReceivedQuantity());
        self::assertSame(SupplierOrderState::Sent->value, $this->freshOrder($order)->getState(), 'back to sent');
    }

    public function testAReceptionFormSentTwiceBringsTheGoodsInOnce(): void
    {
        [$first, $second] = $this->stocked([1.0, 0.0]);
        [$order, $lines] = $this->sentOrderOf([[$first, 6.0], [$second, 4.0]]);
        $seen = [$lines[0]->getId() => 0.0, $lines[1]->getId() => 0.0];

        $this->receiver->receive($order->getId(), [$lines[0]->getId() => 2.0], null, true, $seen);

        try {
            $this->receiver->receive($order->getId(), [$lines[0]->getId() => 2.0], null, true, $seen);
            self::fail('The same form, sent again, is refused.');
        } catch (SupplierOrderRefusedException $refused) {
            self::assertSame(SupplierOrderRefusedException::RECEPTION_CHANGED, $refused->getReason());
        }

        self::assertSame(3.0, $this->stockOf($first), 'one plus two, once');
        self::assertSame(2.0, $this->freshLine($lines[0])->getReceivedQuantity());

        // Another line, that nobody received meanwhile, is received from the same screen.
        $this->receiver->receive($order->getId(), [$lines[1]->getId() => 1.0], null, true, $seen);
        self::assertSame(1.0, $this->stockOf($second));
    }

    public function testReceivingEverythingThenCancellingTheLastReceptionGoesBackToPartiallyReceived(): void
    {
        [$first, $second] = $this->stocked([0.0, 0.0]);
        [$order, $lines] = $this->sentOrderOf([[$first, 6.0], [$second, 4.0]]);

        $this->receiver->receive($order->getId(), [$lines[0]->getId() => 2.0], null);
        $this->receiver->receiveAll($order->getId(), null);

        self::assertSame(6.0, $this->stockOf($first));
        self::assertSame(4.0, $this->stockOf($second));
        self::assertSame(SupplierOrderState::Received->value, $this->freshOrder($order)->getState());

        $this->receiver->cancelLastReception($order->getId(), null);

        self::assertSame(2.0, $this->stockOf($first));
        self::assertSame(0.0, $this->stockOf($second));
        self::assertSame(SupplierOrderState::PartiallyReceived->value, $this->freshOrder($order)->getState());
        self::assertSame(1, SupplierOrderReceptionQuery::create()->filterBySupplierOrderId($order->getId())->filterByCancelledAt(null)->count(), 'the first reception stands');
    }

    public function testAnOrderReceivedInOneGoGoesBackToSentWhenItsReceptionIsCancelled(): void
    {
        [$saleElements] = $this->stocked([1.0]);
        [$order] = $this->sentOrderOf([[$saleElements, 3.0]]);

        $this->receiver->receiveAll($order->getId(), null);
        self::assertSame(SupplierOrderState::Received->value, $this->freshOrder($order)->getState());

        $this->receiver->cancelLastReception($order->getId(), null);
        self::assertSame(SupplierOrderState::Sent->value, $this->freshOrder($order)->getState());
        self::assertSame(1.0, $this->stockOf($saleElements));
    }

    public function testCancellingAReceptionWhoseStockWasSoldTakesTheStockBelowZero(): void
    {
        [$saleElements] = $this->stocked([0.0]);
        [$order] = $this->sentOrderOf([[$saleElements, 5.0]]);
        $this->receiver->receiveAll($order->getId(), null);
        $this->freshSaleElements($saleElements)->setQuantity(1.0)->save($this->getPropelConnection());

        $this->receiver->cancelLastReception($order->getId(), null);

        self::assertSame(-4.0, $this->stockOf($saleElements));
    }

    public function testAStockSoldByWeightIsAddedWithoutRounding(): void
    {
        [$saleElements] = $this->stocked([1.125]);
        $saleElements->setQuantityDecimals(3)->save($this->getPropelConnection());
        [$order, $lines] = $this->sentOrderOf([[$saleElements, 2.5]]);

        $this->receiver->receive($order->getId(), [$lines[0]->getId() => 0.333], null);
        $this->receiver->receive($order->getId(), [$lines[0]->getId() => 0.042], null);

        self::assertEqualsWithDelta(1.5, $this->stockOf($saleElements), 0.0000001);
        self::assertSame(SupplierOrderState::PartiallyReceived->value, $this->freshOrder($order)->getState());
    }

    public function testHalfAPieceIsNotReceived(): void
    {
        [$saleElements] = $this->stocked([43.0]);
        [$order, $lines] = $this->sentOrderOf([[$saleElements, 6.0]]);

        try {
            $this->receiver->receive($order->getId(), [$lines[0]->getId() => 2.5], null);
            self::fail('Two and a half of an article sold by the piece came in.');
        } catch (SupplierOrderRefusedException $refused) {
            self::assertSame(SupplierOrderRefusedException::TOO_MANY_DECIMALS, $refused->getReason());
            self::assertSame('The quantity must be a whole number.', $refused->getMessage());
        }

        self::assertSame(43.0, $this->stockOf($saleElements));
        self::assertSame(0.0, $this->freshLine($lines[0])->getReceivedQuantity());
        self::assertSame(0, SupplierOrderReceptionQuery::create()->filterBySupplierOrderId($order->getId())->count());
    }

    public function testAnOlderLineOfTwoAndAHalfIsReceivedForExactlyWhatItStillExpects(): void
    {
        [$saleElements] = $this->stocked([0.5]);
        [$order, $lines] = $this->sentOrderOf([[$saleElements, 3.0]]);
        $this->freshLine($lines[0])->setQuantity(2.5)->save($this->getPropelConnection());

        $this->receiver->receive($order->getId(), [$lines[0]->getId() => 1.0], null);
        $this->receiver->receive($order->getId(), [$lines[0]->getId() => 1.5], null);

        self::assertSame(3.0, $this->stockOf($saleElements));
        self::assertSame(SupplierOrderState::Received->value, $this->freshOrder($order)->getState());
    }

    public function testASurplusIsAcceptedAndShown(): void
    {
        [$saleElements] = $this->stocked([0.0]);
        [$order, $lines] = $this->sentOrderOf([[$saleElements, 6.0]]);

        $this->receiver->receive($order->getId(), [$lines[0]->getId() => 8.0], null);

        self::assertSame(8.0, $this->stockOf($saleElements));
        self::assertSame(SupplierOrderState::Received->value, $this->freshOrder($order)->getState());
        self::assertSame(2.0, ReceptionProgress::surplus($this->freshLine($lines[0])));
    }

    public function testAConfirmedQuantityIsWhatTheOrderWaitsFor(): void
    {
        [$saleElements] = $this->stocked([0.0]);
        [$order, $lines] = $this->sentOrderOf([[$saleElements, 6.0]]);
        $this->service->confirm($order->getId(), new SupplierAcknowledgement(null, null, [$lines[0]->getId() => ['quantity' => 4.0]]));

        $this->receiver->receiveAll($order->getId(), null);

        self::assertSame(4.0, $this->stockOf($saleElements), 'the four confirmed, not the six ordered');
        self::assertSame(SupplierOrderState::Received->value, $this->freshOrder($order)->getState());
    }

    public function testChangingTheQuantityOfAConfirmedLineDropsWhatTheSupplierConfirmedForIt(): void
    {
        [$saleElements] = $this->stocked([0.0]);
        [$order, $lines] = $this->sentOrderOf([[$saleElements, 6.0]]);
        $this->service->confirm($order->getId(), new SupplierAcknowledgement(new \DateTimeImmutable('2026-12-01'), 'AR-1', [$lines[0]->getId() => ['quantity' => 6.0, 'date' => new \DateTimeImmutable('2026-12-20')]]));

        $this->service->updateLine($lines[0]->getId(), 7.0, null);

        $line = $this->freshLine($lines[0]);
        self::assertNull($line->getConfirmedQuantity());
        self::assertNull($line->getConfirmedOn());
        self::assertSame('AR-1', $this->freshOrder($order)->getAcknowledgementRef(), 'the acknowledgement of the order stays');

        $this->receiver->receive($order->getId(), [$lines[0]->getId() => 6.0], null);
        self::assertSame(SupplierOrderState::PartiallyReceived->value, $this->freshOrder($order)->getState(), 'six of the seven ordered');

        $this->receiver->receiveAll($order->getId(), null);
        self::assertSame(7.0, $this->stockOf($saleElements));
        self::assertSame(SupplierOrderState::Received->value, $this->freshOrder($order)->getState());
    }

    public function testTheSameQuantityKeepsWhatTheSupplierConfirmed(): void
    {
        [$saleElements] = $this->stocked([0.0]);
        [$order, $lines] = $this->sentOrderOf([[$saleElements, 6.0]]);
        $this->service->confirm($order->getId(), new SupplierAcknowledgement(null, null, [$lines[0]->getId() => ['quantity' => 4.0]]));

        $this->service->updateLine($lines[0]->getId(), 6.0, '3');

        self::assertSame(4.0, (float) $this->freshLine($lines[0])->getConfirmedQuantity());
    }

    public function testTheLineOfADeletedArticleIsNotReceivedAndTheOrderIsClosed(): void
    {
        [$kept, $deleted] = $this->stocked([0.0, 0.0]);
        [$order, $lines] = $this->sentOrderOf([[$kept, 2.0], [$deleted, 3.0]]);
        $deleted->delete($this->getPropelConnection());

        try {
            $this->receiver->receive($order->getId(), [$lines[1]->getId() => 3.0], null);
            self::fail('The line of a deleted article cannot be received.');
        } catch (SupplierOrderRefusedException $refused) {
            self::assertSame(SupplierOrderRefusedException::SALE_ELEMENT_DELETED, $refused->getReason());
        }

        $this->receiver->receiveAll($order->getId(), null);
        self::assertSame(2.0, $this->stockOf($kept));
        self::assertSame(SupplierOrderState::PartiallyReceived->value, $this->freshOrder($order)->getState(), 'the deleted line is still expected');

        self::assertSame(SupplierOrderState::Closed->value, $this->service->close($order->getId())->getState());
    }

    public function testNothingIsReceivedOnADraftNorTwiceWhenEverythingArrived(): void
    {
        [$saleElements] = $this->stocked([0.0]);
        $draft = $this->service->createDraft($this->supplier()->getId());
        $this->service->addLine($draft->getId(), $saleElements->getId(), 1.0, 'en_US');

        try {
            $this->receiver->receiveAll($draft->getId(), null);
            self::fail('A draft is never received.');
        } catch (SupplierOrderRefusedException $refused) {
            self::assertSame(SupplierOrderRefusedException::NOT_EDITABLE, $refused->getReason());
        }

        [$order] = $this->sentOrderOf([[$saleElements, 2.0]]);
        $this->receiver->receiveAll($order->getId(), null);

        try {
            $this->receiver->receiveAll($order->getId(), null);
            self::fail('A received order has nothing left.');
        } catch (SupplierOrderRefusedException $refused) {
            self::assertSame(SupplierOrderRefusedException::NOT_EDITABLE, $refused->getReason());
        }

        self::assertSame(2.0, $this->stockOf($saleElements));
    }

    public function testTheLowStockAlertIsArmedAgainWhenAReceptionLiftsTheStock(): void
    {
        ConfigQuery::write('low_stock_threshold', '5');
        [$saleElements] = $this->stocked([2.0]);
        [$order, $lines] = $this->sentOrderOf([[$saleElements, 10.0]]);
        $alerts = $this->recordLowStockAlerts();

        $this->receiver->receive($order->getId(), [$lines[0]->getId() => 10.0], null);
        self::assertSame([[$saleElements->getId(), 2.0, 12.0]], $this->stockChanges, 'the climb above the threshold is told');

        // A sale takes it back under the threshold: the alert goes out again.
        $this->getService(StockLevelAnnouncer::class)->announce($saleElements->getId(), 12.0, 4.0);

        self::assertSame([[$saleElements->getId(), 4.0]], $alerts());
    }

    public function testAReceptionInsideTheTransactionOfACallerIsToldOnceItIsCommitted(): void
    {
        [$saleElements] = $this->stocked([1.0]);
        [$order, $lines] = $this->sentOrderOf([[$saleElements, 4.0]]);
        $connection = Propel::getWriteConnection(ProductSaleElementsTableMap::DATABASE_NAME);
        $announcer = $this->getService(StockLevelAnnouncer::class);

        $connection->beginTransaction();

        try {
            $this->receiver->receive($order->getId(), [$lines[0]->getId() => 4.0], null);
            $announcer->flush();
            self::assertSame([], $this->stockChanges, 'nothing told while the caller may still roll back');
        } finally {
            $connection->commit();
        }

        $announcer->flush();

        self::assertSame([[$saleElements->getId(), 1.0, 5.0]], $this->stockChanges);
    }

    public function testCancellingAReceptionPutsBackThePurchasePriceItWrote(): void
    {
        [$saleElements] = $this->stocked([0.0]);
        $saleElements->setPurchasePrice('3.000000')->save();
        $supplier = $this->supplier();
        $this->link($supplier, $saleElements, ['price' => '4.5']);
        $order = $this->service->createDraft($supplier->getId());
        $this->service->addLine($order->getId(), $saleElements->getId(), 2.0, 'en_US');
        $this->service->markSent($order->getId(), new \DateTimeImmutable('2026-12-01'));
        $this->receiver->receiveAll($order->getId(), null, true);

        $this->receiver->cancelLastReception($order->getId(), null);

        self::assertSame(0.0, $this->stockOf($saleElements));
        self::assertSame('3.000000', ProductSaleElementsQuery::create()->findPk($saleElements->getId())->getPurchasePrice(), 'the reception no longer exists, its price should not stay');
    }

    public function testCancellingAReceptionLeavesAPurchasePriceChangedSince(): void
    {
        [$saleElements] = $this->stocked([0.0]);
        $saleElements->setPurchasePrice('3.000000')->save();
        $supplier = $this->supplier();
        $this->link($supplier, $saleElements, ['price' => '4.5']);
        $order = $this->service->createDraft($supplier->getId());
        $this->service->addLine($order->getId(), $saleElements->getId(), 2.0, 'en_US');
        $this->service->markSent($order->getId(), new \DateTimeImmutable('2026-12-01'));
        $this->receiver->receiveAll($order->getId(), null, true);
        ProductSaleElementsQuery::create()->findPk($saleElements->getId())->setPurchasePrice('6.000000')->save();

        $this->receiver->cancelLastReception($order->getId(), null);

        self::assertSame('6.000000', ProductSaleElementsQuery::create()->findPk($saleElements->getId())->getPurchasePrice(), 'entered by hand after the reception');
    }

    public function testCancellingTwoReceptionsPutsBackEachPriceInTurn(): void
    {
        [$saleElements] = $this->stocked([0.0]);
        $supplier = $this->supplier();
        $this->link($supplier, $saleElements, ['price' => '4.5']);
        $order = $this->service->createDraft($supplier->getId());
        $line = $this->service->addLine($order->getId(), $saleElements->getId(), 4.0, 'en_US');
        $this->service->markSent($order->getId(), new \DateTimeImmutable('2026-12-01'));
        $this->receiver->receive($order->getId(), [$line->getId() => 2.0], null);
        $this->service->updateLine($line->getId(), 4.0, '5');
        $this->receiver->receiveAll($order->getId(), null);
        self::assertSame('4.750000', ProductSaleElementsQuery::create()->findPk($saleElements->getId())->getPurchasePrice(), '(2 × 4.50 + 2 × 5.00) / 4');

        $this->receiver->cancelLastReception($order->getId(), null);
        self::assertSame('4.500000', ProductSaleElementsQuery::create()->findPk($saleElements->getId())->getPurchasePrice());

        $this->receiver->cancelLastReception($order->getId(), null);
        self::assertNull(ProductSaleElementsQuery::create()->findPk($saleElements->getId())->getPurchasePrice(), 'it had none before the first reception');
    }

    public function testRemovingTheOnlyLineLeftToReceiveMovesTheOrderToReceived(): void
    {
        [$first, $second] = $this->stocked([0.0, 0.0]);
        [$order, $lines] = $this->sentOrderOf([[$first, 10.0], [$second, 10.0]]);
        $this->receiver->receive($order->getId(), [$lines[0]->getId() => 10.0], null);
        self::assertSame(SupplierOrderState::PartiallyReceived->value, $this->freshOrder($order)->getState());

        $this->service->removeLine($lines[1]->getId());

        self::assertSame(SupplierOrderState::Received->value, $this->freshOrder($order)->getState(), 'everything left is received');
    }

    public function testAReceptionWritesThePriceOfItsLineAsThePurchasePrice(): void
    {
        [$saleElements] = $this->stocked([0.0]);
        $saleElements->setPurchasePrice('3.000000')->save();
        $supplier = $this->supplier();
        $this->link($supplier, $saleElements, ['price' => '4.5']);
        $order = $this->service->createDraft($supplier->getId());
        $this->service->addLine($order->getId(), $saleElements->getId(), 2.0, 'en_US');
        $this->service->markSent($order->getId(), new \DateTimeImmutable('2026-12-01'));

        $this->receiver->receiveAll($order->getId(), null, true);

        self::assertSame(2.0, $this->stockOf($saleElements));
        self::assertSame('4.500000', ProductSaleElementsQuery::create()->findPk($saleElements->getId())->getPurchasePrice(), 'the sale element loaded before is not read from the pool');
    }

    public function testAReceptionAskedNotToLeavesThePurchasePriceAlone(): void
    {
        [$saleElements] = $this->stocked([0.0]);
        $saleElements->setPurchasePrice('3.000000')->save();
        $supplier = $this->supplier();
        $this->link($supplier, $saleElements, ['price' => '4.5']);
        $order = $this->service->createDraft($supplier->getId());
        $this->service->addLine($order->getId(), $saleElements->getId(), 2.0, 'en_US');
        $this->service->markSent($order->getId(), new \DateTimeImmutable('2026-12-01'));

        $this->receiver->receiveAll($order->getId(), null, false);

        self::assertSame(2.0, $this->stockOf($saleElements));
        self::assertSame('3.000000', ProductSaleElementsQuery::create()->findPk($saleElements->getId())->getPurchasePrice());
    }

    public function testTheRestockDateComesBackToTheEnteredOneOnceEverythingArrived(): void
    {
        [$saleElements] = $this->stocked([0.0]);
        $this->preorderable($saleElements, '2027-03-01');
        $supplier = $this->supplier(['leadTimeDays' => 5]);
        [$order] = $this->sentOrderOf([[$saleElements, 4.0]], $supplier->getId());
        self::assertSame('2026-12-06', $this->restockDateOf($saleElements));

        $this->receiver->receiveAll($order->getId(), null);

        self::assertSame('2027-03-01', $this->restockDateOf($saleElements));

        $this->receiver->cancelLastReception($order->getId(), null);

        self::assertSame('2026-12-06', $this->restockDateOf($saleElements), 'expected again');
    }

    /**
     * @param list<float> $quantities
     *
     * @return list<ProductSaleElements>
     */
    private function stocked(array $quantities): array
    {
        $saleElements = $this->saleElements($this->factory, \count($quantities));

        foreach ($saleElements as $index => $each) {
            $each->setQuantity($quantities[$index])->save($this->getPropelConnection());
        }

        return $saleElements;
    }

    /**
     * @param list<array{0: ProductSaleElements, 1: float}> $articles
     *
     * @return array{0: SupplierOrder, 1: list<SupplierOrderLine>}
     */
    private function sentOrderOf(array $articles, ?int $supplierId = null): array
    {
        $order = $this->service->createDraft($supplierId ?? $this->supplier()->getId());
        $lines = [];

        foreach ($articles as [$saleElements, $quantity]) {
            $lines[] = $this->service->addLine($order->getId(), $saleElements->getId(), $quantity, 'en_US');
        }

        return [$this->service->markSent($order->getId(), new \DateTimeImmutable('2026-12-01')), $lines];
    }

    /**
     * @return \Closure(): list<array{0: int, 1: float}> the alerts seen so far, listening stopped
     */
    private function recordLowStockAlerts(): \Closure
    {
        $alerts = [];
        $listener = static function (LowStockReachedEvent $event) use (&$alerts): void {
            $alerts[] = [$event->getProductSaleElementsId(), $event->getQuantity()];
            $event->stopPropagation();
        };
        $dispatcher = $this->getService(EventDispatcherInterface::class);
        $dispatcher->addListener(TheliaEvents::PRODUCT_SALE_ELEMENTS_LOW_STOCK_REACHED, $listener, 1000);

        return static function () use ($dispatcher, $listener, &$alerts): array {
            $dispatcher->removeListener(TheliaEvents::PRODUCT_SALE_ELEMENTS_LOW_STOCK_REACHED, $listener);

            return $alerts;
        };
    }
}
