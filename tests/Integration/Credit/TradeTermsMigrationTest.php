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

namespace Thelia\Tests\Integration\Credit;

use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;
use Thelia\Test\IntegrationTestCase;

/**
 * The block of the pending update script that gives a shop the trade terms and the credit account.
 *
 * Each case takes the database back to the shape of a shop without them, runs the block read from
 * the shipped script, and compares what it built with the fresh install it was taken from. A schema
 * change commits on its own, so no transaction wraps the case; whatever happens, the block is run
 * again afterwards to put the fresh install shape back.
 */
final class TradeTermsMigrationTest extends IntegrationTestCase
{
    /** The pending script, the newest one: it moves on at each release. */
    private const PENDING_SCRIPT = '3.5.0.sql';

    private const BLOCK_TITLE = '-- Trade terms and credit account';

    private const CONFIG = 'credit_outstanding_includes_unshipped';

    private const RESOURCE = 'admin.customer.credit';

    /** Created by the block, children first. */
    private const NEW_TABLES = ['trade_terms_module', 'trade_terms_assignment', 'trade_terms_i18n', 'trade_terms', 'order_settlement'];

    /** Changed by the block, whose whole shape is compared. */
    private const ALTERED_TABLES = ['customer', 'customer_version', 'order', 'order_version'];

    protected bool $useTransaction = false;

    /**
     * Read from the database by the first case of the process, before any case has run the block
     * again: a later case would otherwise take the shape its predecessor left as the fresh one.
     *
     * @var array<string, array<string, mixed>>|null
     */
    private static ?array $freshInstallShape = null;

    /** @var array<string, list<array<string, mixed>>>|null rows the fresh install seeds, by table */
    private static ?array $freshInstallRows = null;

    protected function setUp(): void
    {
        parent::setUp();

        self::$freshInstallShape ??= $this->shapeOfTheTables();
        self::$freshInstallRows ??= $this->seededRows();

        $this->connection()->exec('SET FOREIGN_KEY_CHECKS = 0');
        $this->takeTheDatabaseBackToAShopWithoutTradeTerms();
    }

    protected function tearDown(): void
    {
        try {
            $this->connection()->exec('SET FOREIGN_KEY_CHECKS = 0');
            $this->takeTheDatabaseBackToAShopWithoutTradeTerms();
            $this->runTheBlock();
            $this->putTheSeedBackUnderItsIds();
        } finally {
            $this->connection()->exec('SET FOREIGN_KEY_CHECKS = 1');
        }

        parent::tearDown();
    }

    public function testTheBlockBuildsWhatTheFreshInstallHolds(): void
    {
        $this->runTheBlock();

        self::assertSame(self::$freshInstallShape, $this->shapeOfTheTables());
    }

    public function testTheBlockCanBeRunTwiceWithoutErrorAndLeavesTheSameShape(): void
    {
        $this->runTheBlock();
        $this->runTheBlock();

        self::assertSame(self::$freshInstallShape, $this->shapeOfTheTables());
        self::assertSame(['1'], $this->column(\sprintf("SELECT COUNT(*) FROM `config` WHERE `name` = '%s'", self::CONFIG)));
        self::assertSame(['1'], $this->column(\sprintf("SELECT COUNT(*) FROM `resource` WHERE `code` = '%s'", self::RESOURCE)));
        self::assertSame(['8'], $this->column(\sprintf("SELECT COUNT(*) FROM `resource_i18n` i JOIN `resource` r ON r.`id` = i.`id` WHERE r.`code` = '%s'", self::RESOURCE)));
    }

    public function testTheBlockSeedsTheSettingAndTheResourceAsTheFreshInstallDoes(): void
    {
        $this->runTheBlock();

        $seeded = $this->seededRows();

        self::assertEqualsCanonicalizing(
            $this->withoutIdsAndDates(self::$freshInstallRows['config']),
            $this->withoutIdsAndDates($seeded['config']),
        );
        self::assertEqualsCanonicalizing(
            $this->withoutIdsAndDates(self::$freshInstallRows['config_i18n']),
            $this->withoutIdsAndDates($seeded['config_i18n']),
        );
        self::assertEqualsCanonicalizing(
            $this->withoutIdsAndDates(self::$freshInstallRows['resource']),
            $this->withoutIdsAndDates($seeded['resource']),
        );
        self::assertEqualsCanonicalizing(
            $this->withoutIdsAndDates(self::$freshInstallRows['resource_i18n']),
            $this->withoutIdsAndDates($seeded['resource_i18n']),
        );
    }

    public function testAReplayKeepsTheValueAShopWroteForTheSetting(): void
    {
        $this->runTheBlock();
        $this->connection()->exec(\sprintf("UPDATE `config` SET `value` = '0' WHERE `name` = '%s'", self::CONFIG));

        $this->runTheBlock();

        self::assertSame(['0'], $this->column(\sprintf("SELECT `value` FROM `config` WHERE `name` = '%s'", self::CONFIG)));
    }

