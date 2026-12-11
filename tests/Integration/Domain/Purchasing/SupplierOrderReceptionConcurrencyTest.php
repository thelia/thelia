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
use Thelia\Domain\Purchasing\SupplierOrder\Exception\SupplierOrderRefusedException;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderReceiver;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderService;
use Thelia\Model\CategoryQuery;
use Thelia\Model\Currency;
use Thelia\Model\Map\SupplierOrderTableMap;
use Thelia\Model\Product;
use Thelia\Model\ProductQuery;
use Thelia\Model\SupplierOrderQuery;
use Thelia\Model\SupplierQuery;
use Thelia\Model\TaxRuleQuery;
use Thelia\Test\IntegrationTestCase;

/**
 * Two receptions of the same order, from two sessions: the second waits for the first and reads
 * what it left, so the stock is never raised twice. The rows are committed, and removed after.
 */
final class SupplierOrderReceptionConcurrencyTest extends IntegrationTestCase
{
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
            while ($this->otherSession->inTransaction()) {
                $this->otherSession->rollBack();
            }

            while ($this->mainConnection->inTransaction()) {
                $this->mainConnection->rollBack();
            }

            $this->mainConnection->exec('SET SESSION innodb_lock_wait_timeout = '.(int) $this->previousLockWaitTimeout);

            if (null !== $this->orderId) {
                SupplierOrderQuery::create()->filterById($this->orderId)->delete();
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

        // Another admin clicked "Everything received" first: their reception holds the order.
        $this->otherSession->beginTransaction();
        $this->otherSession->query('SELECT `id` FROM `supplier_order` WHERE `id` = '.$order->getId().' FOR UPDATE')->fetchAll();

        try {
            $receiver->receiveAll($order->getId(), null);
            self::fail('The second reception must wait for the order, held by the first.');
        } catch (\Throwable $throwable) {
            self::assertTrue(self::isLockWaitTimeout($throwable), 'Expected a lock wait timeout (1205), got '.$throwable::class.': '.$throwable->getMessage());
        }

        self::assertSame(3.0, $this->stockOf($saleElements->getId()), 'nothing was written while waiting');

        // The first reception ends: the five units are in.
        $this->otherSession->exec('UPDATE `product_sale_elements` SET `quantity` = `quantity` + 5 WHERE `id` = '.$saleElements->getId());
        $this->otherSession->exec('UPDATE `supplier_order_line` SET `received_quantity` = 5 WHERE `id` = '.$line->getId());
        $this->otherSession->exec("UPDATE `supplier_order` SET `state` = 'received' WHERE `id` = ".$order->getId());
        $this->otherSession->commit();

        try {
            $receiver->receiveAll($order->getId(), null);
            self::fail('Once the first reception is in, nothing is left to receive.');
        } catch (SupplierOrderRefusedException $refused) {
            self::assertSame(SupplierOrderRefusedException::NOT_EDITABLE, $refused->getReason());
        }

        self::assertSame(8.0, $this->stockOf($saleElements->getId()), 'three plus five, not three plus ten');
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

    private function committedProduct(): Product
    {
        $factory = $this->createFixtureFactory();
        $category = $factory->category();
        $this->categoryId = $category->getId();
        $taxRule = $factory->taxRule();
        $this->taxRuleId = $taxRule->getId();
        $product = $factory->product($category, $taxRule, Currency::getDefaultCurrency());
        $this->productId = $product->getId();

        return $product;
    }

    private function stockOf(int $productSaleElementsId): float
    {
        return (float) $this->mainConnection->query('SELECT `quantity` FROM `product_sale_elements` WHERE `id` = '.$productSaleElementsId)->fetchColumn();
    }

    private static function isLockWaitTimeout(\Throwable $throwable): bool
    {
        for ($current = $throwable; null !== $current; $current = $current->getPrevious()) {
            if ($current instanceof \PDOException && 1205 === (int) ($current->errorInfo[1] ?? 0)) {
                return true;
            }
        }

        return false;
    }
}
