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

use Propel\Runtime\Connection\ConnectionFactory;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Catalog\Stock\OutOfStockPolicy;
use Thelia\Domain\Purchasing\Enum\SupplierSendingMode;
use Thelia\Domain\Purchasing\SupplierOrder\SaleTriggeredSupplierOrders;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderService;
use Thelia\Model\CategoryQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Currency;
use Thelia\Model\CustomerQuery;
use Thelia\Model\Map\SupplierOrderTableMap;
use Thelia\Model\Order;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderStatus;
use Thelia\Model\OrderStatusQuery;
use Thelia\Model\ProductQuery;
use Thelia\Model\ProductSaleElementsSupplier;
use Thelia\Model\Supplier;
use Thelia\Model\SupplierOrderQuery;
use Thelia\Model\SupplierQuery;
use Thelia\Model\TaxRuleQuery;
use Thelia\Test\IntegrationTestCase;
use Thelia\Tests\Integration\Domain\OrderReturn\CompetingRequestTrait;

/**
 * Customer orders paid, edited or cancelled while another session pays, sends or edits: what is
 * ordered from the supplier is what the sales lack, once. The rows are committed, and removed after.
 */
final class SaleTriggeredSupplierOrdersConcurrencyTest extends IntegrationTestCase
{
    use CompetingRequestTrait;

    protected bool $useTransaction = false;

    private const int LOCK_WAIT_TIMEOUT = 1;

    private ConnectionInterface $otherSession;

    private ConnectionInterface $mainConnection;

    private string $previousLockWaitTimeout = '50';

    private Supplier $supplier;

    private int $saleElementsId;

    /** @var array{product: int, category: int, taxRule: int} */
    private array $catalog;

    /** @var list<Order> */
    private array $orders = [];

    protected function setUp(): void
    {
        parent::setUp();

        $serviceContainer = Propel::getServiceContainer();
        $connectionManager = $serviceContainer->getConnectionManager(SupplierOrderTableMap::DATABASE_NAME);

        if (!$connectionManager instanceof ConnectionManagerSingle) {
            self::markTestSkipped('The test database is not served by a single-connection manager.');
        }

        $this->otherSession = ConnectionFactory::create($connectionManager->getConfiguration(), $serviceContainer->getAdapter(SupplierOrderTableMap::DATABASE_NAME));
        $this->mainConnection = Propel::getWriteConnection(SupplierOrderTableMap::DATABASE_NAME);
        $this->previousLockWaitTimeout = (string) $this->mainConnection->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn();
        $this->mainConnection->exec('SET SESSION innodb_lock_wait_timeout = '.self::LOCK_WAIT_TIMEOUT);

        $factory = $this->createFixtureFactory();
        $category = $factory->category();
        // A tax rule of its own: the one the factory hands out by default is the shop's, never deleted.
        $taxRule = $factory->taxRule(['isDefault' => false]);
        $product = $factory->product($category, $taxRule, Currency::getDefaultCurrency());
        $this->catalog = ['product' => (int) $product->getId(), 'category' => (int) $category->getId(), 'taxRule' => (int) $taxRule->getId()];
        $saleElements = $product->getDefaultSaleElements();
        $saleElements->setQuantity(0.0)->setOutOfStockPolicy(OutOfStockPolicy::OrderFromSupplier->value)->save();
        $this->saleElementsId = (int) $saleElements->getId();
        $this->supplier = new Supplier();
        $this->supplier->setName('Concurrent supplier')->setActive(1)->setCurrencyId(Currency::getDefaultCurrency()->getId())->save();
        (new ProductSaleElementsSupplier())->setSupplierId($this->supplier->getId())->setProductSaleElementsId($this->saleElementsId)->setIsMain(1)->save();
    }

