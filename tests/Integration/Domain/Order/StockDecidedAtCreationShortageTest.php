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

use PHPUnit\Framework\Attributes\Group;
use Propel\Runtime\Connection\ConnectionFactory;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Thelia\Core\Event\Payment\ManageStockOnCreationEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Catalog\Stock\StockSettings;
use Thelia\Domain\Order\Enum\OrderStatusActionTrigger;
use Thelia\Domain\Order\Exception\StockShortageException;
use Thelia\Domain\Order\StatusAction\Effect\AdjustStockAction;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Event\OrderEvent as OrderModelEvent;
use Thelia\Model\Map\ProductSaleElementsTableMap;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderStatus;
use Thelia\Model\OrderStatusAction;
use Thelia\Model\OrderStatusQuery;
use Thelia\Model\Product;
use Thelia\Test\ActionIntegrationTestCase;
use Thelia\Tests\Support\Order\PlacesBundleOrders;

/**
 * An order whose stock a stock action takes when it is placed is refused when that stock is
 * gone, inside the transaction of the placement, and leaves nothing behind.
 *
 * The stock is there when the cart is checked, and another buyer takes it right after, once
 * the order is being written: only the guard of the take inside the transaction stands between
 * the two buyers and a unit sold twice. The other buyer is a connection of its own, so the rows
 * of this test are committed, and deleted at the end.
 */
#[Group('concurrency')]
final class StockDecidedAtCreationShortageTest extends ActionIntegrationTestCase
{
    use PlacesBundleOrders;

    protected bool $useTransaction = false;

    /** @var list<array{0: string, 1: callable}> */
    private array $registeredListeners = [];

    private ?ConnectionInterface $otherBuyer = null;

    private ?Product $product = null;

    private ?OrderStatusAction $action = null;

    private ?int $cartId = null;

    private ?int $customerId = null;

    protected function setUp(): void
    {
        parent::setUp();

        ConfigQuery::write('check_available_stock', '1');
        ConfigQuery::write('allow_negative_stock', '0');
        ConfigQuery::write(StockSettings::RESERVATION_ENABLED, '0');
        ConfigQuery::resetCache();

        $this->listen(
            TheliaEvents::getModuleEvent(TheliaEvents::MODULE_PAYMENT_MANAGE_STOCK, 'Cheque'),
            static fn (ManageStockOnCreationEvent $event) => $event->setManageStock(false),
            -1024,
        );
    }

    protected function tearDown(): void
    {
        foreach ($this->registeredListeners as [$eventName, $listener]) {
            $this->dispatcher->removeListener($eventName, $listener);
        }
        $this->registeredListeners = [];

        try {
            $connection = Propel::getWriteConnection(ProductSaleElementsTableMap::DATABASE_NAME);

            while ($connection->inTransaction()) {
                $connection->rollBack();
            }

            $this->deleteWhatTheTestCommitted();
        } finally {
            $this->otherBuyer = null;
            ConfigQuery::resetCache();
        }

        parent::tearDown();
    }

