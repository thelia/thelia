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
use Propel\Runtime\Propel;
use Thelia\Domain\Credit\Checkout\Exception\CreditLimitExceededException;
use Thelia\Domain\Credit\Service\OutstandingCalculator;
use Thelia\Model\Customer;
use Thelia\Model\Map\OrderTableMap;
use Thelia\Model\Module;
use Thelia\Model\ModuleQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderQuery;
use Thelia\Model\TradeTerms;
use Thelia\Model\TradeTermsAssignment;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;
use Thelia\Test\Trait\ForgetsPooledModels;
use Thelia\Tests\Support\Payment\OnAccountTestPaymentModule;
use Thelia\Tests\Support\Payment\UsesInstantPaymentModules;

/**
 * Two orders of the same buyer, each within the credit left but not both together, placed at the
 * same moment from two real sessions of the database: the second waits for the first, is judged on
 * what it left in the outstanding, and is refused.
 *
 * Each placement is a process of its own (place-on-account-in-another-process.php) that takes the
 * hold, the lock and the judgement of the guard in the order OrderFacade does. The test drives the
 * steps one after the other through marker files: the first holds the lock, the second is started,
 * and what the database made it do (wait, or not) is what is asserted, before the first goes on.
 * The rows are committed, for the processes to see them, and removed by hand.
 */
#[Group('concurrency')]
final class OnAccountPlacementConcurrencyTest extends IntegrationTestCase
{
    use ForgetsPooledModels;
    use UsesInstantPaymentModules;

    protected bool $useTransaction = false;

    private ?Customer $customer = null;

    private ?TradeTerms $terms = null;

    private bool $moduleWasCreated = false;

    private ?Module $module = null;

    /** @var list<Order> */
    private array $orders = [];

    /** @var list<int> */
    private array $orderAddressIds = [];

    /** @var list<resource> */
    private array $processes = [];

    /** @var list<string> */
    private array $markerPrefixes = [];

    protected function setUp(): void
    {
        parent::setUp();

        $connection = $this->getPropelConnection();
        $fixtures = new FixtureFactory($connection);

        $this->moduleWasCreated = null === ModuleQuery::create()->findOneByCode(OnAccountTestPaymentModule::getModuleCode(), $connection);
        $this->module = $this->installPaymentModule(OnAccountTestPaymentModule::class, static::getContainer(), $connection);

        $this->customer = $fixtures->customer($fixtures->customerTitle());
        $this->terms = (new TradeTerms())->setCode('concurrency-'.bin2hex(random_bytes(6)))->setCreditLimit('1000')->setPaymentDelayDays(30);
        $this->terms->setLocale('en_US')->setTitle('Concurrency')->save($connection);
        (new TradeTermsAssignment())->setTradeTermsId($this->terms->getId())->setCustomerId($this->customer->getId())->save($connection);

        // 600 each: either fits in the 1000 of the limit, the two together do not.
        foreach (['600', '600'] as $price) {
            $order = $fixtures->order($this->customer, ['paymentModuleCode' => OnAccountTestPaymentModule::getModuleCode()]);
            $fixtures->orderProduct($order, ['price' => $price, 'promoPrice' => $price]);
            $this->orders[] = $order;
            $this->orderAddressIds[] = (int) $order->getInvoiceOrderAddressId();
            $this->orderAddressIds[] = (int) $order->getDeliveryOrderAddressId();
        }

        Propel::disableInstancePooling();
    }

    protected function tearDown(): void
    {
        try {
            foreach ($this->processes as $process) {
                if (proc_get_status($process)['running']) {
                    proc_terminate($process);
                }

                proc_close($process);
            }

            foreach ($this->markerPrefixes as $prefix) {
                foreach (['blocked', 'locked', 'go'] as $suffix) {
                    if (is_file($prefix.'.'.$suffix)) {
                        unlink($prefix.'.'.$suffix);
                    }
                }
            }

            $this->deleteFixtures();
        } finally {
            $this->uninstallThePaymentModules(static::getContainer());
            self::forgetPooledModels();
            Propel::disableInstancePooling();

            parent::tearDown();
        }
    }

