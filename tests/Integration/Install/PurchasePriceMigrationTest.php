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
use Thelia\Model\Map\ProductSaleElementsTableMap;
use Thelia\Test\IntegrationTestCase;

/**
 * The purchase price block of the pending update script.
 *
 * The column is dropped to take the database back to a shop without it, the block
 * read from the shipped script runs (twice for the replay), and the column is
 * compared with the fresh install it was taken from. A schema change commits on
 * its own, so no transaction wraps the cases.
 */
final class PurchasePriceMigrationTest extends IntegrationTestCase
{
    private const PENDING_SCRIPT = '3.5.0.sql';
    private const BLOCK_TITLE = '-- Purchase price of a sale element';

    protected bool $useTransaction = false;

    private array $freshInstallColumn = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->freshInstallColumn = $this->column();
        self::assertNotEmpty($this->freshInstallColumn, 'A fresh install has the purchase price column.');
        $this->connection()->exec('ALTER TABLE `product_sale_elements` DROP COLUMN `purchase_price`');
    }

    protected function tearDown(): void
    {
        if ([] === $this->column()) {
            $this->runBlock();
        }

        parent::tearDown();
    }

    public function testTheBlockBuildsTheColumnOfAFreshInstall(): void
    {
        $this->runBlock();

        self::assertSame($this->freshInstallColumn, $this->column());
    }

    public function testTheBlockCanBeReplayedAndKeepsWhatWasEntered(): void
    {
        $this->runBlock();
        $this->connection()->exec('UPDATE `product_sale_elements` SET `purchase_price` = 3.5 ORDER BY `id` LIMIT 1');
        $entered = $this->connection()->query('SELECT COUNT(*) FROM `product_sale_elements` WHERE `purchase_price` IS NOT NULL')->fetchColumn();

        $this->runBlock();

        self::assertSame($this->freshInstallColumn, $this->column());
        self::assertSame($entered, $this->connection()->query('SELECT COUNT(*) FROM `product_sale_elements` WHERE `purchase_price` IS NOT NULL')->fetchColumn());
    }

    public function testNoExistingRowGetsACostOfZero(): void
    {
        $this->runBlock();

        self::assertSame(
            '0',
            (string) $this->connection()->query('SELECT COUNT(*) FROM `product_sale_elements` WHERE `purchase_price` IS NOT NULL')->fetchColumn(),
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function column(): array
    {
        return $this->connection()->query(
            "SELECT `COLUMN_NAME`, `ORDINAL_POSITION`, `COLUMN_TYPE`, `IS_NULLABLE`, `COLUMN_DEFAULT`, `COLUMN_COMMENT` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'product_sale_elements' AND `COLUMN_NAME` = 'purchase_price'"
        )->fetchAll(\PDO::FETCH_ASSOC);
    }

    private function runBlock(): void
    {
        $script = (string) file_get_contents(THELIA_SETUP_DIRECTORY.'update'.\DIRECTORY_SEPARATOR.'sql'.\DIRECTORY_SEPARATOR.self::PENDING_SCRIPT);
        $start = strpos($script, self::BLOCK_TITLE);
        self::assertIsInt($start, 'The pending update script has no such block.');
        $headerEnd = strpos($script, "\n-- ----", $start);
        self::assertIsInt($headerEnd);
        $end = strpos($script, "\n-- ----", $headerEnd + 1);
        $end = false !== $end ? $end : strpos($script, 'SET FOREIGN_KEY_CHECKS = 1', $headerEnd);
        self::assertIsInt($end);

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
        return Propel::getWriteConnection(ProductSaleElementsTableMap::DATABASE_NAME);
    }
}
