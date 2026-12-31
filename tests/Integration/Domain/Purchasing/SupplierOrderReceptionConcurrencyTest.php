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
use Propel\Runtime\Connection\ConnectionFactory;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Thelia\Domain\Purchasing\SupplierOrder\Exception\SupplierOrderRefusedException;
use Thelia\Domain\Purchasing\SupplierOrder\SaleTriggeredSupplierOrders;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderReceiver;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderService;
use Thelia\Model\CategoryQuery;
use Thelia\Model\Currency;
use Thelia\Model\CustomerQuery;
use Thelia\Model\Map\SupplierOrderTableMap;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderStatus;
use Thelia\Model\Product;
use Thelia\Model\ProductQuery;
use Thelia\Model\SupplierOrderQuery;
use Thelia\Model\SupplierQuery;
use Thelia\Model\TaxRuleQuery;
use Thelia\Test\IntegrationTestCase;
use Thelia\Tests\Integration\Domain\OrderReturn\CompetingRequestTrait;

/**
 * Two receptions of the same order, from two sessions: the second waits for the first and reads
 * what it left, so the stock is never raised twice. A sending that fails is read from another
 * session too: only what was committed counts. The rows are committed, and removed after.
 */
final class SupplierOrderReceptionConcurrencyTest extends IntegrationTestCase
{
    use CompetingRequestTrait;

    protected bool $useTransaction = false;

    private const int LOCK_WAIT_TIMEOUT = 1;

    private ConnectionInterface $otherSession;

    private ConnectionInterface $mainConnection;

    private string $previousLockWaitTimeout = '50';

    private ?int $orderId = null;

    private ?int $supplierId = null;

    private ?int $productId = null;

    private ?int $categoryId = null;

    private ?int $taxRuleId = null;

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

            if (null !== $this->supplierId) {
                SupplierOrderQuery::create()->filterBySupplierId($this->supplierId)->delete();
            }

            if (null !== $this->productId) {
                ProductQuery::create()->filterById($this->productId)->delete();
            }

            if (null !== $this->supplierId) {
                SupplierQuery::create()->filterById($this->supplierId)->delete();
            }

            if (null !== $this->categoryId) {
                CategoryQuery::create()->filterById($this->categoryId)->delete();
            }