    public function testAnOrderWhoseStockAnActionTakesWhenPlacedIsRefusedWhenTheStockIsGoneAndLeavesNothingBehind(): void
    {
        $this->action = (new OrderStatusAction())
            ->setTriggerType(OrderStatusActionTrigger::ENTER->value)
            ->setToStatusId(OrderStatusQuery::create()->findOneByCode(OrderStatus::CODE_NOT_PAID)?->getId())
            ->setActionType(AdjustStockAction::getType())
            ->setDecodedPayload([AdjustStockAction::FIELD_OPERATION => AdjustStockAction::OPERATION_DECREASE])
            ->setPosition(1)
            ->setActive(true);
        $this->action->save();

        [$customer, $currency, $lang] = $this->aBuyer();
        $this->customerId = (int) $customer->getId();
        $this->product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), $currency, ['baseQuantity' => 1]);
        $cart = $this->aCart($customer, $currency);
        $this->cartId = (int) $cart->getId();
        $this->addSimpleLine($cart, $this->product, 1.0);

        // The last unit goes to the other buyer once this order is being written.
        $this->listen(OrderModelEvent::POST_INSERT, function (): void {
            $this->otherBuyer()->exec('UPDATE `product_sale_elements` SET `quantity` = `quantity` - 1 WHERE `product_id` = '.(int) $this->product?->getId());
        }, 0);

        try {
            $this->placeOrder($cart, $customer, $currency, $lang);
            self::fail('The last unit went to the other buyer: the order must be refused.');
        } catch (StockShortageException $shortage) {
            self::assertSame($this->product->getRef(), $shortage->productReference);
        }

        self::assertSame(0.0, $this->committedStockOf($this->product), 'The unit was sold once, and the stock did not go below zero.');
        self::assertSame(0, OrderQuery::create()->filterByCartId($cart->getId())->count(), 'A refused order leaves nothing behind.');
        self::assertSame(0, (int) $this->otherBuyer()->query('SELECT COUNT(*) FROM `order_history` WHERE `order_id` NOT IN (SELECT `id` FROM `order`)')->fetchColumn(), 'Nor a line of its history.');
    }

    private function listen(string $eventName, callable $listener, int $priority): void
    {
        $this->dispatcher->addListener($eventName, $listener, $priority);
        $this->registeredListeners[] = [$eventName, $listener];
    }

    private function committedStockOf(Product $product): float
    {
        $statement = $this->otherBuyer()->prepare('SELECT `quantity` FROM `product_sale_elements` WHERE `product_id` = :id');
        $statement->execute([':id' => $product->getId()]);

        return (float) $statement->fetchColumn();
    }

    /**
     * A connection of its own, opened from the configuration Propel already holds: Propel
     * hands out one connection per datasource, and two buyers on it would share a transaction.
     */
    private function otherBuyer(): ConnectionInterface
    {
        if (null !== $this->otherBuyer) {
            return $this->otherBuyer;
        }

        $serviceContainer = Propel::getServiceContainer();
        $connectionManager = $serviceContainer->getConnectionManager(ProductSaleElementsTableMap::DATABASE_NAME);

        if (!$connectionManager instanceof ConnectionManagerSingle) {
            self::markTestSkipped('The test database is not served by a single-connection manager.');
        }

        return $this->otherBuyer = ConnectionFactory::create(
            $connectionManager->getConfiguration(),
            $serviceContainer->getAdapter(ProductSaleElementsTableMap::DATABASE_NAME),
        );
    }

    /**
     * Everything the test committed, in foreign key order.
     */
    private function deleteWhatTheTestCommitted(): void
    {
        $connection = $this->otherBuyer();

        if (null !== $this->cartId) {
            $connection->exec('DELETE FROM `order` WHERE cart_id = '.$this->cartId);
            $connection->exec('DELETE FROM cart WHERE id = '.$this->cartId);
        }

        if ([] !== $this->orderAddressIdsOfPlacements) {
            $connection->exec('DELETE FROM order_address WHERE id IN ('.implode(',', array_unique($this->orderAddressIdsOfPlacements)).')');
        }

        if (null !== $this->customerId) {
            $connection->exec('DELETE FROM customer WHERE id = '.$this->customerId);
        }

        if (null !== $this->product) {
            $productId = (int) $this->product->getId();
            $categoryIds = $connection->query("SELECT DISTINCT category_id FROM product_category WHERE product_id = $productId")->fetchAll(\PDO::FETCH_COLUMN);
            $connection->exec("DELETE FROM product WHERE id = $productId");

            if ([] !== $categoryIds) {
                $connection->exec('DELETE FROM category WHERE id IN ('.implode(',', array_map('intval', $categoryIds)).')');
            }
        }

        if (null !== $this->action) {
            $connection->exec('DELETE FROM order_status_action WHERE id = '.(int) $this->action->getId());
        }
    }
}
