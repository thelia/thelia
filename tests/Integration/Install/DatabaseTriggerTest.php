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
use Thelia\Core\Install\Database;
use Thelia\Model\Map\ProductTableMap;
use Thelia\Test\IntegrationTestCase;

/**
 * A backup drops and rebuilds its tables, and DROP TABLE takes their triggers with it:
 * a dump that does not hold them loses them for good. Creating one takes a privilege
 * not every host grants, so a trigger that cannot be created is reported and never
 * stops a restore or an update.
 */
final class DatabaseTriggerTest extends IntegrationTestCase
{
    private const TABLE = 'backup_trigger';
    private const LOG_TABLE = 'backup_trigger_log';
    private const TRIGGER = 'backup_trigger_insert';
    private const SHIPPED_TRIGGER = 'remove_free_text_feature_av';

    protected bool $useTransaction = false;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();

        $this->file = (string) tempnam(sys_get_temp_dir(), 'thelia-trigger-');
        $this->dropTables();
        $this->connection()->exec('CREATE TABLE `'.self::TABLE.'` (`id` INTEGER NOT NULL AUTO_INCREMENT, `note` VARCHAR(255) NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB');
        $this->connection()->exec('CREATE TABLE `'.self::LOG_TABLE.'` (`note` VARCHAR(255) NULL) ENGINE=InnoDB');
        $this->connection()->exec(
            'CREATE TRIGGER `'.self::TRIGGER.'` AFTER INSERT ON `'.self::TABLE.'` FOR EACH ROW BEGIN INSERT INTO `'.self::LOG_TABLE.'` VALUES (NEW.`note`); END',
        );
        // A row that reads like the start of a trigger block must not be taken for one.
        $this->connection()->exec('INSERT INTO `'.self::TABLE."` (`note`) VALUES ('DELIMITER $$')");
    }

    protected function tearDown(): void
    {
        $this->dropTables();

        if (!$this->hasTrigger(self::SHIPPED_TRIGGER)) {
            file_put_contents($this->file, $this->shippedTriggerBlock('thelia.sql'));
            (new Database($this->connection()))->insertSql(null, [$this->file]);
        }

        @unlink($this->file);

        parent::tearDown();
    }

    public function testABackupBringsTheTriggersBackWithoutFiringThem(): void
    {
        $database = new Database($this->connection());
        $database->backupDb($this->file, [self::TABLE, self::LOG_TABLE]);

        self::assertStringNotContainsString('DEFINER', (string) file_get_contents($this->file));

        $database->restoreDb($this->file);

        self::assertSame([], $database->getWarnings());
        self::assertTrue($this->hasTrigger(self::TRIGGER));
        self::assertSame(1, $this->rowsOf(self::LOG_TABLE), 'The trigger fired while the rows were restored.');

        $this->connection()->exec('INSERT INTO `'.self::TABLE."` (`note`) VALUES ('after')");
        self::assertSame(2, $this->rowsOf(self::LOG_TABLE));
    }

    public function testATriggerThatCannotBeRecreatedDoesNotStopTheRestore(): void
    {
        $database = new Database($this->connection());
        $database->backupDb($this->file, [self::TABLE, self::LOG_TABLE]);

        $dump = (string) file_get_contents($this->file);
        $broken = str_replace('ON `'.self::TABLE.'` FOR EACH ROW', 'ON `a_table_that_does_not_exist` FOR EACH ROW', $dump);
        self::assertNotSame($dump, $broken, 'The dump does not hold the trigger.');
        file_put_contents($this->file, $broken);

        $database->restoreDb($this->file);

        self::assertSame(1, $this->rowsOf(self::TABLE));
        self::assertCount(1, $database->getWarnings());
        self::assertStringContainsString(self::TRIGGER, $database->getWarnings()[0]);
    }

    public function testTheBackupSaysWhenItDoesNotHoldTheShippedTrigger(): void
    {
        $this->connection()->exec('DROP TRIGGER IF EXISTS `'.self::SHIPPED_TRIGGER.'`');

        $database = new Database($this->connection());
        $database->backupDb($this->file, ['feature_product']);

        self::assertCount(1, $database->getWarnings());
        self::assertStringContainsString(self::SHIPPED_TRIGGER, $database->getWarnings()[0]);
    }

    public function testTheUpdateCreatesTheShippedTriggerAShopHasLost(): void
    {
        $this->connection()->exec('DROP TRIGGER IF EXISTS `'.self::SHIPPED_TRIGGER.'`');
        file_put_contents($this->file, $this->shippedTriggerBlock('update/sql/3.5.0.sql'));

        $database = new Database($this->connection());
        $database->applyUpdateScript($this->file);
        $database->applyUpdateScript($this->file);

        self::assertSame([], $database->getWarnings());
        self::assertTrue($this->hasTrigger(self::SHIPPED_TRIGGER));
    }

    public function testAScriptKeepsTheTriggerItFindsAndGoesPastOneItCannotCreate(): void
    {
        file_put_contents($this->file, implode("\n", [
            'DROP TRIGGER IF EXISTS `'.self::TRIGGER.'`;',
            'CREATE TRIGGER `'.self::TRIGGER.'` AFTER INSERT ON `a_table_that_does_not_exist` FOR EACH ROW SET @unused = 1;',
            '-- A trigger this database refuses.',
            'CREATE TRIGGER `backup_trigger_refused` AFTER INSERT ON `a_table_that_does_not_exist` FOR EACH ROW SET @unused = 1;',
            'INSERT INTO `'.self::TABLE."` (`note`) VALUES ('after the triggers');",
            '',
        ]));

        $database = new Database($this->connection());
        $database->applyUpdateScript($this->file);

        self::assertTrue($this->hasTrigger(self::TRIGGER));
        self::assertSame(2, $this->rowsOf(self::TABLE));
        self::assertCount(1, $database->getWarnings());
        self::assertStringContainsString('backup_trigger_refused', $database->getWarnings()[0]);
    }

    private function shippedTriggerBlock(string $script): string
    {
        $sql = (string) file_get_contents(THELIA_SETUP_DIRECTORY.$script);
        $start = strpos($sql, 'DROP TRIGGER IF EXISTS `'.self::SHIPPED_TRIGGER.'`');
        self::assertNotFalse($start, $script.' does not create the trigger.');
        $end = strpos($sql, 'DELIMITER ;', $start);
        self::assertNotFalse($end);

        return substr($sql, $start, $end - $start)."DELIMITER ;\n";
    }

    private function hasTrigger(string $name): bool
    {
        $statement = $this->connection()->prepare('SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = ?');
        $statement->execute([$name]);

        return 0 < (int) $statement->fetchColumn();
    }

    private function rowsOf(string $table): int
    {
        return (int) $this->connection()->query('SELECT COUNT(*) FROM `'.$table.'`')->fetchColumn();
    }

    private function dropTables(): void
    {
        $this->connection()->exec('DROP TABLE IF EXISTS `'.self::TABLE.'`');
        $this->connection()->exec('DROP TABLE IF EXISTS `'.self::LOG_TABLE.'`');
    }

    private function connection(): ConnectionInterface
    {
        return Propel::getConnection(ProductTableMap::DATABASE_NAME);
    }
}