    protected function tearDown(): void
    {
        try {
            $this->stopCompetingRequest();

            while ($this->otherSession->inTransaction()) {
                $this->otherSession->rollBack();
            }

            while ($this->mainConnection->inTransaction()) {
                $this->mainConnection->rollBack();
            }

            $this->mainConnection->exec('SET SESSION innodb_lock_wait_timeout = '.(int) $this->previousLockWaitTimeout);
            SupplierOrderQuery::create()->filterBySupplierId($this->supplier->getId())->delete();
            $this->mainConnection->exec("DELETE FROM `order_sequence` WHERE `name` = '".$this->turnOfTheSupplier()."'");

            foreach ($this->orders as $order) {
                OrderQuery::create()->filterById($order->getId())->delete();
                CustomerQuery::create()->filterById($order->getCustomerId())->delete();
            }

            ProductQuery::create()->filterById($this->catalog['product'])->delete();
            SupplierQuery::create()->filterById($this->supplier->getId())->delete();
            CategoryQuery::create()->filterById($this->catalog['category'])->delete();
            TaxRuleQuery::create()->filterById($this->catalog['taxRule'])->delete();
        } finally {
            parent::tearDown();
        }
    }

    public function testASaleDoesNotOrderAgainWhatIsBeingEmailedForAnotherOne(): void
    {
        $this->supplier->setSendingMode(SupplierSendingMode::Automatic->value)->save();
        $first = $this->paidOrder(1.0);
        [$leaving] = $this->createFor($first);
        $second = $this->paidOrder(1.0);

        // The e-mail of the first is on its way: its order is held, and still a draft for the others.
        $this->otherSession->beginTransaction();
        $this->otherSession->exec("UPDATE `supplier_order` SET `state` = 'sent' WHERE `id` = ".(int) $leaving->getId());

        $this->createFor($second);
        $this->otherSession->commit();

        self::assertSame([1.0], $this->quantitiesFor($second), 'Two sold, two ordered.');
    }

    public function testADraftThatNeverLeftTakesTheLaterSaleToo(): void
    {
        $this->supplier->setSendingMode(SupplierSendingMode::Automatic->value)->save();
        [$stuck] = $this->createFor($this->paidOrder(1.0));
        $this->otherSession->exec("UPDATE `supplier_order` SET `created_at` = '".(new \DateTimeImmutable('-1 hour'))->format('Y-m-d H:i:s')."' WHERE `id` = ".(int) $stuck->getId());
        $second = $this->paidOrder(1.0);

        [$draft] = $this->createFor($second);

        self::assertSame($stuck->getId(), $draft->getId());
        self::assertSame([2.0], $this->quantitiesFor($second));
    }

    public function testADraftCancelledWhileItsHourComesIsNotToldAsAFailedSending(): void
    {
        $storeEmail = ConfigQuery::read('store_email');
        ConfigQuery::write('store_email', 'shop@acme.example');
        $this->supplier->setSendingMode(SupplierSendingMode::Automatic->value)->setOrderEmail('orders@acme.example')->save();
        $pooling = Propel::isInstancePoolingEnabled();
        Propel::enableInstancePooling();

        try {
            [$draft] = $this->createFor($this->paidOrder(1.0));
            $draft->setCreatedAt(new \DateTimeImmutable('-2 days'))->save();
            $this->compete([['lock', 'supplier_order', $draft->getId()]], [['update', 'supplier_order', $draft->getId(), ['state' => 'cancelled']]]);

            $sent = $this->getService(SaleTriggeredSupplierOrders::class)->sendDue();

            $this->finishCompetingRequest();
        } finally {
            $pooling || Propel::disableInstancePooling();
            ConfigQuery::write('store_email', $storeEmail);
        }

        self::assertSame([], $sent);
        self::assertSame(['state' => 'cancelled', 'alert' => null], $this->otherSession->query('SELECT `state`, `alert` FROM `supplier_order` WHERE `id` = '.(int) $draft->getId())->fetch(\PDO::FETCH_ASSOC));
    }

    public function testASaleIsOrderedWhileAnotherSupplierOrderOfTheArticleIsBeingEmailed(): void
    {
        [$leaving] = $this->createFor($this->paidOrder(1.0));
        $second = $this->paidOrder(1.0);
        $this->otherSession->beginTransaction();
        $this->otherSession->exec("UPDATE `supplier_order` SET `state` = 'sent' WHERE `id` = ".(int) $leaving->getId());

        $this->createFor($second);

        self::assertCount(1, $this->quantitiesFor($second), 'The sale does not wait for the mail server.');
    }