    public function testTheOrdersAndTheCustomersAShopAlreadyHasAreLeftOutOfTheCredit(): void
    {
        $titleId = (int) $this->connection()->query('SELECT MIN(`id`) FROM `customer_title`')->fetchColumn();
        $this->connection()->exec(\sprintf(
            "INSERT INTO `customer` (`title_id`, `customer_group_id`, `firstname`, `lastname`, `email`, `version`) VALUES (%d, %d, 'Old', 'Customer', 'migration-credit@test.com', 1)",
            $titleId,
            (int) $this->connection()->query('SELECT `id` FROM `customer_group` WHERE `is_default` = 1')->fetchColumn(),
        ));
        $customerId = (int) $this->connection()->query("SELECT `id` FROM `customer` WHERE `email` = 'migration-credit@test.com'")->fetchColumn();

        try {
            $this->runTheBlock();

            self::assertSame(['0|'], $this->column('SELECT CONCAT(`credit_blocked`, "|", COALESCE(`credit_override_until`, "")) FROM `customer` WHERE `id` = '.$customerId));
            self::assertSame(['0'], $this->column('SELECT COUNT(*) FROM `order` WHERE `outstanding` <> 0 OR `due_date` IS NOT NULL'));
        } finally {
            $this->connection()->exec('DELETE FROM `customer` WHERE `id` = '.$customerId);
        }
    }

    /**
     * The fresh install seeds the setting and the resource under fixed ids: a replay gives them the
     * next ones, and a test that reads them by those ids would follow the order the cases ran in.
     */
    private function putTheSeedBackUnderItsIds(): void
    {
        $this->deleteTheSeed();

        foreach (['config', 'config_i18n', 'resource', 'resource_i18n'] as $table) {
            foreach (self::$freshInstallRows[$table] ?? [] as $row) {
                $statement = $this->connection()->prepare(\sprintf(
                    'INSERT INTO `%s` (`%s`) VALUES (%s)',
                    $table,
                    implode('`, `', array_keys($row)),
                    implode(', ', array_fill(0, \count($row), '?')),
                ));
                $statement->execute(array_values($row));
            }
        }
    }

