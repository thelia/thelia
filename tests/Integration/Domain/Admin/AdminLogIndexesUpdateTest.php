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

namespace Thelia\Tests\Integration\Domain\Admin;

use Thelia\Core\Install\Database;
use Thelia\Test\IntegrationTestCase;

/**
 * A shop that updates gets the indexes of the administration log from its update
 * script, replayed as often as an interrupted update is resumed, and the queries
 * that were reading the whole table can use them.
 */
final class AdminLogIndexesUpdateTest extends IntegrationTestCase
{
    private const array INDEXES = [
        'idx_admin_log_created_at' => 'created_at',
        'idx_admin_log_resource_resource_id' => 'resource,resource_id',
    ];

    /**
     * Dropping and adding an index commits the open transaction: the test writes no row
     * and puts the table back as the fresh install made it.
     */
    protected bool $useTransaction = false;

    /**
     * The script also records its own version, outside a transaction: the version rows are
     * put back, or every later test reads the install as that older version.
     *
     * @var array<string, string>
     */
    private array $initialVersionRows = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->initialVersionRows = $this->readVersionRows();
    }

    /**
     * Should the script fail or go wrong, the table gets its indexes back before the next test.
     */
    protected function tearDown(): void
    {
        $this->writeVersionRows($this->initialVersionRows);

        $pdo = $this->getPropelConnection()->getWrappedConnection();
        $actual = $this->indexesOfAdminLog();

        foreach (self::INDEXES as $name => $columns) {
            if (($actual[$name] ?? null) === $columns) {
                continue;
            }

            if (\array_key_exists($name, $actual)) {
                $pdo->exec(\sprintf('ALTER TABLE `admin_log` DROP INDEX `%s`', $name));
            }

            $pdo->exec(\sprintf('ALTER TABLE `admin_log` ADD INDEX `%s` (`%s`)', $name, str_replace(',', '`, `', $columns)));
        }

        parent::tearDown();
    }

    public function testTheUpdateScriptAddsTheIndexesToAShopThatHasNoneAndCanBeReplayed(): void
    {
        $pdo = $this->getPropelConnection()->getWrappedConnection();

        foreach (array_keys(self::INDEXES) as $name) {
            if (\array_key_exists($name, $this->indexesOfAdminLog())) {
                $pdo->exec(\sprintf('ALTER TABLE `admin_log` DROP INDEX `%s`', $name));
            }
        }
        self::assertSame([], array_intersect_key($this->indexesOfAdminLog(), self::INDEXES));

        $database = new Database($this->getPropelConnection());
        $database->insertSql(null, [$this->updateScript()]);
        $database->insertSql(null, [$this->updateScript()]);

        self::assertSame(self::INDEXES, array_intersect_key($this->indexesOfAdminLog(), self::INDEXES));
    }

    public function testTheHistoryOfAnOrderAndTheCountByDateCanUseTheIndexes(): void
    {
        $pdo = $this->getPropelConnection()->getWrappedConnection();

        $history = $pdo->query(
            "EXPLAIN SELECT `id` FROM `admin_log` WHERE `resource` = 'admin.order' AND `resource_id` = 1 AND `action` = 'UPDATE' AND `message` LIKE 'x%' ORDER BY `id` DESC LIMIT 5",
        )->fetch(\PDO::FETCH_ASSOC);
        self::assertContains('idx_admin_log_resource_resource_id', explode(',', (string) $history['possible_keys']));

        $recent = $pdo->query(
            'EXPLAIN SELECT COUNT(*) FROM `admin_log` WHERE `created_at` > NOW() - INTERVAL 1 HOUR',
        )->fetch(\PDO::FETCH_ASSOC);
        self::assertContains('idx_admin_log_created_at', explode(',', (string) $recent['possible_keys']));
    }

    /**
     * @return array<string, string> the columns of each index, in their order
     */
    private function indexesOfAdminLog(): array
    {
        $rows = $this->getPropelConnection()->getWrappedConnection()->query(
            "SELECT `INDEX_NAME`, GROUP_CONCAT(`COLUMN_NAME` ORDER BY `SEQ_IN_INDEX`) AS `columns`
             FROM `information_schema`.`STATISTICS`
             WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'admin_log'
             GROUP BY `INDEX_NAME`",
        )->fetchAll(\PDO::FETCH_KEY_PAIR);
        ksort($rows);

        return array_map(strval(...), $rows);
    }

    /**
     * @return array<string, string>
     */
    private function readVersionRows(): array
    {
        $rows = [];
        $statement = $this->getPropelConnection()->query("SELECT `name`, `value` FROM `config` WHERE `name` LIKE 'thelia\\_%version'");

        while (($row = $statement->fetch(\PDO::FETCH_ASSOC)) !== false) {
            $rows[(string) $row['name']] = (string) $row['value'];
        }

        return $rows;
    }

    /**
     * @param array<string, string> $rows
     */
    private function writeVersionRows(array $rows): void
    {
        $statement = $this->getPropelConnection()->prepare('UPDATE `config` SET `value` = ? WHERE `name` = ?');

        foreach ($rows as $name => $value) {
            $statement->execute([$value, $name]);
        }
    }

    private function updateScript(): string
    {
        $scripts = array_filter(
            glob(\dirname(__DIR__, 4).'/setup/update/sql/*.sql') ?: [],
            static fn (string $path): bool => str_contains((string) file_get_contents($path), 'ADD INDEX `idx_admin_log_created_at`'),
        );
        self::assertCount(1, $scripts);

        return (string) reset($scripts);
    }
}
