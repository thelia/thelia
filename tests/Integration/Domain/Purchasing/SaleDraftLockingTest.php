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

use PHPUnit\Framework\Attributes\Group;
use Propel\Runtime\Connection\ConnectionFactory;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Thelia\Domain\Catalog\Stock\OutOfStockPolicy;
use Thelia\Domain\Purchasing\SupplierOrder\SaleTriggeredSupplierOrders;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderService;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Map\SupplierOrderTableMap;
use Thelia\Model\Order;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderStatus;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\Supplier;
use Thelia\Model\SupplierOrder;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;

/**
 * A sale and another transaction on the draft of the same supplier: the sale reads what the other
 * one committed, never the snapshot an earlier read of its own transaction fixed, and it does not
 * wait for a draft another transaction holds.
 *
 * The other transaction is a second connection to the test database. What the test writes is
 * committed (the second connection could not see it otherwise), so it is taken back by hand: every
 * row the test added is deleted, and the settings and the sequences are put back as they were.
 */
#[Group('concurrency')]
final class SaleDraftLockingTest extends IntegrationTestCase
{
    use PurchasingFixtures;

    protected bool $useTransaction = false;

    private ?ConnectionInterface $connection = null;

    private ?ConnectionInterface $otherSession = null;

    private FixtureFactory $factory;

    /** @var array<string, int> the greatest id of every table that has one, before the test */
    private array $watermarks = [];

    /** @var array<string, string|null> */
    private array $configBefore = [];

