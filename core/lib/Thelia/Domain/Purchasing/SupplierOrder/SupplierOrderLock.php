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

namespace Thelia\Domain\Purchasing\SupplierOrder;

use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;
use Thelia\Domain\Purchasing\SupplierOrder\Exception\SupplierOrderRefusedException;
use Thelia\Model\Map\SupplierOrderLineTableMap;
use Thelia\Model\Map\SupplierOrderTableMap;
use Thelia\Model\SupplierOrder;
use Thelia\Model\SupplierOrderLine;
use Thelia\Model\SupplierOrderLineQuery;
use Thelia\Model\SupplierOrderQuery;

/**
 * Holds a supplier order (SELECT … FOR UPDATE) for the transaction of the caller, and reads it and
 * its lines as the database last committed them. Every read here is a locking read: a plain read
 * gives back the snapshot the first plain read of the transaction fixed (InnoDB, REPEATABLE READ),
 * and a write held behind the lock would decide on what another request has changed meanwhile.
 * Propel hands back the object it already has in memory for a row: what is read here replaces it.
 */
final class SupplierOrderLock
{
    /**
     * @throws SupplierOrderRefusedException
     */
    public static function order(int $id, ConnectionInterface $connection): SupplierOrder
    {
        SupplierOrderTableMap::removeInstanceFromPool($id);

        return SupplierOrderQuery::create()->filterById($id)->lockForUpdate()->findOne($connection)
            ?? throw SupplierOrderRefusedException::notFound($id);
    }

    /**
     * The lines of an order held by order(), as the database has them.
     *
     * @return array<int, SupplierOrderLine> by id, in their order
     */
    public static function lines(int $supplierOrderId, ConnectionInterface $connection): array
    {
        $pooling = Propel::disableInstancePooling();

        try {
            $found = SupplierOrderLineQuery::create()
                ->filterBySupplierOrderId($supplierOrderId)
                ->orderByPosition()
                ->orderById()
                ->lockForUpdate()
                ->find($connection);
        } finally {
            if ($pooling) {
                Propel::enableInstancePooling();
            }
        }

        $lines = [];

        foreach ($found as $line) {
            SupplierOrderLineTableMap::addInstanceToPool($line);
            $lines[(int) $line->getId()] = $line;
        }

        return $lines;
    }

    /**
     * One line, as the database has it, whichever order it belongs to.
     */
    public static function line(int $lineId, ConnectionInterface $connection): ?SupplierOrderLine
    {
        SupplierOrderLineTableMap::removeInstanceFromPool($lineId);

        return SupplierOrderLineQuery::create()->filterById($lineId)->lockForUpdate()->findOne($connection);
    }
}
