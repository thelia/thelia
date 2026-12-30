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

use PHPUnit\Framework\Attributes\Group;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Thelia\Domain\Credit\Exception\InvalidSettlementException;
use Thelia\Domain\Credit\Service\OutstandingCalculator;
use Thelia\Domain\Credit\Service\SettlementService;
use Thelia\Model\Admin;
use Thelia\Model\Customer;
use Thelia\Model\Map\OrderTableMap;
use Thelia\Model\Order;
use Thelia\Model\OrderSettlement;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;
use Thelia\Test\Trait\ForgetsPooledModels;

/**
 * Two administrators on the settlements of one order at the same moment: the second waits for the
 * first, then decides on what the first left, not on what it read before it waited.
 *
 * The first is a process of its own that holds the order
 * (write-while-holding-the-order-in-another-process.php), so the rows are committed, for it to see
 * them, and removed by hand. The instance pool is on, as in a request.
 */
#[Group('concurrency')]
final class SettlementConcurrencyTest extends IntegrationTestCase
{
    use ForgetsPooledModels;

    protected bool $useTransaction = false;

    private string $marker = '';

    private ?Admin $admin = null;

    private ?Customer $customer = null;

    private ?Order $order = null;

    private ?OrderSettlement $settlement = null;

    protected function setUp(): void
    {
        parent::setUp();

        $connection = $this->getPropelConnection();
        $fixtures = new FixtureFactory($connection);
        $this->marker = sys_get_temp_dir().'/settlement-concurrency-'.bin2hex(random_bytes(6));
        $this->admin = $fixtures->admin();
        $this->customer = $fixtures->customer($fixtures->customerTitle());
        $this->order = $fixtures->order($this->customer);
        $fixtures->orderProduct($this->order, ['price' => '800', 'promoPrice' => '800']);
        $this->order->setOutstanding(1)->save($connection);
        Propel::enableInstancePooling();
        $this->settlement = $this->service()->record((int) $this->order->getId(), '300', new \DateTimeImmutable('2026-06-10'), 'transfer', null, null, $this->admin);
    }

    protected function tearDown(): void
    {
        try {
            if (is_file($this->marker)) {
                unlink($this->marker);
            }

            $connection = $this->getPropelConnection();
            $connection->exec('DELETE FROM `order` WHERE `id` = '.(int) $this->order?->getId());
            $connection->exec('DELETE FROM `order_address` WHERE `id` IN ('.(int) $this->order?->getInvoiceOrderAddressId().', '.(int) $this->order?->getDeliveryOrderAddressId().')');
            $connection->exec('DELETE FROM `cart` WHERE `customer_id` = '.(int) $this->customer?->getId());
            $connection->exec('DELETE FROM `customer` WHERE `id` = '.(int) $this->customer?->getId());
            $connection->exec('DELETE FROM `admin` WHERE `id` = '.(int) $this->admin?->getId());
        } finally {
            self::forgetPooledModels();
            Propel::disableInstancePooling();

            parent::tearDown();
        }
    }

    public function testASettlementCancelledMeanwhileIsNotCancelledASecondTime(): void
    {
        $process = $this->holdTheOrderThen(\sprintf("UPDATE `order_settlement` SET `cancelled_at` = '2026-06-11 09:00:00', `cancel_reason` = 'first' WHERE `id` = %d", $this->settlement?->getId()));

        try {
            $this->service()->cancel((int) $this->settlement?->getId(), 'second', $this->admin ?? throw new \LogicException('Set up.'));
            self::fail('The settlement was cancelled twice.');
        } catch (InvalidSettlementException) {
        } finally {
            $this->end($process);
        }

        self::assertSame('first', $this->readColumn('SELECT `cancel_reason` FROM `order_settlement` WHERE `id` = '.(int) $this->settlement?->getId()));
    }

    public function testAReplacementIsCheckedAgainstTheSettlementRecordedMeanwhile(): void
    {
        $orderId = (int) $this->order?->getId();
        $process = $this->holdTheOrderThen(\sprintf(
            "INSERT INTO `order_settlement` (`order_id`, `amount`, `currency_id`, `paid_at`, `method`, `admin_id`, `admin_login`) VALUES (%d, 500, %d, '2026-06-11', 'transfer', 1, 'other')",
            $orderId,
            $this->order?->getCurrencyId(),
        ));

        try {
            $this->service()->replace((int) $this->settlement?->getId(), 'Whole amount', '800', new \DateTimeImmutable('2026-06-11'), 'transfer', null, null, $this->admin ?? throw new \LogicException('Set up.'));
            self::fail('The settlements add up to more than the order.');
        } catch (InvalidSettlementException) {
        } finally {
            $this->end($process);
        }

        self::assertSame('800.000000', $this->readColumn('SELECT SUM(`amount`) FROM `order_settlement` WHERE `cancelled_at` IS NULL AND `order_id` = '.$orderId));
    }

    /**
     * @return resource
     */
    private function holdTheOrderThen(string $statement)
    {
        $manager = Propel::getServiceContainer()->getConnectionManager(OrderTableMap::DATABASE_NAME);

        if (!$manager instanceof ConnectionManagerSingle) {
            self::markTestSkipped('The test database is not served by a single-connection manager.');
        }

        $configuration = $manager->getConfiguration();
        $process = proc_open(
            // The pause leaves this process the time to ask for the order the other one holds.
            [\PHP_BINARY, \dirname(__DIR__, 2).'/Support/Credit/write-while-holding-the-order-in-another-process.php', (string) $this->order?->getId(), $this->marker, '1000', $statement],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', $this->marker.'.err', 'w']],
            $pipes,
            null,
            array_merge(getenv(), [
                'SETTLEMENT_TEST_DSN' => (string) $configuration['dsn'],
                'SETTLEMENT_TEST_USER' => (string) ($configuration['user'] ?? ''),
                'SETTLEMENT_TEST_PASSWORD' => (string) ($configuration['password'] ?? ''),
            ]),
        );
        self::assertIsResource($process);
        $deadline = microtime(true) + 30;

        while (!is_file($this->marker)) {
            if (microtime(true) > $deadline || !proc_get_status($process)['running']) {
                $this->end($process);
                self::fail('The other process never held the order.');
            }

            usleep(20000);
        }

        return $process;
    }

    /**
     * @param resource $process
     */
    private function end($process): void
    {
        while (proc_get_status($process)['running']) {
            usleep(20000);
        }

        proc_close($process);
        $errors = (string) file_get_contents($this->marker.'.err');
        unlink($this->marker.'.err');

        self::assertSame('', $errors);
    }

    private function readColumn(string $sql): string
    {
        return (string) $this->getPropelConnection()->query($sql)->fetchColumn();
    }

    private function service(): SettlementService
    {
        return new SettlementService(new OutstandingCalculator(), $this->getService('event_dispatcher'));
    }
}
