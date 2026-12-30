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

use Propel\Runtime\Connection\ConnectionFactory;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\Event\Payment\ManageStockOnCreationEvent;
use Thelia\Core\Event\ProductSaleElement\StockLevelChange;
use Thelia\Core\Event\ProductSaleElement\StockLevelChangedEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Catalog\Product\PSEFacade;
use Thelia\Domain\Order\Exception\StockShortageException;
use Thelia\Model\CategoryQuery;
use Thelia\Model\Currency;
use Thelia\Model\CustomerQuery;
use Thelia\Model\Map\ProductSaleElementsTableMap;
use Thelia\Model\Order;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderStatus;
use Thelia\Model\OrderStatusQuery;
use Thelia\Model\ProductQuery;
use Thelia\Model\SaleUnitQuery;
use Thelia\Model\TaxRuleQuery;
use Thelia\Test\ActionIntegrationTestCase;
use Thelia\Tests\Integration\Domain\OrderReturn\CompetingRequestTrait;

/**
 * A stock moved by a change of order status, or by the facade, while another request moves the
 * same stock: both movements count. The other request holds the row of the stock until the one
 * under test is seen waiting for it, then writes and commits. The rows are committed, and removed after.
 */
final class StockMovementConcurrencyTest extends ActionIntegrationTestCase
{
    use CompetingRequestTrait;

    protected bool $useTransaction = false;

    private ConnectionInterface $mainConnection;

    private ConnectionInterface $otherSession;

    /** @var array{product: int, category: int, taxRule: int} */
    private array $catalog;

    private int $saleElementsId;

    private ?int $saleUnitId = null;

    /** @var list<Order> */
    private array $orders = [];

    /** @var list<StockLevelChange> */
    private array $changes = [];

    /** @var list<array{string, \Closure}> */
    private array $listeners = [];

    protected function setUp(): void
    {
        parent::setUp();

        $serviceContainer = Propel::getServiceContainer();
        $connectionManager = $serviceContainer->getConnectionManager(ProductSaleElementsTableMap::DATABASE_NAME);

        if (!$connectionManager instanceof ConnectionManagerSingle) {
            self::markTestSkipped('The test database is not served by a single-connection manager.');
        }

        $this->otherSession = ConnectionFactory::create($connectionManager->getConfiguration(), $serviceContainer->getAdapter(ProductSaleElementsTableMap::DATABASE_NAME));
        $this->mainConnection = Propel::getWriteConnection(ProductSaleElementsTableMap::DATABASE_NAME);

        $category = $this->factory->category();
        // A tax rule of its own: the one the factory hands out by default is the shop's, never deleted.
        $taxRule = $this->factory->taxRule(['isDefault' => false]);
        $product = $this->factory->product($category, $taxRule, Currency::getDefaultCurrency());
        $this->catalog = ['product' => (int) $product->getId(), 'category' => (int) $category->getId(), 'taxRule' => (int) $taxRule->getId()];
        $this->saleElementsId = (int) $product->getDefaultSaleElements()->getId();

        $this->listen(TheliaEvents::PRODUCT_SALE_ELEMENTS_STOCK_CHANGED, function (StockLevelChangedEvent $event): void {
            $this->changes = [...$this->changes, ...$event->getChanges()];
        });
    }

    protected function tearDown(): void
    {
        try {
            $this->stopCompetingRequest();

            foreach ($this->listeners as [$eventName, $listener]) {
                $this->dispatcher->removeListener($eventName, $listener);
            }

            while ($this->mainConnection->inTransaction()) {
                $this->mainConnection->rollBack();
            }

            foreach ($this->orders as $order) {
                OrderQuery::create()->filterById($order->getId())->delete();
                CustomerQuery::create()->filterById($order->getCustomerId())->delete();
            }

            ProductQuery::create()->filterById($this->catalog['product'])->delete();
            CategoryQuery::create()->filterById($this->catalog['category'])->delete();
            TaxRuleQuery::create()->filterById($this->catalog['taxRule'])->delete();
            SaleUnitQuery::create()->filterById($this->saleUnitId ?? 0)->delete();
        } finally {
            parent::tearDown();
        }
    }

    public function testAnOrderCancelledWhileASupplierDeliversKeepsWhatWasDelivered(): void
    {
        $this->storeTheStock(3.0);
        $order = $this->order(OrderStatus::CODE_PAID, 1.0);
        $this->whileTheStockIsHeldBy('`quantity` + 5');

        $this->changeStatus($order, OrderStatus::CODE_CANCELED);

        $this->finishCompetingRequest();
        self::assertSame(9.0, $this->stock());
        self::assertEquals([new StockLevelChange($this->saleElementsId, 8.0, 9.0)], $this->changes, 'Told from the stock it found, not from the one read before.');
    }

    public function testAnOrderPaidWhileAnotherOneIsTakesItsOwnUnitsToo(): void
    {
        $this->takeTheStockAtThePayment();
        $this->storeTheStock(100.0);
        $order = $this->order(OrderStatus::CODE_NOT_PAID, 2.0);
        $this->whileTheStockIsHeldBy('`quantity` - 1');

        $this->changeStatus($order, OrderStatus::CODE_PAID);

        $this->finishCompetingRequest();
        self::assertSame(97.0, $this->stock());
        self::assertEquals([new StockLevelChange($this->saleElementsId, 99.0, 97.0)], $this->changes);
    }

