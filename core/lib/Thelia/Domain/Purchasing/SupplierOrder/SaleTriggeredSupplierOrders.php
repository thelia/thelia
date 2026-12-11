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
use Propel\Runtime\Propel;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Domain\Catalog\Quantity\QuantityScale;
use Thelia\Domain\Catalog\Stock\OutOfStockPolicy;
use Thelia\Domain\Purchasing\Enum\SupplierOrderAlert;
use Thelia\Domain\Purchasing\Enum\SupplierOrderState;
use Thelia\Domain\Purchasing\Enum\SupplierSendingMode;
use Thelia\Domain\Purchasing\Supplier\OrderingSupplierResolver;
use Thelia\Domain\SaleUnit\Stock\SaleUnitStockResolver;
use Thelia\Log\Tlog;
use Thelia\Model\Lang;
use Thelia\Model\Map\OrderProductTableMap;
use Thelia\Model\Map\SupplierOrderTableMap;
use Thelia\Model\Order;
use Thelia\Model\OrderProduct;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Model\ProductSaleElementsSupplierQuery;
use Thelia\Model\Supplier;
use Thelia\Model\SupplierOrder;
use Thelia\Model\SupplierOrderQuery;
use Thelia\Model\SupplierQuery;

/**
 * The supplier orders a paid customer order calls for: for every combination sold in the mode
 * "order from the supplier" (lines of products and components of packs), what brings its stock
 * and what the open supplier orders still expect of it back to zero, then raised to the minimum
 * of the supplier and rounded up to its pack. One order per supplier, linked to the customer order.
 *
 * The stock is the one the order found when it took its units, read under the lock of the stock
 * row (SaleStockLevels); what is expected is read under the lock of the same rows, in the
 * transaction that writes the draft and its lines: two orders paid at the same time never count
 * the same units, nor what the other ordered. A customer order gets one order per supplier that
 * is not cancelled, checked under the lock of the customer order.
 *
 * Nothing here ever stops the customer order: an e-mail that fails leaves the draft with an alert.
 */