    private function deleteTheSeed(): void
    {
        $this->connection()->exec(\sprintf("DELETE FROM `config_i18n` WHERE `id` IN (SELECT `id` FROM `config` WHERE `name` = '%s')", self::CONFIG));
        $this->connection()->exec(\sprintf("DELETE FROM `config` WHERE `name` = '%s'", self::CONFIG));
        $this->connection()->exec(\sprintf("DELETE FROM `resource_i18n` WHERE `id` IN (SELECT `id` FROM `resource` WHERE `code` = '%s')", self::RESOURCE));
        $this->connection()->exec(\sprintf("DELETE FROM `resource` WHERE `code` = '%s'", self::RESOURCE));
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function seededRows(): array
    {
        $fetch = fn (string $sql): array => $this->connection()->query($sql)->fetchAll(\PDO::FETCH_ASSOC);

        return [
            'config' => $fetch(\sprintf("SELECT * FROM `config` WHERE `name` = '%s'", self::CONFIG)),
            'config_i18n' => $fetch(\sprintf("SELECT i.* FROM `config_i18n` i JOIN `config` c ON c.`id` = i.`id` WHERE c.`name` = '%s'", self::CONFIG)),
            'resource' => $fetch(\sprintf("SELECT * FROM `resource` WHERE `code` = '%s'", self::RESOURCE)),
            'resource_i18n' => $fetch(\sprintf("SELECT i.* FROM `resource_i18n` i JOIN `resource` r ON r.`id` = i.`id` WHERE r.`code` = '%s'", self::RESOURCE)),
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array<string, mixed>>
     */
    private function withoutIdsAndDates(array $rows): array
    {
        return array_map(static function (array $row): array {
            unset($row['id'], $row['created_at'], $row['updated_at']);

            return $row;
        }, $rows);
    }

    /**
     * Whatever state a failed case left behind: each piece is dropped only when it is there.
     */
    private function takeTheDatabaseBackToAShopWithoutTradeTerms(): void
    {
        $this->deleteTheSeed();

        foreach ([
            'order' => [['idx_order_customer_id_outstanding', 'idx_order_due_date'], ['due_date', 'outstanding']],
            'order_version' => [[], ['due_date', 'outstanding']],
            'customer' => [[], ['credit_blocked', 'credit_override_until']],
            'customer_version' => [[], ['credit_blocked', 'credit_override_until']],
        ] as $table => [$indexes, $columns]) {
            foreach ($indexes as $index) {
                if ($this->exists('STATISTICS', $table, 'INDEX_NAME', $index)) {
                    $this->connection()->exec(\sprintf('ALTER TABLE `%s` DROP INDEX `%s`', $table, $index));
                }
            }

            foreach (array_reverse($columns) as $column) {
                if ($this->exists('COLUMNS', $table, 'COLUMN_NAME', $column)) {
                    $this->connection()->exec(\sprintf('ALTER TABLE `%s` DROP COLUMN `%s`', $table, $column));
                }
            }
        }

        foreach (self::NEW_TABLES as $table) {
            $this->connection()->exec(\sprintf('DROP TABLE IF EXISTS `%s`', $table));
        }
    }

    private function exists(string $informationSchemaTable, string $table, string $nameColumn, string $name): bool
    {
        $statement = $this->connection()->prepare(\sprintf(
            'SELECT COUNT(*) FROM `information_schema`.`%s` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = :table AND `%s` = :name',
            $informationSchemaTable,
            $nameColumn,
        ));
        $statement->execute(['table' => $table, 'name' => $name]);

        return (int) $statement->fetchColumn() > 0;
    }

    private function runTheBlock(): void
    {
        foreach ($this->blockStatements() as $statement) {
            $this->connection()->exec($statement);
        }
    }

    /**
     * The statements of the block, read from the script an update runs.
     *
     * @return list<string>
     */
    private function blockStatements(): array
    {
        $script = (string) file_get_contents(THELIA_SETUP_DIRECTORY.'update'.\DIRECTORY_SEPARATOR.'sql'.\DIRECTORY_SEPARATOR.self::PENDING_SCRIPT);
        $start = strpos($script, self::BLOCK_TITLE);
        self::assertIsInt($start, 'The pending update script gives no trade terms.');

        // The block runs up to the header of the next block, or to the end of the script.
        $headerEnd = strpos($script, "\n-- ----", $start);
        self::assertIsInt($headerEnd);
        $end = strpos($script, "\n-- ----", $headerEnd + 1);
        $end = false !== $end ? $end : strpos($script, 'SET FOREIGN_KEY_CHECKS = 1', $headerEnd);
        self::assertIsInt($end);

        $statements = [];

        foreach (explode(";\n", substr($script, $headerEnd, $end - $headerEnd)) as $chunk) {
            $sql = trim(preg_replace('/^\s*--.*$/m', '', $chunk) ?? '');

            if ('' !== $sql) {
                $statements[] = $sql;
            }
        }

        self::assertNotEmpty($statements);

        return $statements;
    }

    /**
     * Columns in their order, indexes and foreign keys of every table the block builds or changes.
     *
     * @return array<string, array<string, mixed>>
     */
    private function shapeOfTheTables(): array
    {
        $shape = [];

        foreach ([...self::ALTERED_TABLES, ...self::NEW_TABLES] as $table) {
            $columns = $this->connection()->prepare('SELECT `COLUMN_NAME`, `COLUMN_TYPE`, `IS_NULLABLE`, `COLUMN_DEFAULT`, `COLUMN_COMMENT` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = :table ORDER BY `ORDINAL_POSITION`');
            $columns->execute(['table' => $table]);

            $indexes = $this->connection()->prepare('SELECT `INDEX_NAME`, `NON_UNIQUE`, GROUP_CONCAT(`COLUMN_NAME` ORDER BY `SEQ_IN_INDEX`) AS `COLUMNS` FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = :table GROUP BY `INDEX_NAME`, `NON_UNIQUE` ORDER BY `INDEX_NAME`');
            $indexes->execute(['table' => $table]);

            $foreignKeys = $this->connection()->prepare('SELECT `CONSTRAINT_NAME`, `REFERENCED_TABLE_NAME`, `DELETE_RULE`, `UPDATE_RULE` FROM `information_schema`.`REFERENTIAL_CONSTRAINTS` WHERE `CONSTRAINT_SCHEMA` = DATABASE() AND `TABLE_NAME` = :table ORDER BY `CONSTRAINT_NAME`');
            $foreignKeys->execute(['table' => $table]);

            $shape[$table] = [
                // MySQL 8 drops the display width of an integer type that MariaDB still shows.
                'columns' => array_map(
                    static fn (array $column): array => [
                        ...$column,
                        'COLUMN_TYPE' => preg_replace('/^((?:tiny|small|medium|big)?int)\(\d+\)/', '$1', (string) $column['COLUMN_TYPE']),
                    ],
                    $columns->fetchAll(\PDO::FETCH_ASSOC),
                ),
                'indexes' => $indexes->fetchAll(\PDO::FETCH_ASSOC),
                // InnoDB treats NO ACTION and RESTRICT alike, and an ALTER ... ADD CONSTRAINT reports
                // the first where the CREATE TABLE of the fresh install reports the second.
                'foreignKeys' => array_map(
                    static fn (array $foreignKey): array => [
                        ...$foreignKey,
                        'DELETE_RULE' => 'NO ACTION' === $foreignKey['DELETE_RULE'] ? 'RESTRICT' : $foreignKey['DELETE_RULE'],
                        'UPDATE_RULE' => 'NO ACTION' === $foreignKey['UPDATE_RULE'] ? 'RESTRICT' : $foreignKey['UPDATE_RULE'],
                    ],
                    $foreignKeys->fetchAll(\PDO::FETCH_ASSOC),
                ),
            ];
        }

        return $shape;
    }

    /**
     * @return list<string>
     */
    private function column(string $sql): array
    {
        return array_map(static fn (array $row): string => (string) $row[0], $this->connection()->query($sql)->fetchAll(\PDO::FETCH_NUM));
    }

    private function connection(): ConnectionInterface
    {
        return Propel::getConnection('TheliaMain');
    }
}
