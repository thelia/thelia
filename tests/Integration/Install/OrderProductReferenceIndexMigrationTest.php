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
use Thelia\Model\Map\OrderProductTableMap;
use Thelia\Test\IntegrationTestCase;

/**
 * The index on the combination reference of an order line, which the stock reports
 * join on, as the pending update script adds it to a shop that has none.
 */
final class OrderProductReferenceIndexMigrationTest extends IntegrationTestCase
{
    private const INDEX = 'idx_order_product_sale_elements_ref';
    private const BLOCK_TITLE = '-- Reference of the combination on an order line';

    protected bool $useTransaction = false;

    /** @var list<array<string, mixed>> */
    private array $freshInstallIndex = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->freshInstallIndex = $this->index();
        self::assertNotEmpty($this->freshInstallIndex, 'A fresh install has the index.');
        $this->connection()->exec('ALTER TABLE `order_product` DROP INDEX `'.self::INDEX.'`');
    }

    protected function tearDown(): void
    {
        if ([] === $this->index()) {
            $this->runBlock();
        }

        parent::tearDown();
    }

    public function testTheBlockBuildsTheIndexOfAFreshInstall(): void
    {
        $this->runBlock();

        self::assertSame($this->freshInstallIndex, $this->index());
    }

    public function testTheBlockCanBeReplayed(): void
    {
        $this->runBlock();
        $this->runBlock();

        self::assertSame($this->freshInstallIndex, $this->index());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function index(): array
    {
        return $this->connection()->query(
            "SELECT `INDEX_NAME`, `SEQ_IN_INDEX`, `COLUMN_NAME`, `NON_UNIQUE` FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order_product' AND `INDEX_NAME` = '".self::INDEX."' ORDER BY `SEQ_IN_INDEX`"
        )->fetchAll(\PDO::FETCH_ASSOC);
    }

    private function runBlock(): void
    {
        $script = (string) file_get_contents(THELIA_SETUP_DIRECTORY.'update'.\DIRECTORY_SEPARATOR.'sql'.\DIRECTORY_SEPARATOR.'3.5.0.sql');
        $start = strpos($script, self::BLOCK_TITLE);
        self::assertIsInt($start, 'The pending update script has no such block.');
        $headerEnd = strpos($script, "\n-- ----", $start);
        self::assertIsInt($headerEnd);
        $end = strpos($script, "\n-- ----", $headerEnd + 1);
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
        return Propel::getWriteConnection(OrderProductTableMap::DATABASE_NAME);
    }
}