final readonly class SaleTriggeredSupplierOrders
{
    public function __construct(
        private SupplierOrderService $service,
        private SupplierOrderSender $sender,
        private OrderingSupplierResolver $resolver,
        private ExpectedQuantityReader $expected,
        private SaleStockLevels $stockLevels,
        private SaleUnitStockResolver $saleUnitStockResolver,
        private EventDispatcherInterface $dispatcher,
    ) {
    }

    /**
     * What the order sold of each combination ordered from its supplier, its lines of products and
     * of pack components added up, in one query.
     *
     * @return array<int, float> by product sale element id
     */
    public function soldOnOrder(int $orderId): array
    {
        $statement = Propel::getConnection(OrderProductTableMap::DATABASE_NAME)->prepare(
            'SELECT `op`.`product_sale_elements_id`, SUM(`op`.`quantity`) FROM `order_product` `op`'
            .' INNER JOIN `product_sale_elements` `pse` ON `pse`.`id` = `op`.`product_sale_elements_id`'
            .' WHERE `op`.`order_id` = :orderId AND `op`.`line_type` IN (:product, :component) AND `pse`.`out_of_stock_policy` = :policy'
            .' GROUP BY `op`.`product_sale_elements_id`',
        );
        $statement->bindValue(':orderId', $orderId, \PDO::PARAM_INT);
        $statement->bindValue(':product', OrderProduct::LINE_TYPE_PRODUCT);
        $statement->bindValue(':component', OrderProduct::LINE_TYPE_BUNDLE_COMPONENT);
        $statement->bindValue(':policy', OutOfStockPolicy::OrderFromSupplier->value, \PDO::PARAM_INT);
        $statement->execute();

        $sold = [];

        foreach ($statement->fetchAll(\PDO::FETCH_NUM) as [$id, $quantity]) {
            $sold[(int) $id] = (float) $quantity;
        }

        return $sold;
    }

    /**
     * What to order so that the stock left by the sale and what is still expected come back to
     * zero: -3 left and 1 expected call for 2; a stock or an expected quantity that covers the
     * sale calls for nothing.
     *
     * @param float $stockLeft the stock after the sale took its units, below zero when it was short
     */
    public static function quantityToOrder(float $stockLeft, float $expected): float
    {
        return max(0.0, round(-($stockLeft + $expected), QuantityScale::MAXIMUM_DECIMALS));
    }

    /**
     * Creates the supplier orders a paid customer order calls for, as drafts, and gives back those
     * created now; a supplier that already has an order for this customer order which is not
     * cancelled gets nothing more. A combination with no supplier still ordered from is ordered
     * from its main supplier, else its first one, the draft flagged for the merchant.
     *
     * @return list<SupplierOrder>
     */
    public function createFor(Order $order): array
    {
        $orderId = (int) $order->getId();
        $sold = $this->soldOnOrder($orderId);

        if ([] === $sold) {
            return [];
        }

        [$bySupplier, $flagged] = $this->suppliersOf(array_keys($sold), (string) $order->getRef());
        $locale = $order->getLang()?->getLocale() ?? Lang::getDefaultLanguage()->getLocale();
        $created = [];

        foreach ($bySupplier as $supplierId => $saleElementsIds) {
            try {
                $supplierOrder = $this->service->createDraftWithLines(
                    $supplierId,
                    $orderId,
                    fn (ConnectionInterface $connection): array => $this->quantitiesUnderLock($order, $supplierId, array_intersect_key($sold, array_flip($saleElementsIds)), $connection),
                    $locale,
                    isset($flagged[$supplierId]) ? SupplierOrderAlert::SupplierInactive->value : null,
                );
            } catch (\Throwable $failure) {
                // The draft and its lines are written together or not at all: the other suppliers still get theirs.
                Tlog::getInstance()->error(\sprintf('No supplier order was created for order %s and supplier #%d: %s', (string) $order->getRef(), $supplierId, $failure->getMessage()));

                continue;
            }

            if (null !== $supplierOrder) {
                $created[] = $supplierOrder;
            }
        }

        $this->stockLevels->forget($orderId, Propel::getWriteConnection(SupplierOrderTableMap::DATABASE_NAME));

        return $created;
    }

    /**
     * Sends at once the drafts of the suppliers set to the automatic mode; an e-mail that fails
     * leaves the draft, flagged. A supplier inactive, or set to the manual mode, gets nothing.
     *
     * @param list<int> $supplierOrderIds
     */
    public function sendAutomatically(array $supplierOrderIds): void
    {
        foreach ($supplierOrderIds as $id) {
            $supplierOrder = SupplierOrderQuery::create()->findPk($id);
            $supplier = null === $supplierOrder ? null : SupplierQuery::create()->findPk($supplierOrder->getSupplierId());

            if (null === $supplierOrder || null === $supplier || !self::sendsAtOnce($supplier)
                || SupplierOrderState::Draft !== SupplierOrderState::tryFrom((string) $supplierOrder->getState())) {
                continue;
            }

            try {
                $this->sender->send($id, null, [], Lang::getDefaultLanguage()->getLocale(), null);
            } catch (\Throwable $failure) {
                Tlog::getInstance()->error(\sprintf('Supplier order %s could not be sent to its supplier: %s', (string) $supplierOrder->getRef(), $failure->getMessage()));
                $this->flag($supplierOrder, SupplierOrderAlert::SendFailed);
            }
        }
    }

    /**
     * A customer order cancelled: its supplier orders still drafts are cancelled; those already
     * sent are flagged, for the shop to tell the supplier.
     *
     * @return list<SupplierOrder> the orders cancelled or flagged
     */
    public function cancelFor(Order $order): array
    {
        $touched = [];

        foreach (SupplierOrderQuery::create()->filterByOrderId((int) $order->getId())->find() as $supplierOrder) {
            $state = SupplierOrderState::tryFrom((string) $supplierOrder->getState());

            try {
                if (SupplierOrderState::Draft === $state) {
                    $touched[] = $this->service->cancel((int) $supplierOrder->getId());
                } elseif (\in_array($state, [SupplierOrderState::Sent, SupplierOrderState::PartiallyReceived, SupplierOrderState::Received], true)) {
                    $this->flag($supplierOrder, SupplierOrderAlert::SourceOrderCancelled);
                    $touched[] = $supplierOrder;
                }
            } catch (\Throwable $failure) {
                Tlog::getInstance()->error(\sprintf('Supplier order %s was left as it was when order %s was cancelled: %s', (string) $supplierOrder->getRef(), (string) $order->getRef(), $failure->getMessage()));
            }
        }

        return $touched;
    }

    /** An alert the event that settles it makes pointless is taken off. */
    public function clearAlert(int $supplierOrderId, SupplierOrderAlert ...$alerts): void
    {
        $supplierOrder = SupplierOrderQuery::create()->findPk($supplierOrderId);

        if (null !== $supplierOrder && \in_array(SupplierOrderAlert::fromStored($supplierOrder->getAlert()), $alerts, true)) {
            $supplierOrder->setAlert(null)->save();
        }
    }

    public static function sendsAtOnce(Supplier $supplier): bool
    {
        return (bool) $supplier->getActive() && SupplierSendingMode::Automatic === SupplierSendingMode::fromStored($supplier->getSendingMode());
    }

    private function flag(SupplierOrder $supplierOrder, SupplierOrderAlert $alert): void
    {
        $supplierOrder->setAlert($alert->value)->save();
    }

    /**
     * What one supplier is asked for, decided in the transaction that writes the draft: the
     * customer order and the stock rows locked, in the ascending id the payments lock them in.
     *
     * @param array<int, float> $sold by product sale element id
     *
     * @return array<int, float> what to order, by product sale element id
     */
    private function quantitiesUnderLock(Order $order, int $supplierId, array $sold, ConnectionInterface $connection): array
    {
        $orderId = (int) $order->getId();
        $ids = array_keys($sold);
        sort($ids);

        $lockOrder = $connection->prepare('SELECT `id` FROM `order` WHERE `id` = :id FOR UPDATE');
        $lockOrder->bindValue(':id', $orderId, \PDO::PARAM_INT);
        $lockOrder->execute();
        $connection->prepare('SELECT `id` FROM `product_sale_elements` WHERE `id` IN ('.implode(',', array_map(intval(...), $ids)).') ORDER BY `id` FOR UPDATE')->execute();

        $alreadyOrdered = SupplierOrderQuery::create()
            ->filterByOrderId($orderId)
            ->filterBySupplierId($supplierId)
            ->filterByState(SupplierOrderState::Cancelled->value, Criteria::NOT_EQUAL)
            ->exists($connection);

        if ($alreadyOrdered) {
            return [];
        }

        $left = $this->stockLeftBySale($order, $sold, $connection);
        $expected = $this->expected->forSaleElements($ids, $connection);
        $quantities = [];

        foreach ($sold as $id => $quantity) {
            $quantities[$id] = self::quantityToOrder($left[$id], $expected[$id]->total);
        }

        return $quantities;
    }

    /**
     * The stock each combination was left with by the sale: what the order found when it took its
     * units, less what it sold. An order whose takes were not recorded (placed before, or by a
     * module that takes the stock its own way) is read from the stock now, under the lock: the
     * stock of its sale unit when the unit keeps one, the units already gone when the order took
     * them at its creation.
     *
     * @param array<int, float> $sold
     *
     * @return array<int, float>
     */
    private function stockLeftBySale(Order $order, array $sold, ConnectionInterface $connection): array
    {
        $found = $this->stockLevels->foundBy((int) $order->getId(), $connection);
        $left = [];
        $takenAtCreation = null;

        foreach ($sold as $id => $quantity) {
            if (isset($found[$id])) {
                $left[$id] = $found[$id] - $quantity;

                continue;
            }

            $takenAtCreation ??= $this->tookItsStockAtCreation($order);
            $now = $this->stockNow($order, $id, $connection);
            $left[$id] = $takenAtCreation ? $now : $now - $quantity;
        }

        return $left;
    }

    private function stockNow(Order $order, int $productSaleElementsId, ConnectionInterface $connection): float
    {
        $national = ProductSaleElementsQuery::create()->filterById($productSaleElementsId)->select(['Quantity'])->findOne($connection);

        return $this->saleUnitStockResolver->availableQuantity($order->getSaleUnitId(), $productSaleElementsId, (float) $national);
    }

    private function tookItsStockAtCreation(Order $order): bool
    {
        try {
            return $order->isStockManagedOnOrderCreation($this->dispatcher);
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * The supplier each combination is ordered from, grouped, in two queries: the ordering supplier,
     * else the main one, else the first one, whatever their state: the merchant is told by the
     * flag of the draft, and decides.
     *
     * @param list<int> $saleElementsIds
     *
     * @return array{0: array<int, list<int>>, 1: array<int, true>} sale elements by supplier id, and the suppliers flagged
     */
    private function suppliersOf(array $saleElementsIds, string $orderRef): array
    {
        $resolved = $this->resolver->forSaleElements($saleElementsIds);
        $bySupplier = [];
        $flagged = [];
        $missing = array_values(array_diff($saleElementsIds, array_keys($resolved)));

        foreach ($resolved as $saleElementsId => $link) {
            $bySupplier[(int) $link->getSupplierId()][] = $saleElementsId;
        }

        if ([] === $missing) {
            return [$bySupplier, $flagged];
        }

        $fallbacks = [];

        foreach (ProductSaleElementsSupplierQuery::create()
            ->filterByProductSaleElementsId($missing, Criteria::IN)
            ->orderByIsMain(Criteria::DESC)
            ->orderByPosition()
            ->orderById()
            ->find() as $link) {
            $fallbacks[(int) $link->getProductSaleElementsId()] ??= (int) $link->getSupplierId();
        }

        foreach ($missing as $saleElementsId) {
            if (!isset($fallbacks[$saleElementsId])) {
                // No supplier at all: the link was removed after the mode was chosen.
                Tlog::getInstance()->error(\sprintf('Combination #%d of order %s is ordered from its supplier but has no supplier left: nothing could be ordered.', $saleElementsId, $orderRef));

                continue;
            }

            $bySupplier[$fallbacks[$saleElementsId]][] = $saleElementsId;
            $flagged[$fallbacks[$saleElementsId]] = true;
        }

        return [$bySupplier, $flagged];
    }
}
