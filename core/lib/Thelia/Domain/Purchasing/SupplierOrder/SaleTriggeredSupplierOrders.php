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
use Propel\Runtime\Propel;
use Thelia\Domain\Catalog\Quantity\QuantityScale;
use Thelia\Domain\Catalog\Stock\OutOfStockPolicy;
use Thelia\Domain\Purchasing\Enum\SupplierOrderAlert;
use Thelia\Domain\Purchasing\Enum\SupplierOrderState;
use Thelia\Domain\Purchasing\Enum\SupplierSendingMode;
use Thelia\Domain\Purchasing\Supplier\OrderingSupplierResolver;
use Thelia\Log\Tlog;
use Thelia\Model\Lang;
use Thelia\Model\Map\OrderProductTableMap;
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
 * "order from the supplier" (lines of products and components of packs), the part its stock did
 * not cover is ordered from its ordering supplier, one order per supplier, linked to the customer
 * order. Creating them twice for the same customer order and supplier is never possible (unique key).
 *
 * Nothing here ever stops the customer order: a failure is logged, an e-mail that fails leaves the
 * draft with an alert.
 */
final readonly class SaleTriggeredSupplierOrders
{
    public function __construct(
        private SupplierOrderService $service,
        private SupplierOrderSender $sender,
        private OrderingSupplierResolver $resolver,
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
     * @param list<int> $productSaleElementsIds
     *
     * @return array<int, float> the stock of each combination now, by id
     */
    public function stockOf(array $productSaleElementsIds): array
    {
        if ([] === $productSaleElementsIds) {
            return [];
        }

        /** @var list<array{Id: int|string, Quantity: int|string|float|null}> $rows */
        $rows = ProductSaleElementsQuery::create()
            ->filterById($productSaleElementsIds, Criteria::IN)
            ->select(['Id', 'Quantity'])
            ->find()
            ->getData();
        $stock = [];

        foreach ($rows as $row) {
            $stock[(int) $row['Id']] = (float) $row['Quantity'];
        }

        return $stock;
    }

    /**
     * The part of a sale the stock did not cover: 2 in stock and 3 sold call for 1. A stock already
     * below zero covers nothing.
     *
     * @param float $stockForTheSale the stock the sale found, before it took its own units
     */
    public static function uncoveredQuantity(float $sold, float $stockForTheSale): float
    {
        return max(0.0, round($sold - max(0.0, $stockForTheSale), QuantityScale::MAXIMUM_DECIMALS));
    }

    /**
     * Creates the supplier orders a paid customer order calls for, as drafts, and gives back those
     * created now; a supplier that already has its order for this customer order gets nothing more.
     * A combination with no supplier still ordered from is ordered from its main supplier when that
     * one is inactive, the draft flagged; with no supplier at all, it is left out and logged.
     *
     * @param array<int, float>|null $uncovered the part to order by product sale element id; null:
     *                                          read from the stock now, the order having taken its units
     *
     * @return list<SupplierOrder>
     */
    public function createFor(Order $order, ?array $uncovered = null): array
    {
        $orderId = (int) $order->getId();

        if (null === $uncovered) {
            $sold = $this->soldOnOrder($orderId);
            $stock = $this->stockOf(array_keys($sold));
            $uncovered = [];

            foreach ($sold as $id => $quantity) {
                $uncovered[$id] = self::uncoveredQuantity($quantity, ($stock[$id] ?? 0.0) + $quantity);
            }
        }

        $uncovered = array_filter($uncovered, static fn (float $quantity): bool => $quantity > 0);

        if ([] === $uncovered) {
            return [];
        }

        [$bySupplier, $inactive] = $this->suppliersOf(array_keys($uncovered), (string) $order->getRef());
        $locale = $order->getLang()?->getLocale() ?? Lang::getDefaultLanguage()->getLocale();
        $created = [];

        foreach ($bySupplier as $supplierId => $saleElementsIds) {
            if (SupplierOrderQuery::create()->filterByOrderId($orderId)->filterBySupplierId($supplierId)->exists()) {
                continue;
            }

            try {
                $supplierOrder = $this->service->createDraft($supplierId, $orderId);
            } catch (\Throwable $failure) {
                // Most likely the same order created meanwhile by another request: the unique key held.
                Tlog::getInstance()->warning(\sprintf('No supplier order was created for order %s and supplier #%d: %s', (string) $order->getRef(), $supplierId, $failure->getMessage()));

                continue;
            }

            foreach ($saleElementsIds as $saleElementsId) {
                try {
                    $this->service->addLine((int) $supplierOrder->getId(), $saleElementsId, $uncovered[$saleElementsId], $locale);
                } catch (\Throwable $failure) {
                    Tlog::getInstance()->error(\sprintf('Combination #%d of order %s was not added to supplier order %s: %s', $saleElementsId, (string) $order->getRef(), (string) $supplierOrder->getRef(), $failure->getMessage()));
                }
            }

            if (isset($inactive[$supplierId])) {
                $this->flag($supplierOrder, SupplierOrderAlert::SupplierInactive);
            }

            $created[] = $supplierOrder;
        }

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
     * The supplier each combination is ordered from, grouped, in two queries: the ordering supplier,
     * else the main one when it is inactive (flagged).
     *
     * @param list<int> $saleElementsIds
     *
     * @return array{0: array<int, list<int>>, 1: array<int, true>} sale elements by supplier id, and the inactive suppliers
     */
    private function suppliersOf(array $saleElementsIds, string $orderRef): array
    {
        $resolved = $this->resolver->forSaleElements($saleElementsIds);
        $bySupplier = [];
        $inactive = [];
        $missing = array_values(array_diff($saleElementsIds, array_keys($resolved)));

        foreach ($resolved as $saleElementsId => $link) {
            $bySupplier[(int) $link->getSupplierId()][] = $saleElementsId;
        }

        if ([] !== $missing) {
            $mains = ProductSaleElementsSupplierQuery::create()
                ->filterByProductSaleElementsId($missing, Criteria::IN)
                ->filterByIsMain(1)
                ->useSupplierQuery()
                    ->filterByActive(0)
                ->endUse()
                ->find();

            foreach ($mains as $link) {
                $bySupplier[(int) $link->getSupplierId()][] = (int) $link->getProductSaleElementsId();
                $inactive[(int) $link->getSupplierId()] = true;
            }

            $orphans = array_diff($missing, $mains->getColumnValues('ProductSaleElementsId'));

            foreach ($orphans as $orphan) {
                Tlog::getInstance()->warning(\sprintf('Combination #%d of order %s is ordered from its supplier but has none still ordered from: nothing was ordered.', $orphan, $orderRef));
            }
        }

        return [$bySupplier, $inactive];
    }
}