    public function testTheSamePaymentHandledTwiceAtOnceOrdersOnce(): void
    {
        $order = $this->paidOrder(2.0);
        $this->competeWithTheSaleOf($order, 2.0);

        $created = $this->createFor($order);

        $this->finishCompetingRequest();
        self::assertSame([], $created);
        self::assertSame([2.0], $this->quantitiesFor($order));
    }

    public function testTwoSalesPaidAtOnceOpenOneDraft(): void
    {
        $other = $this->paidOrder(2.0);
        $order = $this->paidOrder(1.0);
        $this->competeWithTheSaleOf($other, 2.0);

        [$draft] = $this->createFor($order);

        $this->finishCompetingRequest();
        self::assertSame('CONCURRENT-1', $draft->getRef(), 'The sale joins the draft the other one has just opened.');
        self::assertSame([3.0], $this->quantitiesFor($order));
    }

    public function testAPaymentConfirmedTwiceTakesTheStockAndOrdersOnce(): void
    {
        $order = $this->order(OrderStatus::CODE_NOT_PAID, 2.0);
        $paid = (int) OrderStatusQuery::create()->findOneByCode(OrderStatus::CODE_PAID)?->getId();
        $this->compete(
            [['lock', 'order', $order->getId()]],
            [
                ['update', 'product_sale_elements', $this->saleElementsId, ['quantity' => -2]],
                ['update', 'order', $order->getId(), ['status_id' => $paid]],
            ],
        );

        $event = new OrderEvent($order);
        $event->setStatus($paid);
        $this->getService('event_dispatcher')->dispatch($event, TheliaEvents::ORDER_UPDATE_STATUS);

        $this->finishCompetingRequest();
        self::assertSame(-2.0, (float) $this->otherSession->query('SELECT `quantity` FROM `product_sale_elements` WHERE `id` = '.$this->saleElementsId)->fetchColumn());
        self::assertSame([], $this->quantitiesFor($order), 'The one that moved the order orders from the supplier, not this one.');
    }

    public function testASaleGivenUpByTheDatabaseInADeadlockIsOrderedAllTheSame(): void
    {
        $order = $this->paidOrder(1.0);
        $sequence = "INSERT INTO `order_sequence` (`name`, `current_value`) VALUES ('supplier_order_ref', LAST_INSERT_ID(1)) ON DUPLICATE KEY UPDATE `current_value` = LAST_INSERT_ID(`current_value` + 1)";
        $this->compete([['ballast', 30], ['sql', $sequence]], [['lock', 'product_sale_elements', $this->saleElementsId]], false);

        $this->createFor($order);

        $this->finishCompetingRequest();
        self::assertSame([1.0], $this->quantitiesFor($order));
    }

    public function testAnOrderEditedWhileItsDraftIsBeingEmailedAddsNothingToWhatLeft(): void
    {
        $order = $this->paidOrder(5.0);
        [$draft] = $this->createFor($order);
        $this->otherSession->exec('UPDATE `order_product` SET `quantity` = 7 WHERE `order_id` = '.(int) $order->getId());
        $this->otherSession->exec('UPDATE `product_sale_elements` SET `quantity` = `quantity` - 2 WHERE `id` = '.$this->saleElementsId);
        $this->otherSession->beginTransaction();
        $this->otherSession->exec("UPDATE `supplier_order` SET `state` = 'sent' WHERE `id` = ".(int) $draft->getId());

        $this->createFor($order);
        $this->otherSession->commit();

        self::assertSame([5.0, 2.0], $this->quantitiesFor($order), 'The supplier was sent five: the two more go in a new order.');
    }

    /**
     * @return list<\Thelia\Model\SupplierOrder>
     */
    private function createFor(Order $order): array
    {
        return $this->getService(SaleTriggeredSupplierOrders::class)->createFor($order);
    }

