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

namespace Thelia\Tests\Integration\SalesRep;

use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;
use Thelia\Test\IntegrationTestCase;

/**
 * The block of the pending update script that gives a shop the sales representatives and the
 * impersonation of a customer.
 *
 * Each case takes the database back to the shape of a shop without them, runs the block read from
 * the shipped script, and compares what it built with the fresh install it was taken from. A
 * schema change commits on its own, so no transaction wraps the case; whatever happens, the block
 * is run again afterwards to put the fresh install shape back.
 */
final class SalesRepMigrationTest extends IntegrationTestCase
{
    /** The pending script, the newest one: it moves on at each release. */
    private const PENDING_SCRIPT = '3.5.0.sql';

    private const BLOCK_TITLE = '-- Sales representatives and impersonation';

    /** Created by the block. */
    private const NEW_TABLES = ['sales_rep_portfolio', 'impersonation_log'];

    /** Changed by the block, whose whole shape is compared. */
    private const ALTERED_TABLES = ['admin', 'order', 'order_version'];

    private const SETTINGS = "'impersonation_payment_mode', 'impersonation_notify_customer'";

    private const MESSAGE = 'order_placed_by_sales_rep';

    private const RESOURCES = "'admin.customer.impersonation', 'admin.customer.impersonation.log'";

    protected bool $useTransaction = false;

    /**
     * Read from the database by the first case of the process, before any case has run the block
     * again: a later case would otherwise take the shape its predecessor left as the fresh one.
     *
     * @var array<string, array<string, mixed>>|null
     */
    private static ?array $freshInstallShape = null;

    /** @var array<string, list<array<string, mixed>>>|null */
    private static ?array $freshInstallSeeds = null;

    protected function setUp(): void
    {
        parent::setUp();

        self::$freshInstallShape ??= $this->shapeOfTheTables();
        self::$freshInstallSeeds ??= $this->seeds();

        $this->connection()->exec('SET FOREIGN_KEY_CHECKS = 0');
        $this->takeTheDatabaseBackToAShopWithoutSalesReps();
    }

