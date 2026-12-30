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
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderStatus;
use Thelia\Test\IntegrationTestCase;

/**
 * An update cut in the middle of a block is run again from the top: what the first run had
 * started must still be finished by the replay.
 */
final class SupplierUpgradeReplayTest extends IntegrationTestCase
{
    private const SCRIPT = '3.5.0.sql';
    private const RETURNED_STOCK_BLOCK = '-- What of an order line is back in stock already';

    protected bool $useTransaction = false;

    private ?int $productId = null;
    private ?int $saleElementId = null;
    private ?int $profileId = null;
    private ?int $orderId = null;
    private ?int $customerId = null;

    protected function tearDown(): void
    {
        if (!$this->hasEnteredRestockDate()) {
            $this->runAll($this->statements('-- Supplier orders'));
        }

        if (null !== $this->productId) {
            $this->connection()->exec('DELETE FROM `product` WHERE `id` = '.$this->productId);
        }

        if (null !== $this->profileId) {
            $this->connection()->exec('DELETE FROM `profile` WHERE `id` = '.$this->profileId);
        }

        if (null !== $this->orderId) {
            $this->connection()->exec('DELETE FROM `order` WHERE `id` = '.$this->orderId);
        }

        if (null !== $this->customerId) {
            $this->connection()->exec('DELETE FROM `customer` WHERE `id` = '.$this->customerId);
        }

        parent::tearDown();
    }

    public function testARunCutAfterTheNewRestockDateColumnStillKeepsTheEnteredDates(): void
    {
        $this->aSaleElementExpectedOn('2030-05-17');
        $this->connection()->exec('ALTER TABLE `product_sale_elements` DROP COLUMN `entered_restock_date`');
        $block = $this->statements('-- Supplier orders');

        $this->runUntil($block, 'ADD COLUMN `entered_restock_date`', 'EXECUTE add_column_statement');
        $this->runAll($block);

        self::assertSame(
            '2030-05-17',
            $this->connection()->query('SELECT `entered_restock_date` FROM `product_sale_elements` WHERE `id` = '.$this->saleElementId)->fetchColumn(),
        );
        self::assertSame(
            'restock date the merchant entered; restock_date shows it again once no sent supplier order expects the combination',
            $this->connection()->query("SELECT `COLUMN_COMMENT` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'product_sale_elements' AND `COLUMN_NAME` = 'entered_restock_date'")->fetchColumn(),
        );
    }

    public function testARunCutAfterTheNewSupplierResourcesStillGrantsThem(): void
    {
        $block = $this->statements('-- Suppliers');
        $this->aProfileThatManagesTheProducts();
        $this->removeTheSupplierResources();

        $this->runUntil($block, 'INSERT IGNORE INTO `resource` (', null);
        $this->runAll($block);

        self::assertSame(3, $this->grantedSupplierResources());
    }

    public function testAReplayOfAFinishedRunDoesNotGiveARemovedRightBack(): void
    {
        $block = $this->statements('-- Suppliers');
        $this->aProfileThatManagesTheProducts();
        $this->removeTheSupplierResources();
        $this->runAll($block);
        $this->connection()->exec("DELETE `profile_resource` FROM `profile_resource` INNER JOIN `resource` ON `resource`.`id` = `profile_resource`.`resource_id` WHERE `resource`.`code` = 'admin.purchase-price' AND `profile_resource`.`profile_id` = ".$this->profileId);

        $this->runAll($block);

        self::assertSame(2, $this->grantedSupplierResources());
    }

    public function testARunCutAfterTheNewReturnedQuantityColumnStillCountsWhatIsBackInStock(): void
    {
        $lineId = $this->aLineOfARefundedOrder(3.0);
        $this->connection()->exec('ALTER TABLE `order_product` DROP COLUMN `quantity_restocked`, DROP COLUMN `quantity_released`, DROP COLUMN `quantity_written_off`');
        $block = $this->statements(self::RETURNED_STOCK_BLOCK);

        $this->runUntil($block, 'ADD `quantity_restocked`', 'EXECUTE add_column_statement');
        $this->runAll($block);

        self::assertSame(3.0, $this->releasedQuantityOf($lineId));
        self::assertSame(
            'how much of the line the returns received on the order put back in stock',
            $this->connection()->query("SELECT `COLUMN_COMMENT` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'order_product' AND `COLUMN_NAME` = 'quantity_restocked'")->fetchColumn(),
        );
    }

    public function testAReplayOfAFinishedRunLeavesWhatIsBackInStockAsItIs(): void
    {
        $lineId = $this->aLineOfARefundedOrder(3.0);
        $this->connection()->exec('UPDATE `order_product` SET `quantity_released` = 1 WHERE `id` = '.$lineId);

        $this->runAll($this->statements(self::RETURNED_STOCK_BLOCK));

        self::assertSame(1.0, $this->releasedQuantityOf($lineId));
    }

