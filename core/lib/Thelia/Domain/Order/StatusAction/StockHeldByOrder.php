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

namespace Thelia\Domain\Order\StatusAction;

use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Thelia\Domain\Order\Enum\OrderHistoryEventType;
use Thelia\Domain\Order\Service\OrderStatusCatalog;
use Thelia\Model\Order;
use Thelia\Model\OrderHistoryQuery;
use Thelia\Model\OrderStatus;

/**
 * Whether the units of an order are out of stock, once a stock action decided one of its
 * status changes. The fixed rule of the core reads it from the statuses alone: a paid order
 * holds its units, an unpaid or cancelled one does not. A stock action that left the stock
 * as it is, or moved it another way, breaks that reading, so the fixed rule weighs this
 * answer to not take out a second time, nor put back, units a stock action kept where they
 * were.
 *
 * Read from the status lines of the order history, which keep the stock operation each
 * change applied since stock actions exist.
 */
final readonly class StockHeldByOrder
{
    public function __construct(
        private OrderStatusCatalog $catalog,
        private EventDispatcherInterface $dispatcher,
    ) {
    }

    /**
     * @return bool|null null when no stock action ever decided a status change of the order, or
     *                   when a status of its history is gone: the statuses tell, as they always did
     */
    public function isHeld(Order $order): ?bool
    {
        if (null === $order->getId()) {
            return null;
        }

        $lines = OrderHistoryQuery::create()
            ->filterByOrderId($order->getId())
            ->filterByEventType(OrderHistoryEventType::STATUS_CHANGED->value)
            ->orderById()
            ->find();

        $held = null;
        $leftNotPaid = false;

        foreach ($lines as $line) {
            $payload = $line->getDecodedPayload();
            $from = $this->statusOf($payload['from'] ?? null);
            $to = $this->statusOf($payload['to'] ?? null);

            if (null === $to || (null === $from && null !== ($payload['from'] ?? null))) {
                return null;
            }

            // Up to the first change a stock action decided, the stock is what the fixed rule
            // made of the statuses.
            // The line of a stock action that decided the stock when the order was placed comes
            // from no status: nothing was held before it.
            if (null === $held && isset($payload['stock_action_id'])) {
                $held = null === $from ? false : $this->heldByTheFixedRuleIn($from, $leftNotPaid, $order);
            }

            if (null !== $held) {
                $held = match ($payload['stock'] ?? null) {
                    'increase' => false,
                    'decrease' => true,
                    default => $held,
                };
            }

            $leftNotPaid = $leftNotPaid || !$to->isNotPaid(true) || (null !== $from && !$from->isNotPaid(true));
        }

        return $held;
    }

    private function heldByTheFixedRuleIn(OrderStatus $status, bool $leftNotPaid, Order $order): bool
    {
        if ($status->isPaid(false)) {
            return true;
        }

        return $status->isNotPaid(true) && !$leftNotPaid && $order->isStockTakenAtCreation($this->dispatcher);
    }

    private function statusOf(mixed $code): ?OrderStatus
    {
        if (!\is_string($code)) {
            return null;
        }

        foreach ($this->catalog->all() as $status) {
            if ($code === $status->getCode()) {
                return $status;
            }
        }

        return null;
    }
}