    protected function tearDown(): void
    {
        try {
            $this->connection()->exec('SET FOREIGN_KEY_CHECKS = 0');
            $this->takeTheDatabaseBackToAShopWithoutSalesReps();
            $this->runTheBlock();
            $this->putTheSeedsBackUnderTheirIds();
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

    public function testTheBlockCanBeRunTwiceWithoutErrorAndLeavesTheSameShapeAndTheSameRows(): void
    {
        $this->runTheBlock();
        $this->runTheBlock();

        self::assertSame(self::$freshInstallShape, $this->shapeOfTheTables());
        self::assertSame(['2'], $this->column('SELECT COUNT(*) FROM `config` WHERE `name` IN ('.self::SETTINGS.')'));
        self::assertSame(['16'], $this->column('SELECT COUNT(*) FROM `config_i18n` i JOIN `config` c ON c.`id` = i.`id` WHERE c.`name` IN ('.self::SETTINGS.')'));
        self::assertSame(['1'], $this->column("SELECT COUNT(*) FROM `message` WHERE `name` = '".self::MESSAGE."'"));
        self::assertSame(['8'], $this->column("SELECT COUNT(*) FROM `message_i18n` i JOIN `message` m ON m.`id` = i.`id` WHERE m.`name` = '".self::MESSAGE."'"));
        self::assertSame(['2'], $this->column('SELECT COUNT(*) FROM `resource` WHERE `code` IN ('.self::RESOURCES.')'));
        self::assertSame(['16'], $this->column('SELECT COUNT(*) FROM `resource_i18n` i JOIN `resource` r ON r.`id` = i.`id` WHERE r.`code` IN ('.self::RESOURCES.')'));
    }

    public function testTheSettingsTheMessageAndTheResourcesAreTheOnesTheFreshInstallSeeds(): void
    {
        $this->runTheBlock();

        self::assertSame($this->withoutIds(self::$freshInstallSeeds), $this->withoutIds($this->seeds()));
        self::assertSame(['forbidden'], $this->column("SELECT `value` FROM `config` WHERE `name` = 'impersonation_payment_mode'"));
        self::assertSame(['1'], $this->column("SELECT `value` FROM `config` WHERE `name` = 'impersonation_notify_customer'"));
    }

    public function testAReplayKeepsTheSettingsAndTheMessageAShopChanged(): void
    {
        $this->runTheBlock();

        $this->connection()->exec("UPDATE `config` SET `value` = 'allowed' WHERE `name` = 'impersonation_payment_mode'");
        $this->connection()->exec("UPDATE `config` SET `value` = '0' WHERE `name` = 'impersonation_notify_customer'");
        $this->connection()->exec("UPDATE `message_i18n` i JOIN `message` m ON m.`id` = i.`id` SET i.`subject` = 'Edited' WHERE m.`name` = '".self::MESSAGE."' AND i.`locale` = 'en_US'");

        $this->runTheBlock();

        self::assertSame(['allowed'], $this->column("SELECT `value` FROM `config` WHERE `name` = 'impersonation_payment_mode'"));
        self::assertSame(['0'], $this->column("SELECT `value` FROM `config` WHERE `name` = 'impersonation_notify_customer'"));
        self::assertSame(['Edited'], $this->column("SELECT i.`subject` FROM `message_i18n` i JOIN `message` m ON m.`id` = i.`id` WHERE m.`name` = '".self::MESSAGE."' AND i.`locale` = 'en_US'"));
        self::assertSame(self::$freshInstallShape, $this->shapeOfTheTables());
    }

    public function testTheAdministratorsAndTheOrdersAShopAlreadyHasAreLeftWithNoSalesRep(): void
    {
        $this->runTheBlock();

        self::assertSame(['0'], $this->column('SELECT COUNT(*) FROM `admin` WHERE `is_sales_rep` <> 0'), 'an administrator not marked sees every customer, as before the update');
        self::assertSame(['0'], $this->column('SELECT COUNT(*) FROM `order` WHERE `placed_by_admin_id` IS NOT NULL'));
        self::assertSame(['0'], $this->column('SELECT COUNT(*) FROM `order_version` WHERE `placed_by_admin_id` IS NOT NULL'));
    }

    public function testNoProfileIsGrantedTheImpersonationNorTheLog(): void
    {
        $this->runTheBlock();

        self::assertSame(['0'], $this->column('SELECT COUNT(*) FROM `profile_resource` pr JOIN `resource` r ON r.`id` = pr.`resource_id` WHERE r.`code` IN ('.self::RESOURCES.')'));
    }

    /**
     * The fresh install seeds the rows under fixed ids: a replay gives them the next ones, and a
     * test that reads them by those ids would follow the order the cases ran in.
     */
    private function putTheSeedsBackUnderTheirIds(): void
    {
        $this->deleteTheSeeds();

        foreach (self::$freshInstallSeeds as $table => $rows) {
            foreach ($rows as $row) {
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

    private function deleteTheSeeds(): void
    {
        $this->connection()->exec('DELETE FROM `config_i18n` WHERE `id` IN (SELECT `id` FROM `config` WHERE `name` IN ('.self::SETTINGS.'))');
        $this->connection()->exec('DELETE FROM `config` WHERE `name` IN ('.self::SETTINGS.')');
        $this->connection()->exec("DELETE FROM `message_i18n` WHERE `id` IN (SELECT `id` FROM `message` WHERE `name` = '".self::MESSAGE."')");
        $this->connection()->exec("DELETE FROM `message` WHERE `name` = '".self::MESSAGE."'");
        $this->connection()->exec('DELETE FROM `resource_i18n` WHERE `id` IN (SELECT `id` FROM `resource` WHERE `code` IN ('.self::RESOURCES.'))');
        $this->connection()->exec('DELETE FROM `resource` WHERE `code` IN ('.self::RESOURCES.')');
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function seeds(): array
    {
        $rows = fn (string $sql): array => $this->connection()->query($sql)->fetchAll(\PDO::FETCH_ASSOC);

        return [
            'config' => $rows('SELECT * FROM `config` WHERE `name` IN ('.self::SETTINGS.') ORDER BY `name`'),
            'config_i18n' => $rows('SELECT i.* FROM `config_i18n` i JOIN `config` c ON c.`id` = i.`id` WHERE c.`name` IN ('.self::SETTINGS.') ORDER BY c.`name`, i.`locale`'),
            'message' => $rows("SELECT * FROM `message` WHERE `name` = '".self::MESSAGE."'"),
            'message_i18n' => $rows("SELECT i.* FROM `message_i18n` i JOIN `message` m ON m.`id` = i.`id` WHERE m.`name` = '".self::MESSAGE."' ORDER BY i.`locale`"),
            'resource' => $rows('SELECT * FROM `resource` WHERE `code` IN ('.self::RESOURCES.') ORDER BY `code`'),
            'resource_i18n' => $rows('SELECT i.* FROM `resource_i18n` i JOIN `resource` r ON r.`id` = i.`id` WHERE r.`code` IN ('.self::RESOURCES.') ORDER BY r.`code`, i.`locale`'),
        ];
    }

    /**
     * What a replay may not change: the rows, whatever ids and dates they were given.
     *
     * @param array<string, list<array<string, mixed>>> $seeds
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function withoutIds(array $seeds): array
    {
        return array_map(
            static fn (array $rows): array => array_map(
                static fn (array $row): array => array_diff_key($row, ['id' => true, 'created_at' => true, 'updated_at' => true]),
                $rows,
            ),
            $seeds,
        );
    }

    /**
     * Whatever state a failed case left behind: each piece is dropped only when it is there.
     */
    private function takeTheDatabaseBackToAShopWithoutSalesReps(): void
    {
        $this->deleteTheSeeds();

        foreach ([
            'admin' => [[], ['is_sales_rep']],
            'order' => [['idx_order_placed_by_admin_id'], ['placed_by_admin_id']],
            'order_version' => [[], ['placed_by_admin_id']],
        ] as $table => [$indexes, $columns]) {
            foreach ($indexes as $index) {
                if ($this->exists('STATISTICS', $table, 'INDEX_NAME', $index)) {
                    $this->connection()->exec(\sprintf('ALTER TABLE `%s` DROP INDEX `%s`', $table, $index));
                }
            }

            foreach ($columns as $column) {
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
        self::assertIsInt($start, \sprintf('The pending update script has no "%s" block.', self::BLOCK_TITLE));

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
        return array_map(
            static fn (array $row): string => (string) $row[0],
            $this->connection()->query($sql)->fetchAll(\PDO::FETCH_NUM),
        );
    }

    private function connection(): ConnectionInterface
    {
        return Propel::getConnection('TheliaMain');
    }
}