    private function aLineOfARefundedOrder(float $quantity): int
    {
        $factory = $this->createFixtureFactory();
        $customer = $factory->customer($factory->customerTitle());
        $this->customerId = $customer->getId();
        $order = $factory->order($customer, ['statusCode' => OrderStatus::CODE_REFUNDED]);
        $this->orderId = $order->getId();
        $line = (new OrderProduct())
            ->setOrderId($order->getId())
            ->setProductRef('replay-returned')
            ->setProductSaleElementsRef('replay-returned')
            ->setProductSaleElementsId(1)
            ->setTitle('A returned product')
            ->setQuantity($quantity)
            ->setPrice('10.000000')
            ->setPromoPrice('10.000000')
            ->setWasNew(0)
            ->setWasInPromo(0)
            ->setVirtual(0);
        $line->save();

        return $line->getId();
    }

    private function releasedQuantityOf(int $orderProductId): float
    {
        return (float) $this->connection()->query('SELECT `quantity_released` FROM `order_product` WHERE `id` = '.$orderProductId)->fetchColumn();
    }

    private function aSaleElementExpectedOn(string $date): void
    {
        $this->connection()->exec("INSERT INTO `product` (`ref`, `visible`, `position`, `created_at`, `updated_at`) VALUES ('replay-restock', 0, 1, NOW(), NOW())");
        $this->productId = (int) $this->connection()->query("SELECT `id` FROM `product` WHERE `ref` = 'replay-restock'")->fetchColumn();
        $this->connection()->exec('INSERT INTO `product_sale_elements` (`product_id`, `ref`, `quantity`, `restock_date`, `created_at`, `updated_at`) VALUES ('.$this->productId.", 'replay-restock', 0, '".$date."', NOW(), NOW())");
        $this->saleElementId = (int) $this->connection()->query('SELECT `id` FROM `product_sale_elements` WHERE `product_id` = '.$this->productId)->fetchColumn();
    }

    private function aProfileThatManagesTheProducts(): void
    {
        $this->connection()->exec("INSERT INTO `profile` (`code`, `created_at`, `updated_at`) VALUES ('replay-catalog', NOW(), NOW())");
        $this->profileId = (int) $this->connection()->query("SELECT `id` FROM `profile` WHERE `code` = 'replay-catalog'")->fetchColumn();
        $this->connection()->exec('INSERT INTO `profile_resource` (`profile_id`, `resource_id`, `access`, `created_at`, `updated_at`) SELECT '.$this->profileId.", `id`, 15, NOW(), NOW() FROM `resource` WHERE `code` = 'admin.product'");
    }

    private function removeTheSupplierResources(): void
    {
        $this->connection()->exec("DELETE FROM `resource` WHERE `code` IN ('admin.supplier', 'admin.supplier-order', 'admin.purchase-price')");
    }

    private function grantedSupplierResources(): int
    {
        return (int) $this->connection()->query("SELECT COUNT(*) FROM `profile_resource` INNER JOIN `resource` ON `resource`.`id` = `profile_resource`.`resource_id` WHERE `resource`.`code` IN ('admin.supplier', 'admin.supplier-order', 'admin.purchase-price') AND `profile_resource`.`profile_id` = ".$this->profileId)->fetchColumn();
    }

    private function hasEnteredRestockDate(): bool
    {
        return false !== $this->connection()->query("SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'product_sale_elements' AND `COLUMN_NAME` = 'entered_restock_date'")->fetchColumn();
    }

    /**
     * @return list<string>
     */
    private function statements(string $blockTitle): array
    {
        $script = (string) file_get_contents(THELIA_SETUP_DIRECTORY.'update'.\DIRECTORY_SEPARATOR.'sql'.\DIRECTORY_SEPARATOR.self::SCRIPT);
        $start = strpos($script, "\n".$blockTitle."\n");
        self::assertIsInt($start, 'The update script has no such block.');
        $headerEnd = strpos($script, "\n-- ----", $start + 1);
        self::assertIsInt($headerEnd);
        $end = strpos($script, "\n-- ----", $headerEnd + 1);
        self::assertIsInt($end);

        $statements = [];
        foreach (explode(";\n", substr($script, $headerEnd + 1, $end - $headerEnd - 1)) as $chunk) {
            $sql = trim(preg_replace('/^\s*--.*$/m', '', $chunk) ?? '');

            if ('' !== $sql) {
                $statements[] = $sql;
            }
        }

        return $statements;
    }

    /**
     * @param list<string> $statements
     */
    private function runAll(array $statements): void
    {
        foreach ($statements as $sql) {
            $this->connection()->exec($sql);
        }
    }

    /**
     * Runs the script as far as a cut would have let it: up to the statement holding
     * `$marker`, then up to the one holding `$thenMarker` when the first only prepares it.
     *
     * @param list<string> $statements
     */
    private function runUntil(array $statements, string $marker, ?string $thenMarker): void
    {
        $reached = false;

        foreach ($statements as $sql) {
            $this->connection()->exec($sql);
            $reached = $reached || str_contains($sql, $marker);

            if ($reached && (null === $thenMarker || str_contains($sql, $thenMarker))) {
                return;
            }
        }

        self::fail('The block never reached '.$marker);
    }

    private function connection(): ConnectionInterface
    {
        return Propel::getWriteConnection(ProductSaleElementsTableMap::DATABASE_NAME);
    }
}