    public function testTheSecondOrderWaitsForTheFirstAndIsRefusedOnWhatItLeftInTheOutstanding(): void
    {
        [$first, $second] = $this->orders;
        $customerId = (int) $this->customer?->getId();

        $firstSession = $this->startPlacement($first);
        $this->waitForAny([$firstSession['prefix'].'.locked'], $firstSession['process'], 'The first placement never took the lock.');

        // The second placement is asked for while the first one holds the account of the buyer.
        $secondSession = $this->startPlacement($second);
        $this->waitForAny([$secondSession['prefix'].'.blocked', $secondSession['prefix'].'.locked'], $secondSession['process'], 'The second placement neither waited nor took the lock.');
        $mustHaveWaited = is_file($secondSession['prefix'].'.blocked') && !is_file($secondSession['prefix'].'.locked');

        touch($firstSession['prefix'].'.go');
        $firstResult = $this->resultOf($firstSession);

        $this->waitForAny([$secondSession['prefix'].'.locked'], $secondSession['process'], 'The second placement never took the lock.');
        touch($secondSession['prefix'].'.go');
        $secondResult = $this->resultOf($secondSession);

        self::assertTrue($mustHaveWaited, 'The second placement took the lock while the first one held it.');
        self::assertTrue($secondResult['waited']);
        self::assertSame('placed', $firstResult['outcome'], (string) $firstResult['failure']);
        self::assertSame('refused', $secondResult['outcome'], 'The second order went over the limit: '.json_encode($secondResult));
        self::assertSame(CreditLimitExceededException::class, $secondResult['failure']);

        $outstanding = $this->getService(OutstandingCalculator::class)->outstandingWithoutMemo($customerId);
        self::assertSame('600.000000', $outstanding);
        self::assertLessThanOrEqual(1000.0, (float) $outstanding, 'The outstanding went over the limit.');
        self::assertSame(1, OrderQuery::create()->filterByCustomerId($customerId)->filterByOutstanding(1)->count(), 'More than one order is on credit.');
    }

    /**
     * @return array{process: resource, prefix: string, pipes: array<int, resource>}
     */
    private function startPlacement(Order $order): array
    {
        $prefix = sys_get_temp_dir().'/credit-concurrency-'.bin2hex(random_bytes(6));
        $this->markerPrefixes[] = $prefix;

        $process = proc_open(
            [\PHP_BINARY, \dirname(__DIR__, 2).'/Support/Credit/place-on-account-in-another-process.php', (string) $order->getCustomerId(), (string) $order->getId(), $prefix],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            getenv(),
        );
        self::assertIsResource($process);
        $this->processes[] = $process;

        return ['process' => $process, 'prefix' => $prefix, 'pipes' => $pipes];
    }

    /**
     * @param list<string> $files
     * @param resource     $process
     */
    private function waitForAny(array $files, $process, string $message): void
    {
        $deadline = microtime(true) + 60;

        while (true) {
            foreach ($files as $file) {
                if (is_file($file)) {
                    return;
                }
            }

            if (!proc_get_status($process)['running']) {
                self::fail($message.' The process ended early.');
            }

            if (microtime(true) > $deadline) {
                self::fail($message);
            }

            usleep(20000);
        }
    }

    /**
     * @param array{process: resource, prefix: string, pipes: array<int, resource>} $session
     *
     * @return array{waited: bool, outcome: string, failure: string|null}
     */
    private function resultOf(array $session): array
    {
        $output = stream_get_contents($session['pipes'][1]);
        $errors = stream_get_contents($session['pipes'][2]);

        $decoded = json_decode((string) $output, true);
        self::assertIsArray($decoded, 'The placement process answered: '.$output.$errors);

        return $decoded;
    }

    private function deleteFixtures(): void
    {
        $session = Propel::getWriteConnection(OrderTableMap::DATABASE_NAME);

        foreach ($this->orders as $order) {
            $session->exec('DELETE FROM `order` WHERE `id` = '.(int) $order->getId());
        }

        foreach ($this->orderAddressIds as $addressId) {
            $session->exec('DELETE FROM `order_address` WHERE `id` = '.$addressId);
        }

        if (null !== $this->customer) {
            $session->exec('DELETE FROM `cart` WHERE `customer_id` = '.(int) $this->customer->getId());
            $session->exec('DELETE FROM `customer` WHERE `id` = '.(int) $this->customer->getId());
        }

        if (null !== $this->terms) {
            $session->exec('DELETE FROM `trade_terms` WHERE `id` = '.(int) $this->terms->getId());
        }

        if ($this->moduleWasCreated && null !== $this->module) {
            $session->exec('DELETE FROM `module_i18n` WHERE `id` = '.(int) $this->module->getId());
            $session->exec('DELETE FROM `module` WHERE `id` = '.(int) $this->module->getId());
        }

        $this->orders = $this->orderAddressIds = $this->processes = [];
        $this->customer = $this->terms = $this->module = null;
    }
}
