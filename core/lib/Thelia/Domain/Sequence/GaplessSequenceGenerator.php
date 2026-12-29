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

namespace Thelia\Domain\Sequence;

use Propel\Runtime\Connection\ConnectionInterface;

/**
 * Allocates strictly consecutive numbers from a named counter stored in the
 * order_sequence table.
 *
 * The increment is a single atomic upsert executed on the caller's connection.
 * When the caller runs inside a transaction, the counter row stays locked until
 * commit and the increment is rolled back with everything else — numbers are
 * gapless by construction. Callers should therefore allocate as late as
 * possible in their transaction to keep the serialization window short.
 */
final readonly class GaplessSequenceGenerator
{
    /**
     * @param int $startAfter the last number already used elsewhere, for a counter that does not exist yet
     */
    public function next(string $sequenceName, ConnectionInterface $connection, int $startAfter = 0): int
    {
        // Counter creation and increment must be a single statement. A separate
        // INSERT IGNORE hitting the existing row would take a shared lock
        // (InnoDB duplicate-key check) that two concurrent allocations then
        // both try to upgrade for the increment — a guaranteed deadlock; the
        // upsert takes the exclusive lock directly. LAST_INSERT_ID(expr) makes
        // the incremented value readable on this session without another read.
        $statement = $connection->prepare(
            'INSERT INTO `order_sequence` (`name`, `current_value`) VALUES (:name, LAST_INSERT_ID(:first))
             ON DUPLICATE KEY UPDATE `current_value` = LAST_INSERT_ID(`current_value` + 1)'
        );
        $statement->bindValue(':name', $sequenceName, \PDO::PARAM_STR);
        $statement->bindValue(':first', $startAfter + 1, \PDO::PARAM_INT);
        $statement->execute();

        return (int) $connection->lastInsertId();
    }

    /**
     * The last number the counter gave, null while it does not exist.
     */
    public function current(string $sequenceName, ConnectionInterface $connection): ?int
    {
        $statement = $connection->prepare('SELECT `current_value` FROM `order_sequence` WHERE `name` = :name');
        $statement->bindValue(':name', $sequenceName, \PDO::PARAM_STR);
        $statement->execute();
        $value = $statement->fetchColumn();

        return is_numeric($value) ? (int) $value : null;
    }

    /**
     * Force the counter to a given value, e.g. when taking over an externally
     * managed numbering series. The next allocated number will be value + 1.
     */
    public function set(string $sequenceName, int $value, ConnectionInterface $connection): void
    {
        $statement = $connection->prepare(
            'INSERT INTO `order_sequence` (`name`, `current_value`) VALUES (:name, :value)
             ON DUPLICATE KEY UPDATE `current_value` = :value'
        );
        $statement->bindValue(':name', $sequenceName, \PDO::PARAM_STR);
        $statement->bindValue(':value', $value, \PDO::PARAM_INT);
        $statement->execute();
    }
}
