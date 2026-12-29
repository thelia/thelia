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
use Thelia\Domain\Catalog\Stock\StockLevelAnnouncer;
use Thelia\Domain\Purchasing\Cost\ReferenceCostProvider;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderReceiver;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderService;
use Thelia\Model\Currency;
use Thelia\Model\Map\ProductSaleElementsTableMap;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Model\SupplierOrder;
use Thelia\Model\SupplierOrderLine;
use Thelia\Model\SupplierOrderLineQuery;
use Thelia\Model\SupplierOrderReception;
use Thelia\Model\SupplierOrderReceptionLineQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;
use Thelia\Test\Trait\RecordsSqlQueries;
use Thelia\Tests\Support\Stock\TestCallerTransaction;

/**
 * A reception turns the cost of a combination into the weighted average of the stock it had
 * and of what arrives, and its cancellation puts the cost of before back.
 */
final class SupplierOrderReceptionAverageCostTest extends IntegrationTestCase
{
    use PurchasingFixtures;
    use RecordsSqlQueries;
    use SupplierOrderFixtures;

    private FixtureFactory $factory;

    private SupplierOrderService $service;

    private SupplierOrderReceiver $receiver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->factory = $this->createFixtureFactory();
        $this->service = $this->getService(SupplierOrderService::class);
        $this->receiver = $this->getService(SupplierOrderReceiver::class);
        $this->getService(TestCallerTransaction::class)->ignoreTheLevelsOpenOn(Propel::getWriteConnection(ProductSaleElementsTableMap::DATABASE_NAME));
    }

    protected function tearDown(): void
    {
        $this->getService(StockLevelAnnouncer::class)->reset();
        $this->getService(TestCallerTransaction::class)->reset();

        parent::tearDown();
    }

    public function testTheCostBecomesTheAverageOfTheStockAndOfWhatArrives(): void
    {
        $saleElements = $this->article(stock: 100.0, cost: '3.000000');
        $order = $this->sentOrder($saleElements, [[10.0, '4.5']]);

        $this->receiver->receiveAll($order->getId(), null, true);

        self::assertSame('3.136364', $this->costOf($saleElements), '(100 × 3.00 + 10 × 4.50) / 110');
        self::assertSame(110.0, $this->stockOf($saleElements));
    }

    public function testWithoutStockTheCostBecomesThePriceReceived(): void
    {
        $saleElements = $this->article(stock: 0.0, cost: '3.000000');
        $order = $this->sentOrder($saleElements, [[10.0, '4.5']]);

        $this->receiver->receiveAll($order->getId(), null, true);

        self::assertSame('4.500000', $this->costOf($saleElements));
    }

    public function testAStockSoldBelowZeroIsNotAveraged(): void
    {
        $saleElements = $this->article(stock: -5.0, cost: '3.000000');
        $order = $this->sentOrder($saleElements, [[10.0, '4.5']]);

        $this->receiver->receiveAll($order->getId(), null, true);

        self::assertSame('4.500000', $this->costOf($saleElements), 'the units sold ahead are already out: nothing in stock carries the old cost');
    }

    public function testAStockSoldAsMuchBelowZeroAsWhatArrivesIsNoDivisionByZero(): void
    {
        $saleElements = $this->article(stock: -10.0, cost: '3.000000');
        $order = $this->sentOrder($saleElements, [[10.0, '4.5']]);

        $this->receiver->receiveAll($order->getId(), null, true);

        self::assertSame('4.500000', $this->costOf($saleElements));
        self::assertSame(0.0, $this->stockOf($saleElements));
    }

    public function testCancellingTheReceptionPutsTheCostOfBeforeBack(): void
    {
        $saleElements = $this->article(stock: 100.0, cost: '3.000000');
        $order = $this->sentOrder($saleElements, [[10.0, '4.5']]);
        $this->receiver->receiveAll($order->getId(), null, true);

        $this->receiver->cancelLastReception($order->getId(), null);

        self::assertSame('3.000000', $this->costOf($saleElements));
        self::assertSame(100.0, $this->stockOf($saleElements));
    }

    public function testAReceptionAskedNotToRecalculateLeavesTheCostAlone(): void
    {
        $saleElements = $this->article(stock: 100.0, cost: '3.000000');
        $order = $this->sentOrder($saleElements, [[10.0, '4.5']]);

        $this->receiver->receiveAll($order->getId(), null, false);

        self::assertSame('3.000000', $this->costOf($saleElements));
        self::assertSame(110.0, $this->stockOf($saleElements));
    }

    public function testTheAverageIsWhatTheReceptionLineKeepsForItsCancellation(): void
    {
        $saleElements = $this->article(stock: 100.0, cost: '3.000000');
        $order = $this->sentOrder($saleElements, [[10.0, '4.5']]);

        $reception = $this->receiver->receiveAll($order->getId(), null, true);

        $line = SupplierOrderReceptionLineQuery::create()->filterBySupplierOrderReceptionId($reception->getId())->findOne();
        self::assertSame('3.000000', $line?->getPurchasePriceBefore());
        self::assertSame('3.136364', $line?->getPurchasePriceWritten());
    }

    public function testWithoutAPurchasePriceThePriceOfTheMainSupplierIsTheCostOfTheStock(): void
    {
        $saleElements = $this->article(stock: 100.0, cost: null);
        $this->link($this->supplier(), $saleElements, ['price' => '3.000000', 'isMain' => 1]);
        $order = $this->sentOrder($saleElements, [[10.0, '4.5']]);

        $this->receiver->receiveAll($order->getId(), null, true);

        self::assertSame('3.136364', $this->costOf($saleElements), 'the cost the margins read until now');

        $this->receiver->cancelLastReception($order->getId(), null);

        self::assertNull($this->costOf($saleElements), 'no purchase price was entered before: the main supplier gives the cost again');
    }

    public function testWithoutAnyKnownCostTheCostBecomesThePriceReceived(): void
    {
        $saleElements = $this->article(stock: 100.0, cost: null);
        $order = $this->sentOrder($saleElements, [[10.0, '4.5']]);

        $this->receiver->receiveAll($order->getId(), null, true);

        self::assertSame('4.500000', $this->costOf($saleElements));
    }

    public function testACostOfZeroIsACost(): void
    {
        $saleElements = $this->article(stock: 100.0, cost: '0.000000');
        $order = $this->sentOrder($saleElements, [[10.0, '4.5']]);

        $this->receiver->receiveAll($order->getId(), null, true);

        self::assertSame('0.409091', $this->costOf($saleElements), '(100 × 0 + 10 × 4.50) / 110');
    }

    public function testTwoLinesOfTheSameArticleAreAddedUpBeforeTheAverage(): void
    {
        $saleElements = $this->article(stock: 100.0, cost: '3.000000');
        $order = $this->sentOrder($saleElements, [[10.0, '4.5'], [10.0, '6']]);

        $this->receiver->receiveAll($order->getId(), null, true);

        self::assertSame('3.375000', $this->costOf($saleElements), '(100 × 3.00 + 10 × 4.50 + 10 × 6.00) / 120');
        self::assertSame(120.0, $this->stockOf($saleElements));
    }

    public function testTwoReceptionsThenTwoCancellationsWalkTheCostBack(): void
    {
        $saleElements = $this->article(stock: 100.0, cost: '3.000000');
        $order = $this->sentOrder($saleElements, [[20.0, '4.5']]);
        $line = SupplierOrderLineQuery::create()->filterBySupplierOrderId($order->getId())->findOne() ?? self::fail('the order has its line');
        $this->receiver->receive($order->getId(), [$line->getId() => 10.0], null);
        self::assertSame('3.136364', $this->costOf($saleElements));

        $this->service->updateLine($line->getId(), 20.0, '6');
        $this->receiver->receiveAll($order->getId(), null);
        self::assertSame('3.375000', $this->costOf($saleElements), '(110 × 3.136364 + 10 × 6.00) / 120');

        $this->receiver->cancelLastReception($order->getId(), null);
        self::assertSame('3.136364', $this->costOf($saleElements));

        $this->receiver->cancelLastReception($order->getId(), null);
        self::assertSame('3.000000', $this->costOf($saleElements));
        self::assertSame(100.0, $this->stockOf($saleElements));
    }

    public function testAPriceInTheCurrencyOfTheSupplierIsConvertedBeforeTheAverage(): void
    {
        $saleElements = $this->article(stock: 100.0, cost: '3.000000');
        $other = $this->factory->currency(['code' => 'QQA', 'symbol' => 'Q', 'rate' => 2.0 * (float) Currency::getDefaultCurrency()->getRate(), 'byDefault' => 0]);
        $order = $this->sentOrder($saleElements, [[10.0, '9']], $this->supplier(['currencyId' => $other->getId()])->getId());

        $this->receiver->receiveAll($order->getId(), null, true);

        self::assertSame('3.136364', $this->costOf($saleElements), '9 in a currency worth half: 4.50 in the currency of the shop');
    }

    public function testALineWithoutPriceDoesNotMoveTheCost(): void
    {
        $saleElements = $this->article(stock: 100.0, cost: '3.000000');
        $order = $this->sentOrder($saleElements, [[10.0, null]]);

        $this->receiver->receiveAll($order->getId(), null, true);

        self::assertSame('3.000000', $this->costOf($saleElements));
    }

    public function testALineWithoutPriceNextToAPricedOneOfTheSameArticleLeavesTheAverageToThePricedOne(): void
    {
        $saleElements = $this->article(stock: 100.0, cost: '3.000000');
        $order = $this->sentOrder($saleElements, [[10.0, '4.5'], [10.0, null]]);

        $this->receiver->receiveAll($order->getId(), null, true);

        self::assertSame('3.136364', $this->costOf($saleElements), 'the units without price come into stock, the cost is the one the priced line gives');
        self::assertSame(120.0, $this->stockOf($saleElements));
    }

    public function testTheCostOfMoreArticlesWithoutPurchasePriceCostsNoMoreQueries(): void
    {
        $one = $this->ordersOfArticlesPricedByTheirMainSupplier(1);
        $four = $this->ordersOfArticlesPricedByTheirMainSupplier(4);

        // Each measure starts as cold as the other: the provider remembers whether any main supplier has a price.
        $this->getService(ReferenceCostProvider::class)->reset();
        $receivingOne = $this->recordSqlQueries(fn (): SupplierOrderReception => $this->receiver->receiveAll($one->getId(), null, true));
        $this->getService(ReferenceCostProvider::class)->reset();
        $receivingFour = $this->recordSqlQueries(fn (): SupplierOrderReception => $this->receiver->receiveAll($four->getId(), null, true));

        self::assertCount(\count($receivingOne), $receivingFour, 'the stock, the costs and the prices of the main suppliers are read for all the lines at once');
    }

    /**
     * A sent order of articles in stock at no purchase price, each priced by its own main supplier.
     */
    private function ordersOfArticlesPricedByTheirMainSupplier(int $count): SupplierOrder
    {
        $saleElements = $this->saleElements($this->factory, $count);
        $order = $this->service->createDraft($this->supplier()->getId());

        foreach ($saleElements as $each) {
            $each->setQuantity(100.0)->setPurchasePrice(null)->save($this->getPropelConnection());
            $this->link($this->supplier(), $each, ['price' => '3.000000', 'isMain' => 1]);
            $line = $this->service->addLine($order->getId(), $each->getId(), 10.0, 'en_US');
            $this->service->updateLine($line->getId(), 10.0, '4.5');
        }

        return $this->service->markSent($order->getId(), new \DateTimeImmutable('2026-12-01'));
    }

    private function article(float $stock, ?string $cost): ProductSaleElements
    {
        [$saleElements] = $this->saleElements($this->factory);
        $saleElements->setQuantity($stock)->setPurchasePrice($cost)->save($this->getPropelConnection());

        return $saleElements;
    }

    /**
     * A sent order of the article, one line per quantity and unit price. The service merges an
     * article added twice: the second line of the same article is written as an import would.
     *
     * @param list<array{0: float, 1: string|null}> $lines
     */
    private function sentOrder(ProductSaleElements $saleElements, array $lines, ?int $supplierId = null): SupplierOrder
    {
        $order = $this->service->createDraft($supplierId ?? $this->supplier()->getId());

        foreach ($lines as $index => [$quantity, $unitPrice]) {
            if (0 === $index) {
                $line = $this->service->addLine($order->getId(), $saleElements->getId(), $quantity, 'en_US');
                $this->service->updateLine($line->getId(), $quantity, $unitPrice);

                continue;
            }

            (new SupplierOrderLine())
                ->setSupplierOrderId($order->getId())
                ->setProductSaleElementsId($saleElements->getId())
                ->setProductSaleElementsRef((string) $saleElements->getRef())
                ->setTitle('Second line')
                ->setQuantity($quantity)
                ->setUnitPrice($unitPrice)
                ->setPosition($index + 1)
                ->save($this->getPropelConnection());
        }

        return $this->service->markSent($order->getId(), new \DateTimeImmutable('2026-12-01'));
    }

    private function costOf(ProductSaleElements $saleElements): ?string
    {
        ProductSaleElementsTableMap::removeInstanceFromPool($saleElements->getId());

        return ProductSaleElementsQuery::create()->findPk($saleElements->getId())?->getPurchasePrice();
    }
}