    /** A paid order whose units left the stock. */
    private function paidOrder(float $quantity): Order
    {
        $order = $this->order(OrderStatus::CODE_PAID, $quantity);
        $this->otherSession->exec('UPDATE `product_sale_elements` SET `quantity` = `quantity` - '.$quantity.' WHERE `id` = '.$this->saleElementsId);

        return $order;
    }

    private function order(string $statusCode, float $quantity): Order
    {
        $factory = $this->createFixtureFactory();
        $order = $factory->order(null, ['statusCode' => $statusCode]);
        $this->orders[] = $order;
        $factory->orderProduct($order, ['productSaleElementsId' => $this->saleElementsId, 'quantity' => $quantity, 'lineType' => OrderProduct::LINE_TYPE_PRODUCT]);

        return $order;
    }

    /**
     * @return list<float> the quantity of each supplier order line the order asked for
     */
    private function quantitiesFor(Order $order): array
    {
        return array_map(floatval(...), $this->mainConnection->query('SELECT `line`.`quantity` FROM `supplier_order_line` `line` INNER JOIN `supplier_order_line_order` `asked` ON `asked`.`supplier_order_line_id` = `line`.`id` WHERE `asked`.`order_id` = '.(int) $order->getId().' ORDER BY `line`.`id`')->fetchAll(\PDO::FETCH_COLUMN));
    }

    /** Another request in the turn of the supplier: it opens the draft for an order while the request under test waits. */
    private function competeWithTheSaleOf(Order $order, float $quantity): void
    {
        $this->compete(
            [['sql', "INSERT INTO `order_sequence` (`name`, `current_value`) VALUES ('".$this->turnOfTheSupplier()."', 1)"]],
            [
                ['sql', 'INSERT INTO `supplier_order` (`ref`, `supplier_id`, `currency_id`, `state`, `sale_triggered`, `updates_restock_date`, `resend_needed`, `created_at`, `updated_at`) VALUES (\'CONCURRENT-1\', '.$this->supplier->getId().', '.$this->supplier->getCurrencyId().", 'draft', 1, 1, 0, NOW(), NOW())"],
                ['sql', $this->lineOn('LAST_INSERT_ID()', $quantity)],
                ['sql', 'INSERT INTO `supplier_order_line_order` (`supplier_order_line_id`, `order_id`, `quantity`) VALUES (LAST_INSERT_ID(), '.$order->getId().', '.$quantity.')'],
            ],
        );
    }

    private function turnOfTheSupplier(): string
    {
        return SupplierOrderService::SALE_DRAFT_SEQUENCE.$this->supplier->getId();
    }

    private function lineOn(string $supplierOrderId, float $quantity): string
    {
        return \sprintf("INSERT INTO `supplier_order_line` (`supplier_order_id`, `product_sale_elements_id`, `product_sale_elements_ref`, `title`, `quantity`, `received_quantity`, `position`, `created_at`, `updated_at`) VALUES (%s, %d, 'REF', 'Title', %F, 0, 1, NOW(), NOW())", $supplierOrderId, $this->saleElementsId, $quantity);
    }

    /**
     * @param list<list<mixed>> $before
     * @param list<list<mixed>> $onceWaiting
     */
    private function compete(array $before, array $onceWaiting, bool $commit = true): void
    {
        $this->mainConnection->exec('SET SESSION innodb_lock_wait_timeout = 20');
        $this->startCompetingRequest((int) $this->mainConnection->query('SELECT CONNECTION_ID()')->fetchColumn(), $before, $onceWaiting, $commit);
    }

    /**
     * What CompetingRequestTrait needs: the configuration of the test database.
     *
     * @return array{dsn: string, user?: string, password?: string}
     */
    private function secondConnectionConfiguration(): array
    {
        $connectionManager = Propel::getServiceContainer()->getConnectionManager(SupplierOrderTableMap::DATABASE_NAME);
        self::assertInstanceOf(ConnectionManagerSingle::class, $connectionManager);

        return $connectionManager->getConfiguration();
    }
}
