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

use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Connection\ConnectionInterface;
use Thelia\Domain\Catalog\Stock\OutOfStockPolicy;
use Thelia\Domain\Order\Service\StockMovement;
use Thelia\Model\MetaData;
use Thelia\Model\MetaDataQuery;
use Thelia\Model\ProductSaleElementsQuery;

/**
 * The stock a customer order found when it took its units, for each combination ordered from its
 * supplier at each sale: what the take read under the lock of the stock row, kept on the order
 * until it is paid. The supplier orders of the sale are counted from it, never from a stock read
 * apart, that the other orders may have moved meanwhile. A stock floored at zero still says what
 * the order found before it.
 *
 * Written in the transaction of the take: a take rolled back leaves nothing.
 */
final readonly class SaleStockLevels
{
    public const string META_KEY = 'purchasing_stock_found_by_sale';

    /**
     * @param iterable<StockMovement|null> $movements what the order took, in the order of its takes
     */
    public function record(int $orderId, iterable $movements, ConnectionInterface $connection): void
    {
        $found = [];

        foreach ($movements as $movement) {
            if (null !== $movement) {
                // Two lines of the same combination: the order found what the first one found.
                $found[$movement->productSaleElementsId] ??= $movement->previousQuantity;
            }
        }

        if ([] !== $found) {
            /** @var list<int|string> $orderedFromSupplier */
            $orderedFromSupplier = ProductSaleElementsQuery::create()
                ->filterById(array_keys($found), Criteria::IN)
                ->filterByOutOfStockPolicy(OutOfStockPolicy::OrderFromSupplier->value)
                ->select(['Id'])
                ->find($connection)
                ->getData();
            $found = array_intersect_key($found, array_flip(array_map(intval(...), $orderedFromSupplier)));
        }

        $stored = self::query($orderId)->findOne($connection);

        if ([] === $found) {
            // A take again (a payment after a cancellation) replaces what an earlier one found.
            $stored?->delete($connection);

            return;
        }

        ($stored ?? (new MetaData())->setMetaKey(self::META_KEY)->setElementKey(MetaData::ORDER_KEY)->setElementId($orderId))
            ->setIsSerialized(false)
            ->setValue(json_encode($found, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION))
            ->save($connection);
    }

    /**
     * @return array<int, float> the stock the order found, by product sale element id; empty when
     *                           its takes were not recorded
     */
    public function foundBy(int $orderId, ConnectionInterface $connection): array
    {
        $stored = self::query($orderId)->findOne($connection);
        $decoded = null === $stored ? null : json_decode((string) $stored->getValue(), true);
        $found = [];

        if (\is_array($decoded)) {
            foreach ($decoded as $id => $quantity) {
                if (is_numeric($quantity)) {
                    $found[(int) $id] = (float) $quantity;
                }
            }
        }

        return $found;
    }

    /** What the order found was counted: a later payment never counts it twice. */
    public function forget(int $orderId, ConnectionInterface $connection): void
    {
        self::query($orderId)->delete($connection);
    }

    private static function query(int $orderId): MetaDataQuery
    {
        return MetaDataQuery::create()
            ->filterByMetaKey(self::META_KEY)
            ->filterByElementKey(MetaData::ORDER_KEY)
            ->filterByElementId($orderId);
    }
}
