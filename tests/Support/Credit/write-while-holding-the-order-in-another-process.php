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
 * Holds the row of an order from a session of its own, as every write of the credit does, lets
 * the caller ask for the same row, then writes and commits. Run by SettlementConcurrencyTest.
 *
 * Usage: php write-while-holding-the-order-in-another-process.php <order id> <marker file> <pause in ms> <statement>
 *
 * The connection comes from the environment (SETTLEMENT_TEST_DSN, SETTLEMENT_TEST_USER,
 * SETTLEMENT_TEST_PASSWORD). The marker file is written once the order is held.
 */

[$orderId, $markerFile, $pauseMilliseconds, $statement] = [(int) $argv[1], (string) $argv[2], (int) $argv[3], (string) $argv[4]];

$pdo = new PDO(
    (string) getenv('SETTLEMENT_TEST_DSN'),
    (string) getenv('SETTLEMENT_TEST_USER'),
    (string) getenv('SETTLEMENT_TEST_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);

$pdo->beginTransaction();
$pdo->query('SELECT `id` FROM `order` WHERE `id` = '.$orderId.' FOR UPDATE')->closeCursor();
file_put_contents($markerFile, (string) getmypid());
usleep($pauseMilliseconds * 1000);
$pdo->exec($statement);
$pdo->commit();