    public function testTheLastUnitIsNotSoldTwiceWhenTheStockIsTakenAtThePayment(): void
    {
        $this->takeTheStockAtThePayment();
        $this->storeTheStock(1.0);
        $order = $this->order(OrderStatus::CODE_NOT_PAID, 1.0);
        $this->whileTheStockIsHeldBy('`quantity` - 1');

        try {
            $this->changeStatus($order, OrderStatus::CODE_PAID);
            self::fail('The last unit was sold twice.');
        } catch (StockShortageException) {
        }

        $this->finishCompetingRequest();
        self::assertSame(0.0, $this->stock());
        self::assertSame(OrderStatus::CODE_NOT_PAID, OrderQuery::create()->findPk($order->getId())?->getOrderStatus()->getCode());
    }

    public function testTheOwnStockOfASaleUnitCountsBothMovements(): void
    {
        $this->storeTheStock(50.0);
        $order = $this->order(OrderStatus::CODE_PAID, 1.0);
        $saleUnit = $this->factory->saleUnit();
        $this->saleUnitId = (int) $saleUnit->getId();
        $this->factory->saleUnitProductSaleElements($saleUnit, ProductQuery::create()->findPk($this->catalog['product'])->getDefaultSaleElements(), 3.0);
        $order->setSaleUnitId($this->saleUnitId)->save();
        $ownRow = 'WHERE `sale_unit_id` = '.$this->saleUnitId;
        $this->compete(
            // Writing the row as it is holds it.
            [['sql', 'UPDATE `sale_unit_product_sale_elements` SET `quantity` = `quantity` '.$ownRow]],
            [['sql', 'UPDATE `sale_unit_product_sale_elements` SET `quantity` = `quantity` + 5 '.$ownRow]],
        );

        $this->changeStatus($order, OrderStatus::CODE_CANCELED);

        $this->finishCompetingRequest();
        self::assertSame(9.0, (float) $this->otherSession->query('SELECT `quantity` FROM `sale_unit_product_sale_elements` '.$ownRow)->fetchColumn());
        self::assertSame(50.0, $this->stock());
    }

    public function testTheStockMovedThroughTheFacadeCountsBothMovements(): void
    {
        $facade = $this->getService(PSEFacade::class);
        $this->storeTheStock(10.0);

        $this->whileTheStockIsHeldBy('`quantity` + 5');
        $facade->increaseStock($this->saleElementsId, 1.0);
        $this->finishCompetingRequest();
        self::assertSame(16.0, $this->stock());

        $this->whileTheStockIsHeldBy('`quantity` + 5');
        $facade->decreaseStock($this->saleElementsId, 1.0);
        $this->finishCompetingRequest();
        self::assertSame(20.0, $this->stock());

        $this->whileTheStockIsHeldBy('`quantity` + 5');
        $facade->updateStock($this->saleElementsId, 7.0);
        $this->finishCompetingRequest();
        self::assertSame(7.0, $this->stock(), 'A stock the caller sets is the one it sets.');

        self::assertEquals([
            new StockLevelChange($this->saleElementsId, 15.0, 16.0),
            new StockLevelChange($this->saleElementsId, 21.0, 20.0),
            new StockLevelChange($this->saleElementsId, 25.0, 7.0),
        ], $this->changes);
    }

    /** Another request holds the stock, and writes it once this one waits for it. */
    private function whileTheStockIsHeldBy(string $newQuantity): void
    {
        $this->compete(
            [['lock', 'product_sale_elements', $this->saleElementsId]],
            [['sql', 'UPDATE `product_sale_elements` SET `quantity` = '.$newQuantity.' WHERE `id` = '.$this->saleElementsId]],
        );
    }

    /**
     * @param list<list<mixed>> $before
     * @param list<list<mixed>> $onceWaiting
     */
    private function compete(array $before, array $onceWaiting): void
    {
        $this->startCompetingRequest((int) $this->mainConnection->query('SELECT CONNECTION_ID()')->fetchColumn(), $before, $onceWaiting);
    }

    private function order(string $statusCode, float $quantity): Order
    {
        $order = $this->factory->order(null, ['statusCode' => $statusCode]);
        $this->orders[] = $order;
        $this->factory->orderProduct($order, ['productSaleElementsId' => $this->saleElementsId, 'quantity' => $quantity]);

        return $order;
    }

    private function changeStatus(Order $order, string $statusCode): void
    {
        $this->dispatcher->dispatch(
            (new OrderEvent($order))->setStatus((int) OrderStatusQuery::create()->findOneByCode($statusCode)?->getId()),
            TheliaEvents::ORDER_UPDATE_STATUS,
        );
    }

    private function takeTheStockAtThePayment(): void
    {
        $this->listen(
            TheliaEvents::getModuleEvent(TheliaEvents::MODULE_PAYMENT_MANAGE_STOCK, 'Cheque'),
            static fn (ManageStockOnCreationEvent $event) => $event->setManageStock(false),
        );
    }

    private function listen(string $eventName, \Closure $listener): void
    {
        $this->dispatcher->addListener($eventName, $listener);
        $this->listeners[] = [$eventName, $listener];
    }

    private function storeTheStock(float $quantity): void
    {
        $this->mainConnection->exec('UPDATE `product_sale_elements` SET `quantity` = '.$quantity.' WHERE `id` = '.$this->saleElementsId);
        ProductSaleElementsTableMap::clearInstancePool();
    }

    private function stock(): float
    {
        return (float) $this->otherSession->query('SELECT `quantity` FROM `product_sale_elements` WHERE `id` = '.$this->saleElementsId)->fetchColumn();
    }

    /**
     * What CompetingRequestTrait needs: the configuration of the test database.
     *
     * @return array{dsn: string, user?: string, password?: string}
     */
    private function secondConnectionConfiguration(): array
    {
        $connectionManager = Propel::getServiceContainer()->getConnectionManager(ProductSaleElementsTableMap::DATABASE_NAME);
        self::assertInstanceOf(ConnectionManagerSingle::class, $connectionManager);

        return $connectionManager->getConfiguration();
    }
}
