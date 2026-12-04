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

/*
 * Places an order paid on account from a process of its own, the way OrderFacade does it around the
 * credit guard (its own kernel, its own connection, the guard of the container): the hold is taken
 * before the transaction, the lock first thing in it, then the transaction reads the order it is
 * about to judge (which fixes its view of the database), and, once told to go on, the guard judges
 * the order and the transaction ends. Run by OnAccountPlacementConcurrencyTest with the environment
 * of the test process, so that it works on the same database.
 *
 * Usage: php place-on-account-in-another-process.php <customer id> <order id> <marker prefix>
 *
 * The lock is first asked for with a wait of one second: a database that makes the process wait
 * longer than that is what the file "<prefix>.blocked" records, the lock is then asked for again
 * with a long wait. "<prefix>.locked" is written once the lock is held and the order read; the
 * process then waits for "<prefix>.go". Prints, as JSON, whether it had to wait for the lock, its
 * outcome (placed, or refused with the class of the refusal) and the failure that is not one.
 */

use App\Kernel;
use Propel\Runtime\Propel;
use Thelia\Domain\Credit\Checkout\Exception\CreditOrderRefusedException;
use Thelia\Domain\Credit\Checkout\Service\CreditPlacementGuard;
use Thelia\Model\CustomerQuery;
use Thelia\Model\Map\OrderTableMap;
use Thelia\Model\OrderQuery;

require dirname(__DIR__, 3).'/tests/bootstrap.php';

[$customerId, $orderId, $prefix] = [(int) ($argv[1] ?? 0), (int) ($argv[2] ?? 0), (string) ($argv[3] ?? '')];

$kernel = new Kernel('test', false);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
$container->get('thelia.translator');
$container->get('thelia.url.manager');

$isALockWaitTimeout = static function (Throwable $failure): bool {
    for ($cause = $failure; null !== $cause; $cause = $cause->getPrevious()) {
        if (str_contains($cause->getMessage(), 'Lock wait timeout exceeded')) {
            return true;
        }
    }

    return false;
};

Propel::disableInstancePooling();

$outcome = ['waited' => false, 'outcome' => 'failed', 'failure' => null];
$connection = Propel::getWriteConnection(OrderTableMap::DATABASE_NAME);

try {
    $guard = $container->get(CreditPlacementGuard::class);
    $customer = CustomerQuery::create()->findPk($customerId) ?? throw new RuntimeException('No customer '.$customerId);
    $order = OrderQuery::create()->findPk($orderId) ?? throw new RuntimeException('No order '.$orderId);
    $hold = $guard->prepare($customer, $order->getPaymentModuleId(), true) ?? throw new RuntimeException('Not paid on account');

    $connection->beginTransaction();

    try {
        $connection->exec('SET SESSION innodb_lock_wait_timeout = 1');

        try {
            $guard->lock($hold, $connection);
        } catch (Throwable $failure) {
            if (!$isALockWaitTimeout($failure)) {
                throw $failure;
            }

            $outcome['waited'] = true;
            file_put_contents($prefix.'.blocked', (string) getmypid());
            $connection->exec('SET SESSION innodb_lock_wait_timeout = 120');
            $guard->lock($hold, $connection);
        }

        // What the placement reads once it holds the lock: the view of the database is fixed from here on.
        OrderQuery::create()->findPk($orderId, $connection);
        file_put_contents($prefix.'.locked', (string) getmypid());

        $deadline = microtime(true) + 120;

        while (!is_file($prefix.'.go')) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('Never told to go on.');
            }

            usleep(20000);
        }

        $guard->verify($hold, OrderQuery::create()->findPk($orderId, $connection) ?? throw new RuntimeException('No order'), $connection);
        $connection->commit();
        $outcome['outcome'] = 'placed';
    } catch (CreditOrderRefusedException $refused) {
        $connection->rollBack();
        $outcome['outcome'] = 'refused';
        $outcome['failure'] = $refused::class;
    } catch (Throwable $failure) {
        if ($connection->inTransaction()) {
            $connection->rollBack();
        }

        throw $failure;
    }
} catch (Throwable $failure) {
    $outcome['failure'] = $failure::class.': '.$failure->getMessage();
}

echo json_encode($outcome, \JSON_THROW_ON_ERROR);

$kernel->shutdown();
