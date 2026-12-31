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

namespace Thelia\Tests\Integration\Install;

use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;
use Thelia\Model\Map\SupplierOrderTableMap;
use Thelia\Model\Order;
use Thelia\Test\IntegrationTestCase;

/**
 * The block of 3.6.0.sql that gathers the sales in one draft per supplier, played on a shop in 3.5,
 * where a supplier order kept a single customer order (`supplier_order.order_id`): the database is
 * taken back to the released schema, the block read from the shipped script runs (twice for the
 * replay), and the schema is compared with the fresh install it was taken from. A schema change
 * commits on its own, so no transaction wraps the cases.
 */
final class SaleDraftPerSupplierMigrationTest extends IntegrationTestCase
{
    private const string SCRIPT = '3.6.0.sql';
    private const string BLOCK_TITLE = '-- Supplier orders opened by the sales, one draft per supplier';

    protected bool $useTransaction = false;

    /** @var array<string, list<array<string, mixed>>> */
    private array $freshInstall = [];

    /** @var list<int> */
    private array $supplierIds = [];

    private ?Order $customerOrder = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freshInstall = $this->schema();
        self::assertNotEmpty($this->freshInstall['supplier_order_line_order'], 'A fresh install has the table of what each sale asked.');
        $this->backToTheReleasedSchema();
    }

    protected function tearDown(): void
    {
        if (null !== $this->customerOrder) {
            // No transaction to roll back: what the case wrote goes by hand.
            $this->connection()->exec('DELETE FROM `order` WHERE `id` = '.(int) $this->customerOrder->getId());
            $this->connection()->exec('DELETE FROM `cart` WHERE `customer_id` = '.(int) $this->customerOrder->getCustomerId());
            $this->connection()->exec('DELETE FROM `customer` WHERE `id` = '.(int) $this->customerOrder->getCustomerId());
        }

        foreach ($this->supplierIds as $supplierId) {
            $this->connection()->exec('DELETE FROM `supplier_order` WHERE `supplier_id` = '.$supplierId);
            $this->connection()->exec('DELETE FROM `supplier` WHERE `id` = '.$supplierId);
        }

        if ([] === $this->schema()['supplier_order_line_order']) {
            $this->runBlock();
        }

        parent::tearDown();
    }

    public function testTheBlockBuildsTheSchemaOfAFreshInstall(): void
    {
        $this->runBlock();

        self::assertSame($this->freshInstall, $this->schema());
    }

    public function testEachLineOfAnOrderOpenedByASaleKeepsItsCustomerOrderAndTheReplayChangesNothing(): void
    {
        $this->customerOrder = $this->createFixtureFactory()->order();
        $customerOrderId = (int) $this->customerOrder->getId();
        $sold = $this->supplierOrder($customerOrderId, [3.0, 6.0]);
        $byHand = $this->supplierOrder(null, [2.0]);

        $this->runBlock();
        $this->runBlock();

        self::assertSame($this->freshInstall, $this->schema());
        self::assertSame(
            [[$customerOrderId, 3.0], [$customerOrderId, 6.0]],
            $this->askedOn($sold),
            'Each line is asked by the customer order for its whole quantity, once.',
        );
        self::assertSame([], $this->askedOn($byHand));
        self::assertSame('1', (string) $this->connection()->query('SELECT `sale_triggered` FROM `supplier_order` WHERE `id` = '.$sold)->fetchColumn());
        self::assertSame('0', (string) $this->connection()->query('SELECT `sale_triggered` FROM `supplier_order` WHERE `id` = '.$byHand)->fetchColumn());
        self::assertSame($customerOrderId, (int) $this->connection()->query('SELECT `order_id` FROM `supplier_order` WHERE `id` = '.$sold)->fetchColumn(), 'What still reads the deprecated column finds the customer order.');
    }

    public function testAReplayLeavesTheDraftsTheSalesHaveChangedSince(): void
    {
        $this->customerOrder = $this->createFixtureFactory()->order();
        $sold = $this->supplierOrder((int) $this->customerOrder->getId(), [3.0]);
        $this->runBlock();
        // The customer order gave its units up; the line stays for what the merchant added.
        $this->connection()->exec('DELETE `asked` FROM `supplier_order_line_order` `asked` INNER JOIN `supplier_order_line` `line` ON `line`.`id` = `asked`.`supplier_order_line_id` WHERE `line`.`supplier_order_id` = '.$sold);

        $this->runBlock();

        self::assertSame([], $this->askedOn($sold));
    }

    private function backToTheReleasedSchema(): void
    {
        $this->connection()->exec('DROP TABLE `supplier_order_line_order`');
        $this->connection()->exec('ALTER TABLE `supplier_order` DROP COLUMN `sale_triggered`');
        $this->connection()->exec('ALTER TABLE `supplier` DROP COLUMN `sending_time`');
        $this->connection()->exec('ALTER TABLE `supplier_order_line` DROP COLUMN `merchant_quantity`');
        $this->connection()->exec("ALTER TABLE `supplier_order` MODIFY `order_id` INTEGER COMMENT 'the customer order the supplier order was created for (sale-triggered), NULL otherwise'");
    }

    /**
     * A supplier order written as 3.5 wrote it, with its lines.
     *
     * @param list<float> $quantities
     */
    private function supplierOrder(?int $customerOrderId, array $quantities): int
    {
        $currencyId = (int) $this->connection()->query('SELECT `id` FROM `currency` ORDER BY `id` LIMIT 1')->fetchColumn();
        $this->connection()->exec("INSERT INTO `supplier` (`name`, `currency_id`) VALUES ('Migration test', {$currencyId})");
        $supplierId = (int) $this->connection()->lastInsertId();
        $this->supplierIds[] = $supplierId;
        $statement = $this->connection()->prepare('INSERT INTO `supplier_order` (`ref`, `supplier_id`, `currency_id`, `state`, `order_id`) VALUES (:ref, :supplier, :currency, \'draft\', :order)');
        $statement->bindValue(':ref', 'MIGRATION-'.$supplierId);
        $statement->bindValue(':supplier', $supplierId, \PDO::PARAM_INT);
        $statement->bindValue(':currency', $currencyId, \PDO::PARAM_INT);
        $statement->bindValue(':order', $customerOrderId, null === $customerOrderId ? \PDO::PARAM_NULL : \PDO::PARAM_INT);
        $statement->execute();
        $supplierOrderId = (int) $this->connection()->lastInsertId();

        foreach ($quantities as $position => $quantity) {
            $this->connection()->exec(\sprintf(
                "INSERT INTO `supplier_order_line` (`supplier_order_id`, `product_sale_elements_ref`, `title`, `quantity`, `position`) VALUES (%d, 'REF-%d', 'Line', %F, %d)",
                $supplierOrderId,
                $position,
                $quantity,
                $position,
            ));
        }

        return $supplierOrderId;
    }

    /**
     * @return list<array{0: int, 1: float}> customer order and quantity asked, line after line
     */
    private function askedOn(int $supplierOrderId): array
    {
        $asked = [];

        foreach ($this->connection()->query(
            'SELECT `asked`.`order_id`, `asked`.`quantity` FROM `supplier_order_line_order` `asked`'
            .' INNER JOIN `supplier_order_line` `line` ON `line`.`id` = `asked`.`supplier_order_line_id`'
            .' WHERE `line`.`supplier_order_id` = '.$supplierOrderId.' ORDER BY `line`.`position`',
        )->fetchAll(\PDO::FETCH_NUM) as [$orderId, $quantity]) {
            $asked[] = [(int) $orderId, (float) $quantity];
        }

        return $asked;
    }

    /**
     * The columns, indexes and foreign keys the block writes, as information_schema gives them.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function schema(): array
    {
        $columns = static fn (string $table, string $only = ''): string => "SELECT `COLUMN_NAME`, `ORDINAL_POSITION`, `COLUMN_TYPE`, `IS_NULLABLE`, `COLUMN_DEFAULT`, `COLUMN_COMMENT` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = '{$table}'".('' === $only ? '' : " AND `COLUMN_NAME` IN ({$only})").' ORDER BY `ORDINAL_POSITION`';
        $indexes = static fn (string $table): string => "SELECT `INDEX_NAME`, `NON_UNIQUE`, `SEQ_IN_INDEX`, `COLUMN_NAME` FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = '{$table}' ORDER BY `INDEX_NAME`, `SEQ_IN_INDEX`";
        $foreignKeys = static fn (string $table): string => "SELECT `CONSTRAINT_NAME`, `REFERENCED_TABLE_NAME`, `UPDATE_RULE`, `DELETE_RULE` FROM `information_schema`.`REFERENTIAL_CONSTRAINTS` WHERE `CONSTRAINT_SCHEMA` = DATABASE() AND `TABLE_NAME` = '{$table}' ORDER BY `CONSTRAINT_NAME`";

        return [
            'supplier' => $this->rows($columns('supplier', "'sending_mode', 'sending_time'")),
            'supplier_order' => $this->rows($columns('supplier_order')),
            'supplier_order_indexes' => $this->rows($indexes('supplier_order')),
            'supplier_order_foreign_keys' => $this->rows($foreignKeys('supplier_order')),
            'supplier_order_line' => $this->rows($columns('supplier_order_line')),
            'supplier_order_line_order' => $this->rows($columns('supplier_order_line_order')),
            'supplier_order_line_order_indexes' => $this->rows($indexes('supplier_order_line_order')),
            'supplier_order_line_order_foreign_keys' => $this->rows($foreignKeys('supplier_order_line_order')),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql): array
    {
        return $this->connection()->query($sql)->fetchAll(\PDO::FETCH_ASSOC);
    }

    private function runBlock(): void
    {
        $script = (string) file_get_contents(THELIA_SETUP_DIRECTORY.'update'.\DIRECTORY_SEPARATOR.'sql'.\DIRECTORY_SEPARATOR.self::SCRIPT);
        $start = strpos($script, self::BLOCK_TITLE);
        self::assertIsInt($start, 'The update script has no such block.');
        $headerEnd = strpos($script, "\n-- ----", $start);
        self::assertIsInt($headerEnd);
        // The last block runs to the end of the script.
        $end = strpos($script, "\n-- ----", $headerEnd + 1) ?: \strlen($script);

        $ran = 0;
        foreach (explode(";\n", substr($script, $headerEnd + 1, $end - $headerEnd - 1)) as $chunk) {
            $sql = trim(preg_replace('/^\s*--.*$/m', '', $chunk) ?? '');

            if ('' !== $sql) {
                $this->connection()->exec($sql);
                ++$ran;
            }
        }

        self::assertGreaterThan(0, $ran);
    }

    private function connection(): ConnectionInterface
    {
        return Propel::getWriteConnection(SupplierOrderTableMap::DATABASE_NAME);
    }
}
