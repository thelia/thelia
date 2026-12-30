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
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Thelia\Domain\Order\OrderFacade;
use Thelia\Domain\Order\StatusAction\StockHeldByOrder;
use Thelia\Model\Cart;
use Thelia\Model\OrderProductQuery;

/**
 * The units the unpaid order of a cart took from the stock the cart sells from.
 *
 * They are not missing to that cart: paying the order again, or replacing it, which gives them
 * back first, sells them once. A check of the stock of a cart adds them to what the shop has left;
 * without them, whoever ordered the last unit could never pay for it.
 */
final readonly class UnpaidOrderStock
{
    /**
     * @param \Closure(): OrderFacade $orderFacade a closure, as the facade reserves the stock and the reservation asks this class
     */
    public function __construct(
        #[AutowireServiceClosure(OrderFacade::class)]
        private \Closure $orderFacade,
        private StockHeldByOrder $stockHeldByOrder,
        private StockDecrementer $stockDecrementer,
        private EventDispatcherInterface $dispatcher,
    ) {
    }

    /**
     * The components of a pack are counted, not the pack, whose sale element holds no stock. A
     * virtual product is left out: its stock limits no cart.
     *
     * @return array<int, float> by sale element id; empty without an unpaid order, or when the order holds no stock (left for the payment, or given back since)
     *
     * @throws PropelException
     */
    public function takenFor(Cart $cart): array
    {
        $order = ($this->orderFacade)()->findUnpaidOrderOf($cart);

        if (null === $order || !($this->stockHeldByOrder->isHeld($order) ?? $order->isStockStillGovernedByCreation($this->dispatcher))) {
            return [];
        }

        $orderSaleUnitId = $order->getSaleUnitId();
        $cartSaleUnitId = $cart->getSaleUnitId();
        $taken = [];

        foreach (OrderProductQuery::create()->filterByOrderId($order->getId())->find() as $line) {
            $saleElementsId = (int) $line->getProductSaleElementsId();

            if ($saleElementsId <= 0 || !$line->movesStockOfItsOwn() || 1 === (int) $line->getVirtual()) {
                continue;
            }

            // The cart moved to another sale unit since: the units left a stock it does not sell from.
            if ($orderSaleUnitId !== $cartSaleUnitId
                && ($this->stockDecrementer->movesSaleUnitStock($orderSaleUnitId, $saleElementsId)
                    || $this->stockDecrementer->movesSaleUnitStock($cartSaleUnitId, $saleElementsId))) {
                continue;
            }

            $taken[$saleElementsId] = round(($taken[$saleElementsId] ?? 0.0) + (float) $line->getQuantity(), 6);
        }

        return $taken;
    }
}