    /** @var array<string, int> */
    private array $sequencesBefore = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = Propel::getWriteConnection(SupplierOrderTableMap::DATABASE_NAME);
        $this->otherSession = $this->openOtherSession();
        $this->rememberTheDatabase();
        $this->factory = $this->createFixtureFactory();
    }

    protected function tearDown(): void
    {
        try {
            while ($this->otherSession?->inTransaction()) {
                $this->otherSession->rollBack();
            }

            while ($this->connection?->inTransaction()) {
                $this->connection->rollBack();
            }

            $this->takeBackWhatTheTestWrote();
        } finally {
            parent::tearDown();
        }
    }

    public function testADraftSentWhileTheSaleWaitedGetsNothingAndTheSaleOpensTheNextDraft(): void
    {
        [$supplier, $saleElements] = $this->aSupplierAndWhatItSells();
        $sent = $this->draftFor($supplier, $this->paidOrder(), $saleElements);

        // The transaction of the sale already read something: InnoDB fixed its snapshot then.
        $this->connection?->beginTransaction();
        $this->connection?->query('SELECT COUNT(*) FROM `supplier_order`')?->fetchColumn();
        // Meanwhile the draft left: sent and committed by another transaction.
        $this->otherSession?->exec("UPDATE `supplier_order` SET `state` = 'sent' WHERE `id` = ".(int) $sent->getId());

        $next = $this->draftFor($supplier, $this->paidOrder(), $saleElements);
        $this->connection?->commit();

        self::assertNotSame((int) $sent->getId(), (int) $next->getId(), 'The sale opened the next draft.');
        self::assertSame([(int) $saleElements->getId() => 1.0], $this->committedLinesOf($sent), 'The order sent got no line after it left.');
        self::assertSame([(int) $saleElements->getId() => 1.0], $this->committedLinesOf($next));
    }

    public function testASaleReadsWhatWasCommittedBeforeItHeldTheStock(): void
    {
        [$supplier, $saleElements] = $this->aSupplierAndWhatItSells();
        $this->draftFor($supplier, $this->paidOrder(), $saleElements);
        $seen = null;

        $this->getService(SupplierOrderService::class)->addSaleToDraft(
            (int) $supplier->getId(),
            (int) $this->paidOrder()->getId(),
            function (ConnectionInterface $connection) use ($saleElements, &$seen): array {
                // A reception committed while the sale waited for the stock of the combination.
                $this->otherSession?->exec('UPDATE `product_sale_elements` SET `quantity` = 5 WHERE `id` = '.(int) $saleElements->getId());
                $connection->prepare('SELECT `id` FROM `product_sale_elements` WHERE `id` = '.(int) $saleElements->getId().' FOR UPDATE')->execute();
                $seen = (float) $connection->query('SELECT `quantity` FROM `product_sale_elements` WHERE `id` = '.(int) $saleElements->getId())?->fetchColumn();

                return [(int) $saleElements->getId() => 1.0];
            },
            'en_US',
        );

        self::assertSame(5.0, $seen, 'What the sale reads once it holds the stock is what was committed, not an older snapshot.');
    }

    public function testASaleOfAnotherArticleDoesNotWaitForADraftBeingSent(): void
    {
        [$supplier, $saleElements] = $this->aSupplierAndWhatItSells();
        $beingSent = $this->draftFor($supplier, $this->paidOrder(), $saleElements);
        $other = $this->orderedFrom($supplier);
        $order = $this->paidOrder();

        // The e-mail of the draft is leaving: another transaction wrote it as sent and holds it.
        $this->otherSession?->beginTransaction();
        $this->otherSession?->exec("UPDATE `supplier_order` SET `state` = 'sent' WHERE `id` = ".(int) $beingSent->getId());
        $this->connection?->exec('SET SESSION innodb_lock_wait_timeout = 3');

        try {
            $next = $this->draftFor($supplier, $order, $other);
        } finally {
            $this->connection?->exec('SET SESSION innodb_lock_wait_timeout = DEFAULT');
            $this->otherSession?->rollBack();
        }

        self::assertNotSame((int) $beingSent->getId(), (int) $next->getId(), 'The sale opened the next draft instead of waiting.');
        self::assertSame([(int) $saleElements->getId() => 1.0], $this->committedLinesOf($beingSent));
        self::assertSame([(int) $other->getId() => 1.0], $this->committedLinesOf($next));
    }

    public function testASaleThatWaitedTooLongForItsStockIsDecidedAgainNotLost(): void
    {
        [$supplier, $saleElements] = $this->aSupplierAndWhatItSells();
        $order = $this->factory->order(null, ['statusCode' => OrderStatus::CODE_PAID]);
        $this->factory->orderProduct($order, [
            'productSaleElementsId' => $saleElements->getId(),
            'productSaleElementsRef' => $saleElements->getRef(),
            'quantity' => 1.0,
            'lineType' => OrderProduct::LINE_TYPE_PRODUCT,
        ]);
        $saleElements->setQuantity(-1.0)->save();

        // Another process holds the stock of the article a little longer than the sale may wait:
        // the e-mail of a draft of the same article leaving, for instance.
        $holder = $this->holdInAnotherProcess('SELECT `id` FROM `product_sale_elements` WHERE `id` = '.(int) $saleElements->getId().' FOR UPDATE', 1.5);
        $this->connection?->exec('SET SESSION innodb_lock_wait_timeout = 1');

        $started = microtime(true);

        try {
            $changed = $this->getService(SaleTriggeredSupplierOrders::class)->createFor($order);
        } finally {
            $this->connection?->exec('SET SESSION innodb_lock_wait_timeout = DEFAULT');
            proc_close($holder);
        }

        self::assertGreaterThan(1.0, microtime(true) - $started, 'precondition: the sale waited for the stock longer than it may');
        self::assertCount(1, $changed, 'The sale was decided again once the stock was free.');
        self::assertSame([(int) $saleElements->getId() => 1.0], $this->committedLinesOf($changed[0]));
    }

    /**
     * @return array{Supplier, ProductSaleElements}
     */
    private function aSupplierAndWhatItSells(): array
    {
        $supplier = $this->supplier();
        $saleElements = $this->saleElements($this->factory)[0];
        $this->link($supplier, $saleElements, ['isMain' => 1]);
        $saleElements->setQuantity(0.0)->setOutOfStockPolicy(OutOfStockPolicy::OrderFromSupplier->value)->save();

        return [$supplier, $saleElements];
    }

    private function orderedFrom(Supplier $supplier): ProductSaleElements
    {
        $saleElements = $this->saleElements($this->factory)[0];
        $this->link($supplier, $saleElements, ['isMain' => 1]);
        $saleElements->setQuantity(0.0)->setOutOfStockPolicy(OutOfStockPolicy::OrderFromSupplier->value)->save();

        return $saleElements;
    }

    /**
     * Runs a locking read in a PHP process of its own, holds what it locked for the given time, then
     * lets it go; answers once the lock is held.
     *
     * @return resource
     */
    private function holdInAnotherProcess(string $lockingRead, float $seconds): mixed
    {
        $serviceContainer = Propel::getServiceContainer();
        $connectionManager = $serviceContainer->getConnectionManager(SupplierOrderTableMap::DATABASE_NAME);
        \assert($connectionManager instanceof ConnectionManagerSingle);
        $configuration = $connectionManager->getConfiguration();

        $process = proc_open(
            [\PHP_BINARY, '-r', '$pdo = new PDO(getenv("HOLD_DSN"), getenv("HOLD_USER"), getenv("HOLD_PASSWORD")); $pdo->beginTransaction(); $pdo->query(getenv("HOLD_READ"))->fetchAll(); echo "held\n"; usleep((int) getenv("HOLD_MICROSECONDS")); $pdo->rollBack();'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            [
                'HOLD_DSN' => (string) ($configuration['dsn'] ?? ''),
                'HOLD_USER' => (string) ($configuration['user'] ?? ''),
                'HOLD_PASSWORD' => (string) ($configuration['password'] ?? ''),
                'HOLD_READ' => $lockingRead,
                'HOLD_MICROSECONDS' => (string) (int) ($seconds * 1_000_000),
            ],
        );
        self::assertIsResource($process);
        // Its errors are read only when it failed: reading them waits for the process to end.
        if ("held\n" !== fgets($pipes[1])) {
            self::fail('The other process could not hold the lock: '.stream_get_contents($pipes[2]));
        }

        return $process;
    }

    private function paidOrder(): Order
    {
        return $this->factory->order(null, ['statusCode' => OrderStatus::CODE_PAID]);
    }

    private function draftFor(Supplier $supplier, Order $order, ProductSaleElements $saleElements): SupplierOrder
    {
        return $this->getService(SupplierOrderService::class)->addSaleToDraft(
            (int) $supplier->getId(),
            (int) $order->getId(),
            static fn (): array => [(int) $saleElements->getId() => 1.0],
            'en_US',
        ) ?? throw new \LogicException('The draft was not written.');
    }

    /**
     * @return array<int, float> quantity by product sale element id, as the database committed it
     */
    private function committedLinesOf(SupplierOrder $supplierOrder): array
    {
        $lines = [];

        foreach ($this->otherSession?->query('SELECT `product_sale_elements_id`, `quantity` FROM `supplier_order_line` WHERE `supplier_order_id` = '.(int) $supplierOrder->getId().' ORDER BY `id`')?->fetchAll(\PDO::FETCH_NUM) ?? [] as [$saleElementsId, $quantity]) {
            $lines[(int) $saleElementsId] = (float) $quantity;
        }

        return $lines;
    }

    private function rememberTheDatabase(): void
    {
        $connection = $this->connection;
        \assert($connection instanceof ConnectionInterface);

        /** @var list<string> $tables */
        $tables = $connection->query("SELECT DISTINCT `TABLE_NAME` FROM information_schema.COLUMNS WHERE `TABLE_SCHEMA` = DATABASE() AND `COLUMN_NAME` = 'id' AND `COLUMN_KEY` = 'PRI'")->fetchAll(\PDO::FETCH_COLUMN);

        foreach ($tables as $table) {
            $this->watermarks[$table] = (int) $connection->query('SELECT COALESCE(MAX(`id`), 0) FROM `'.$table.'`')->fetchColumn();
        }

        foreach ($connection->query('SELECT `name`, `value` FROM `config`')->fetchAll(\PDO::FETCH_NUM) as [$name, $value]) {
            $this->configBefore[(string) $name] = null === $value ? null : (string) $value;
        }

        foreach ($connection->query('SELECT `name`, `current_value` FROM `order_sequence`')->fetchAll(\PDO::FETCH_NUM) as [$name, $value]) {
            $this->sequencesBefore[(string) $name] = (int) $value;
        }
    }

    /**
     * Every row the test added is deleted, children before parents (a table that cannot be emptied
     * yet is tried again after the others), then the settings and the sequences are put back.
     */
    private function takeBackWhatTheTestWrote(): void
    {
        $connection = $this->connection;

        if (!$connection instanceof ConnectionInterface || [] === $this->watermarks) {
            return;
        }

        $pending = array_keys($this->watermarks);

        for ($round = 0; $round < 10 && [] !== $pending; ++$round) {
            $stuck = [];

            foreach ($pending as $table) {
                try {
                    $connection->exec('DELETE FROM `'.$table.'` WHERE `id` > '.$this->watermarks[$table]);
                } catch (\Throwable) {
                    $stuck[] = $table;
                }
            }

            $pending = $stuck;
        }

        if ([] !== $pending) {
            $connection->exec('SET FOREIGN_KEY_CHECKS = 0');

            foreach ($pending as $table) {
                $connection->exec('DELETE FROM `'.$table.'` WHERE `id` > '.$this->watermarks[$table]);
            }

            $connection->exec('SET FOREIGN_KEY_CHECKS = 1');
        }

        foreach ($this->configBefore as $name => $value) {
            $statement = $connection->prepare('UPDATE `config` SET `value` = :value WHERE `name` = :name AND NOT (`value` <=> :same)');
            $statement->bindValue(':value', $value);
            $statement->bindValue(':same', $value);
            $statement->bindValue(':name', $name);
            $statement->execute();
        }

        foreach ($this->sequencesBefore as $name => $value) {
            $statement = $connection->prepare('UPDATE `order_sequence` SET `current_value` = :value WHERE `name` = :name');
            $statement->bindValue(':value', $value, \PDO::PARAM_INT);
            $statement->bindValue(':name', $name);
            $statement->execute();
        }

        $known = implode(',', array_map(static fn (string $name): string => "'".str_replace("'", "''", $name)."'", array_keys($this->sequencesBefore)));
        $connection->exec('DELETE FROM `order_sequence` WHERE '.('' === $known ? '1 = 1' : '`name` NOT IN ('.$known.')'));

        ConfigQuery::resetCache();
    }

    private function openOtherSession(): ConnectionInterface
    {
        $serviceContainer = Propel::getServiceContainer();
        $connectionManager = $serviceContainer->getConnectionManager(SupplierOrderTableMap::DATABASE_NAME);

        if (!$connectionManager instanceof ConnectionManagerSingle) {
            self::markTestSkipped('The test database is not served by a single-connection manager.');
        }

        return ConnectionFactory::create(
            $connectionManager->getConfiguration(),
            $serviceContainer->getAdapter(SupplierOrderTableMap::DATABASE_NAME),
        );
    }
}
