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

namespace Thelia\Domain\Order\Service;

use Propel\Runtime\Exception\PropelException;
use Thelia\Domain\Catalog\Quantity\QuantityScale;
use Thelia\Domain\Shipping\Service\ShippedQuantityCalculator;
use Thelia\Model\Map\OrderVersionTableMap;
use Thelia\Model\Order;
use Thelia\Model\OrderStatus;
use Thelia\Model\OrderStatusQuery;
use Thelia\Model\OrderVersionQuery;

/**
 * The units of an order the buyer has: they left in a shipped parcel and no return brought them
 * back. A refund does not put them back in stock.
 *
 * A sent order has its shipments since they exist (ShipEverythingOnSentListener, and the update to
 * 3.3 for the older ones). One without any, written by an import for instance, left entirely.
 */
final readonly class ShippedUnits
{
    public function __construct(private ShippedQuantityCalculator $shippedQuantities = new ShippedQuantityCalculator())
    {
    }

    /**
     * @return array<int, float> by order line id; a line the buyer has nothing of is absent
     *
     * @throws PropelException
     */
    public function withTheBuyer(Order $order): array
    {
        $shipped = $this->shippedQuantities->shippedByOrderProduct($order);
        $leftWithoutAShipment = [] === $shipped && $this->wentThrough($order, static fn (OrderStatus $status): bool => $status->isSent());
        $units = [];

        foreach ($order->getOrderProducts() as $line) {
            $ordered = (float) $line->getQuantity();
            $left = $leftWithoutAShipment && $line->isShippableLine() && 1 !== (int) $line->getVirtual()
                ? $ordered
                : $shipped[(int) $line->getId()] ?? 0.0;
            $returned = $ordered - $line->getQuantityNotReturned();
            $withTheBuyer = round($left - $returned, QuantityScale::MAXIMUM_DECIMALS);

            if ($withTheBuyer > 0.0) {
                $units[(int) $line->getId()] = $withTheBuyer;
            }
        }

        return $units;
    }

    /**
     * Those a refund left out of the stock: the order paid again must not take them a second time.
     *
     * @return array<int, float> by order line id
     *
     * @throws PropelException
     */
    public function leftOutByARefund(Order $order): array
    {
        if (!$this->wentThrough($order, static fn (OrderStatus $status): bool => $status->isRefunded())) {
            return [];
        }

        $units = $this->withTheBuyer($order);

        foreach ($order->getOrderProducts() as $line) {
            $lineId = (int) $line->getId();

            if (isset($units[$lineId])) {
                // A status changed by hand gave everything back, the units of the buyer included.
                $units[$lineId] = max(0.0, min($units[$lineId], round($line->getQuantityNotReturned() - (float) $line->getQuantityReleased(), QuantityScale::MAXIMUM_DECIMALS)));
            }
        }

        return $units;
    }

    /**
     * Whether the order has, or once had, such a status.
     *
     * @param \Closure(OrderStatus): bool $matches
     *
     * @throws PropelException
     */
    private function wentThrough(Order $order, \Closure $matches): bool
    {
        $statusIds = OrderVersionQuery::create()
            ->filterById($order->getId())
            ->select([OrderVersionTableMap::COL_STATUS_ID])
            ->distinct()
            ->find()
            ->getData();

        foreach (OrderStatusQuery::create()->findPks([...$statusIds, $order->getStatusId()]) as $status) {
            if ($matches($status)) {
                return true;
            }
        }

        return false;
    }
}