            if (null !== $this->taxRuleId) {
                TaxRuleQuery::create()->filterById($this->taxRuleId)->delete();
            }
        } finally {
            parent::tearDown();
        }
    }

    public function testTwoReceptionsOfEverythingDoNotAddTheStockTwice(): void
    {
        $product = $this->committedProduct();
        $saleElements = $product->getDefaultSaleElements();
        $saleElements->setQuantity(3.0)->save();

        $supplier = new \Thelia\Model\Supplier();
        $supplier->setName('Concurrent supplier')->setCurrencyId(Currency::getDefaultCurrency()->getId())->save();
        $this->supplierId = $supplier->getId();

        $service = $this->getService(SupplierOrderService::class);
        $receiver = $this->getService(SupplierOrderReceiver::class);
        $order = $service->createDraft($supplier->getId());
        $this->orderId = $order->getId();
        $line = $service->addLine($order->getId(), $saleElements->getId(), 5.0, 'en_US');
        $service->markSent($order->getId(), new \DateTimeImmutable('2026-12-01'));

        // Another admin clicked "Everything received" first: their reception holds the order. Once
        // this one is seen waiting for it, theirs brings the five units in and ends.
        $this->mainConnection->exec('SET SESSION innodb_lock_wait_timeout = 20');
        $this->startCompetingRequest(
            (int) $this->mainConnection->query('SELECT CONNECTION_ID()')->fetchColumn(),
            [['lock', 'supplier_order', $order->getId()]],
            [
                ['update', 'product_sale_elements', $saleElements->getId(), ['quantity' => 8]],
                ['update', 'supplier_order_line', $line->getId(), ['received_quantity' => 5]],
                ['update', 'supplier_order', $order->getId(), ['state' => 'received']],
            ],
        );

        try {
            $receiver->receiveAll($order->getId(), null);
            self::fail('Once the first reception is in, nothing is left to receive.');
        } catch (SupplierOrderRefusedException $refused) {
            self::assertSame(SupplierOrderRefusedException::NOT_EDITABLE, $refused->getReason());
        }

        $this->finishCompetingRequest();
        self::assertSame(8.0, $this->stockOf($saleElements->getId()), 'three plus five, not three plus ten');
    }

    public function testTwoStorekeepersReceivingTheSameLineFromTheSameScreenAddItOnce(): void
    {
        $product = $this->committedProduct();
        $saleElements = $product->getDefaultSaleElements();
        $saleElements->setQuantity(0.0)->save();

        $supplier = new \Thelia\Model\Supplier();
        $supplier->setName('Concurrent supplier')->setCurrencyId(Currency::getDefaultCurrency()->getId())->save();
        $this->supplierId = $supplier->getId();

        $service = $this->getService(SupplierOrderService::class);
        $receiver = $this->getService(SupplierOrderReceiver::class);
        $order = $service->createDraft($supplier->getId());
        $this->orderId = $order->getId();
        $line = $service->addLine($order->getId(), $saleElements->getId(), 5.0, 'en_US');
        $service->markSent($order->getId(), new \DateTimeImmutable('2026-12-01'));

        // Both opened the order with nothing received. The other one validates first and holds
        // the order while it brings its two units in; this one waits, then reads what it left.
        $this->mainConnection->exec('SET SESSION innodb_lock_wait_timeout = 20');
        $this->startCompetingRequest(
            (int) $this->mainConnection->query('SELECT CONNECTION_ID()')->fetchColumn(),
            [['lock', 'supplier_order', $order->getId()]],
            [
                ['update', 'product_sale_elements', $saleElements->getId(), ['quantity' => 2]],
                ['update', 'supplier_order_line', $line->getId(), ['received_quantity' => 2]],
                ['update', 'supplier_order', $order->getId(), ['state' => 'partially_received']],
            ],
        );

        try {
            $receiver->receive($order->getId(), [$line->getId() => 2.0], null, true, [$line->getId() => 0.0]);
            self::fail('What this screen showed was received meanwhile: nothing is received.');
        } catch (SupplierOrderRefusedException $refused) {
            self::assertSame(SupplierOrderRefusedException::RECEPTION_CHANGED, $refused->getReason());
        }

        $this->finishCompetingRequest();
        self::assertSame(2.0, $this->stockOf($saleElements->getId()), 'the two of the first storekeeper, not four');
    }

    public function testASecondPartialReceptionReadsWhatTheFirstLeft(): void
    {
        $product = $this->committedProduct();
        $saleElements = $product->getDefaultSaleElements();
        $saleElements->setQuantity(0.0)->save();

        $supplier = new \Thelia\Model\Supplier();
        $supplier->setName('Concurrent supplier')->setCurrencyId(Currency::getDefaultCurrency()->getId())->save();
        $this->supplierId = $supplier->getId();

        $service = $this->getService(SupplierOrderService::class);
        $receiver = $this->getService(SupplierOrderReceiver::class);
        $order = $service->createDraft($supplier->getId());
        $this->orderId = $order->getId();
        $line = $service->addLine($order->getId(), $saleElements->getId(), 5.0, 'en_US');
        $service->markSent($order->getId(), new \DateTimeImmutable('2026-12-01'));

        $this->otherSession->beginTransaction();
        $this->otherSession->query('SELECT `id` FROM `supplier_order` WHERE `id` = '.$order->getId().' FOR UPDATE')->fetchAll();
        $this->otherSession->exec('UPDATE `product_sale_elements` SET `quantity` = `quantity` + 2 WHERE `id` = '.$saleElements->getId());
        $this->otherSession->exec('UPDATE `supplier_order_line` SET `received_quantity` = 2 WHERE `id` = '.$line->getId());
        $this->otherSession->exec("UPDATE `supplier_order` SET `state` = 'partially_received' WHERE `id` = ".$order->getId());
        $this->otherSession->commit();

        $receiver->receiveAll($order->getId(), null);

        self::assertSame(5.0, $this->stockOf($saleElements->getId()), 'the three still expected, not the five ordered');
        self::assertSame('received', SupplierOrderQuery::create()->findPk($order->getId())?->getState());
    }

    public function testAnOrderWhoseDeliveryFailsStaysADraftWithoutDates(): void
    {
        $product = $this->committedProduct();
        $supplier = new \Thelia\Model\Supplier();
        $supplier->setName('Concurrent supplier')->setCurrencyId(Currency::getDefaultCurrency()->getId())->setLeadTimeDays(3)->save();
        $this->supplierId = $supplier->getId();

        $service = $this->getService(SupplierOrderService::class);
        $order = $service->createDraft($supplier->getId());
        $this->orderId = $order->getId();
        $line = $service->addLine($order->getId(), $product->getDefaultSaleElements()->getId(), 1.0, 'en_US');

        try {
            $service->markSent($order->getId(), new \DateTimeImmutable('2026-12-01'), true, 'Hello', static function (): void {
                throw new \RuntimeException('The mail server is down.');
            });
            self::fail('The failure of the delivery reaches the caller.');
        } catch (\RuntimeException $failure) {
            self::assertSame('The mail server is down.', $failure->getMessage());
        }

        // Read from another session: only what was committed.
        $row = $this->otherSession->query('SELECT `state`, `sent_at`, `expected_on`, `message` FROM `supplier_order` WHERE `id` = '.(int) $order->getId())->fetch(\PDO::FETCH_ASSOC);
        self::assertSame(['state' => 'draft', 'sent_at' => null, 'expected_on' => null, 'message' => null], $row);
        self::assertNull($this->otherSession->query('SELECT `expected_on` FROM `supplier_order_line` WHERE `id` = '.(int) $line->getId())->fetchColumn());
    }

    #[DataProvider('theWaysToTakeBackWhatWasOrdered')]
    public function testALineBeingReceivedIsNeitherRemovedNorLoweredUnderWhatCameIn(callable $change): void
    {
        [$service, $orderId, $lineId, $saleElementsId] = $this->committedOrder();
        $service->markSent($orderId, new \DateTimeImmutable('2026-12-01'));

        $this->mainConnection->exec('SET SESSION innodb_lock_wait_timeout = 20');
        $this->startCompetingRequest(
            (int) $this->mainConnection->query('SELECT CONNECTION_ID()')->fetchColumn(),
            [['lock', 'supplier_order', $orderId]],
            [
                ['update', 'product_sale_elements', $saleElementsId, ['quantity' => 4]],
                ['update', 'supplier_order_line', $lineId, ['received_quantity' => 4]],
                ['update', 'supplier_order', $orderId, ['state' => 'partially_received']],
            ],
        );

        try {
            $change($service, $lineId);
            self::fail('Four units were received meanwhile.');
        } catch (SupplierOrderRefusedException $refused) {
            self::assertSame(SupplierOrderRefusedException::LINE_RECEIVED, $refused->getReason());
        }

        $this->finishCompetingRequest();
        self::assertSame('5', (string) (float) $this->otherSession->query('SELECT `quantity` FROM `supplier_order_line` WHERE `id` = '.$lineId)->fetchColumn());
    }

    /**
     * @return iterable<string, array{callable(SupplierOrderService, int): mixed}>
     */
    public static function theWaysToTakeBackWhatWasOrdered(): iterable
    {
        yield 'removed' => [static fn (SupplierOrderService $service, int $lineId) => $service->removeLine($lineId)];
        yield 'lowered' => [static fn (SupplierOrderService $service, int $lineId) => $service->updateLine($lineId, 1.0, null)];
    }

    public function testTheArticlesOfAnOrderAreSoldWhileItIsBeingEmailed(): void
    {
        [$service, $orderId, , $saleElementsId] = $this->committedOrder();
        $this->otherSession->exec('SET SESSION innodb_lock_wait_timeout = '.self::LOCK_WAIT_TIMEOUT);
        $sold = null;

        $service->markSent($orderId, new \DateTimeImmutable('2026-12-01'), true, 'Hello', function () use ($saleElementsId, &$sold): void {
            try {
                $sold = $this->otherSession->exec('UPDATE `product_sale_elements` SET `quantity` = `quantity` - 1 WHERE `id` = '.$saleElementsId);
            } catch (\PDOException|\Propel\Runtime\Exception\PropelException $failure) {
                $sold = $failure->getMessage();
            }
        });

        self::assertSame(1, $sold, 'a sale does not wait for the mail server');
    }

    public function testAnOrderAlreadyEmailedStaysSentWhenItsArticlesAreHeldByASale(): void
    {
        [$service, $orderId, , $saleElementsId] = $this->committedOrder();

        $service->markSent($orderId, new \DateTimeImmutable('2026-12-01'), true, 'Hello', function () use ($saleElementsId): void {
            $this->otherSession->beginTransaction();
            $this->otherSession->exec('UPDATE `product_sale_elements` SET `quantity` = `quantity` - 1 WHERE `id` = '.$saleElementsId);
        });

        self::assertSame('sent', $this->otherSession->query('SELECT `state` FROM `supplier_order` WHERE `id` = '.$orderId)->fetchColumn());
    }

    public function testTheReplenishmentDraftsWaitForASaleHoldingTheArticleInsteadOfDeadlockingWithIt(): void
    {
        [$service, , , $saleElementsId] = $this->committedOrder();

        // A paid sale holds the article, then takes the number of its supplier order.
        $this->mainConnection->exec('SET SESSION innodb_lock_wait_timeout = 20');
        $this->startCompetingRequest(
            (int) $this->mainConnection->query('SELECT CONNECTION_ID()')->fetchColumn(),
            [['lock', 'product_sale_elements', $saleElementsId]],
            [['sql', "INSERT INTO `order_sequence` (`name`, `current_value`) VALUES ('supplier_order_ref', LAST_INSERT_ID(1)) ON DUPLICATE KEY UPDATE `current_value` = LAST_INSERT_ID(`current_value` + 1)"]],
        );

        $drafts = $service->createDrafts([(int) $this->supplierId => [$saleElementsId => 2.0]], 'en_US');

        $this->finishCompetingRequest();
        self::assertCount(1, $drafts);
    }

    public function testACustomerOrderCancelledWhileItsSupplierOrderIsBeingSentFlagsIt(): void
    {
        [, $orderId, $lineId, $saleElementsId] = $this->committedOrder();
        $factory = $this->createFixtureFactory();
        $source = $factory->order(null, ['statusCode' => OrderStatus::CODE_CANCELED]);
        $factory->orderProduct($source, ['productSaleElementsId' => $saleElementsId, 'quantity' => 5.0, 'lineType' => OrderProduct::LINE_TYPE_PRODUCT]);
        $this->otherSession->exec('UPDATE `supplier_order` SET `sale_triggered` = 1 WHERE `id` = '.$orderId);
        $this->otherSession->exec('INSERT INTO `supplier_order_line_order` (`supplier_order_line_id`, `order_id`, `quantity`) VALUES ('.$lineId.', '.(int) $source->getId().', 5)');
        SupplierOrderTableMap::clearInstancePool();

        try {
            // The sending holds the order while the customer order is cancelled.
            $this->mainConnection->exec('SET SESSION innodb_lock_wait_timeout = 20');
            $this->startCompetingRequest(
                (int) $this->mainConnection->query('SELECT CONNECTION_ID()')->fetchColumn(),
                [['lock', 'supplier_order', $orderId]],
                [['update', 'supplier_order', $orderId, ['state' => 'sent']]],
            );

            $this->getService(SaleTriggeredSupplierOrders::class)->cancelFor($source);

            $this->finishCompetingRequest();
            $row = $this->otherSession->query('SELECT `state`, `alert` FROM `supplier_order` WHERE `id` = '.$orderId)->fetch(\PDO::FETCH_ASSOC);
            self::assertSame(['state' => 'sent', 'alert' => 'source_order_cancelled'], $row);
        } finally {
            $customerId = $source->getCustomerId();
            OrderQuery::create()->filterById($source->getId())->delete();
            CustomerQuery::create()->filterById($customerId)->delete();
        }
    }

    private function committedProduct(): Product
    {
        $factory = $this->createFixtureFactory();
        $category = $factory->category();
        $this->categoryId = $category->getId();
        // A tax rule of its own: the one the factory hands out by default is the shop's, never deleted.
        $taxRule = $factory->taxRule(['isDefault' => false]);
        $this->taxRuleId = $taxRule->getId();
        $product = $factory->product($category, $taxRule, Currency::getDefaultCurrency());
        $this->productId = $product->getId();

        return $product;
    }

    /**
     * @return array{0: SupplierOrderService, 1: int, 2: int, 3: int} the service, a draft of five units, its line and its sale element
     */
    private function committedOrder(): array
    {
        $saleElements = $this->committedProduct()->getDefaultSaleElements();
        $supplier = new \Thelia\Model\Supplier();
        $supplier->setName('Concurrent supplier')->setCurrencyId(Currency::getDefaultCurrency()->getId())->save();
        $this->supplierId = $supplier->getId();

        $service = $this->getService(SupplierOrderService::class);
        $this->orderId = (int) $service->createDraft($supplier->getId())->getId();
        $line = $service->addLine($this->orderId, $saleElements->getId(), 5.0, 'en_US');

        return [$service, $this->orderId, (int) $line->getId(), (int) $saleElements->getId()];
    }

    private function stockOf(int $productSaleElementsId): float
    {
        return (float) $this->mainConnection->query('SELECT `quantity` FROM `product_sale_elements` WHERE `id` = '.$productSaleElementsId)->fetchColumn();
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
