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
use Thelia\Model\Map\SupplierTableMap;
use Thelia\Test\IntegrationTestCase;

/**
 * The safety days of the replenishment, added by the 3.5.0 update script.
 *
 * Each case takes the shop back to what it held before the block, runs the block
 * read from the shipped script, and compares with the fresh install. A schema
 * change commits on its own, so no transaction wraps the cases; the block runs
 * again afterwards to put the fresh install shape back.
 */
final class SupplierSafetyDaysMigrationTest extends IntegrationTestCase
{
    private const SCRIPT = '3.5.0.sql';
    private const BLOCK_TITLE = '-- Replenishment: safety days';
    private const SETTING = 'replenishment_safety_days';

    protected bool $useTransaction = false;

    /** @var list<array<string, mixed>> */
    private array $freshInstallShape = [];

    /** @var list<array<string, mixed>> */
    private array $freshInstallTitles = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->freshInstallShape = $this->shape();
        $this->freshInstallTitles = $this->titles();
        $this->takeTheShopBackBeforeTheBlock();
    }

    protected function tearDown(): void
    {
        $this->runBlock();

        parent::tearDown();
    }

    public function testSafetyDaysColumnIsTheOneOfTheFreshInstall(): void
    {
        $this->runBlock();

        self::assertContains('safety_days', array_column($this->shape(), 'COLUMN_NAME'));
        self::assertSame($this->freshInstallShape, $this->shape());
    }

    public function testSafetyDaysSettingIsSeededAtZeroWithItsTitles(): void
    {
        $this->runBlock();

        self::assertSame('0', $this->setting());
        self::assertNotEmpty($this->titles());
        self::assertSame($this->freshInstallTitles, $this->titles());
    }

    public function testSafetyDaysBlockCanBeReplayedAndKeepsTheValueOfTheShop(): void
    {
        $this->runBlock();
        $this->connection()->exec(\sprintf("UPDATE `config` SET `value` = '4' WHERE `name` = '%s'", self::SETTING));

        try {
            $this->runBlock();

            self::assertSame('4', $this->setting());
            self::assertSame($this->freshInstallShape, $this->shape());
        } finally {
            $this->connection()->exec(\sprintf("UPDATE `config` SET `value` = '0' WHERE `name` = '%s'", self::SETTING));
        }
    }

    private function takeTheShopBackBeforeTheBlock(): void
    {
        // DROP COLUMN IF EXISTS is MariaDB only: the CI runs on MySQL.
        $exists = (int) $this->connection()->query(
            "SELECT COUNT(*) FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'supplier' AND `COLUMN_NAME` = 'safety_days'"
        )->fetchColumn();

        if (0 < $exists) {
            $this->connection()->exec('ALTER TABLE `supplier` DROP COLUMN `safety_days`');
        }

        // The titles go with the variable, by the cascade of their foreign key.
        $this->connection()->exec(\sprintf("DELETE FROM `config` WHERE `name` = '%s'", self::SETTING));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function shape(): array
    {
        return $this->connection()->query(
            "SELECT `COLUMN_NAME`, `ORDINAL_POSITION`, `COLUMN_TYPE`, `IS_NULLABLE`, `COLUMN_DEFAULT`, `COLUMN_COMMENT` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'supplier' ORDER BY `ORDINAL_POSITION`"
        )->fetchAll(\PDO::FETCH_ASSOC);
    }

    private function setting(): string|false
    {
        return $this->connection()->query(\sprintf("SELECT `value` FROM `config` WHERE `name` = '%s'", self::SETTING))->fetchColumn();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function titles(): array
    {
        return $this->connection()->query(
            \sprintf("SELECT `config_i18n`.`locale`, `config_i18n`.`title` FROM `config_i18n` INNER JOIN `config` ON `config`.`id` = `config_i18n`.`id` WHERE `config`.`name` = '%s' ORDER BY `config_i18n`.`locale`", self::SETTING)
        )->fetchAll(\PDO::FETCH_ASSOC);
    }

    private function runBlock(): void
    {
        foreach ($this->blockStatements() as $statement) {
            $this->connection()->exec($statement);
        }
    }

    /**
     * @return list<string>
     */
    private function blockStatements(): array
    {
        $script = (string) file_get_contents(THELIA_SETUP_DIRECTORY.'update'.\DIRECTORY_SEPARATOR.'sql'.\DIRECTORY_SEPARATOR.self::SCRIPT);
        $start = strpos($script, self::BLOCK_TITLE);
        self::assertIsInt($start, 'The update script has no such block: '.self::BLOCK_TITLE);

        // The block runs from the end of its header to the header of the next block, or to the end of the script.
        $headerEnd = strpos($script, "\n-- ----", $start);
        self::assertIsInt($headerEnd);
        $end = strpos($script, "\n-- ----", $headerEnd + 1);
        $end = false !== $end ? $end : strpos($script, 'SET FOREIGN_KEY_CHECKS = 1', $headerEnd);
        self::assertIsInt($end);

        $statements = [];

        foreach (explode(";\n", substr($script, $headerEnd + 1, $end - $headerEnd - 1)) as $chunk) {
            $sql = trim(preg_replace('/^\s*--.*$/m', '', $chunk) ?? '');

            if ('' !== $sql) {
                $statements[] = $sql;
            }
        }

        self::assertNotEmpty($statements);

        return $statements;
    }

    private function connection(): ConnectionInterface
    {
        return Propel::getWriteConnection(SupplierTableMap::DATABASE_NAME);
    }
}
