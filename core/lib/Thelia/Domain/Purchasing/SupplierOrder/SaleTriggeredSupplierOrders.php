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
use Thelia\Domain\Catalog\Quantity\QuantityScale;
use Thelia\Domain\Catalog\Quantity\SaleElementsDecimals;
use Thelia\Domain\Catalog\Stock\OutOfStockPolicy;
use Thelia\Domain\Purchasing\Enum\SupplierOrderAlert;
use Thelia\Domain\Purchasing\Enum\SupplierOrderState;
use Thelia\Domain\Purchasing\Enum\SupplierSendingMode;
use Thelia\Domain\Purchasing\Supplier\OrderingSupplierResolver;
use Thelia\Domain\Purchasing\SupplierOrder\Exception\SupplierOrderRefusedException;
use Thelia\Domain\Shared\Database\LockConflictDetector;
use Thelia\Log\Tlog;
use Thelia\Model\Lang;
use Thelia\Model\Map\OrderProductTableMap;
use Thelia\Model\Map\ProductSaleElementsTableMap;
use Thelia\Model\Map\SupplierOrderTableMap;
use Thelia\Model\Order;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderProductQuery;
use Thelia\Model\OrderQuery;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Model\ProductSaleElementsSupplierQuery;
use Thelia\Model\Supplier;
use Thelia\Model\SupplierOrder;
use Thelia\Model\SupplierOrderLine;
use Thelia\Model\SupplierOrderLineQuery;
use Thelia\Model\SupplierOrderQuery;
use Thelia\Model\SupplierQuery;

/**
 * The supplier orders a paid customer order calls for: for every combination sold in the mode
 * "order from the supplier" (lines of products and components of packs), what brings its national
 * stock and what is on order (the sent orders; drafts do not count, except the drafts of this very
 * customer order and those the automatic mode is sending now) back to zero, then raised to the
 * minimum of the supplier and rounded up to its pack. One order per supplier, linked to the
 * customer order.
 *
 * The stock and what is expected are read under the lock of the stock rows, in the transaction
 * that writes the draft and its lines: two orders paid at the same time never count the same
 * units, nor what the other ordered. The rule makes a second run harmless: a shortfall already
 * covered by what is expected orders nothing more.
 *
 * Nothing here ever stops the customer order: an e-mail that fails leaves the draft with an alert.
 */
final readonly class SaleTriggeredSupplierOrders
{
    /** How long a draft of a supplier in the automatic mode may take to leave after its creation. */
    private const string SENDING_TIME = '-10 minutes';

    private const int ATTEMPTS = 3;

    public function __construct(
        private SupplierOrderService $service,
        private SupplierOrderSender $sender,
        private OrderingSupplierResolver $resolver,
        private ExpectedQuantityReader $expected,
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
     * What to order so that the stock and what is on order come back to zero: -3 in stock
     * and 1 on order call for 2; a stock or an ordered quantity that covers the shortfall calls
     * for nothing.
     *
     * @param float    $stock    the national stock now, below zero when the sales took more than it had
     * @param float    $expected what is on order
     * @param int|null $decimals the decimals the article is sold with; the shortfall is rounded up to them,
     *                           so that a stock left with a fraction never orders part of a piece
     */
    public static function quantityToOrder(float $stock, float $expected, ?int $decimals = null): float
    {
        $quantity = max(0.0, round(-($stock + $expected), 6));

        if (null === $decimals) {
            return round($quantity, QuantityScale::MAXIMUM_DECIMALS);
        }

        $scale = 10 ** max(0, $decimals);

        return ceil(round($quantity * $scale, 6)) / $scale;
    }

    /**
     * Creates the supplier orders a paid customer order calls for, as drafts, and gives back those
     * created now. A combination with no supplier still ordered from is ordered from its main
     * supplier, else its first one, the draft flagged for the merchant.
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
                $supplierOrder = $this->createDraft(
                    $supplierId,
                    $orderId,
                    $saleElementsIds,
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

        return $created;
    }

    /**
     * Written again when the database broke a deadlock at its expense: nothing else would order it.
     *
     * @param list<int> $saleElementsIds
     */
    private function createDraft(int $supplierId, int $orderId, array $saleElementsIds, string $locale, ?string $alert): ?SupplierOrder
    {
        for ($attempt = 1;; ++$attempt) {
            try {
                return $this->service->createDraftWithLines(
                    $supplierId,
                    $orderId,
                    fn (ConnectionInterface $connection): array => $this->quantitiesUnderLock($orderId, $saleElementsIds, $connection),
                    $locale,
                    $alert,
                );
            } catch (\Throwable $failure) {
                if ($attempt >= self::ATTEMPTS || !LockConflictDetector::isLockConflict($failure)) {
                    throw $failure;
                }
            }
        }
    }

    /**
     * Sends at once the drafts of the suppliers set to the automatic mode; an e-mail that fails
     * leaves the draft, flagged. A supplier inactive, or set to the manual mode, gets nothing, and
     * neither does a draft flagged at its creation: the merchant decides on it first.
     *
     * @param list<int> $supplierOrderIds
     */
    public function sendAutomatically(array $supplierOrderIds): void
    {
        foreach ($supplierOrderIds as $id) {
            $supplierOrder = SupplierOrderQuery::create()->findPk($id);
            $supplier = null === $supplierOrder ? null : SupplierQuery::create()->findPk($supplierOrder->getSupplierId());

            if (null === $supplierOrder || null === $supplier || !self::sendsAtOnce($supplier)
                || SupplierOrderState::Draft !== SupplierOrderState::tryFrom((string) $supplierOrder->getState())
                || null !== SupplierOrderAlert::fromStored($supplierOrder->getAlert())) {
                continue;
            }

            try {
                $this->sender->send($id, null, [], Lang::getDefaultLanguage()->getLocale(), null);
            } catch (\Throwable $failure) {
                // Cancelled meanwhile with its customer order: there is nothing to send any more.
                if ($failure instanceof SupplierOrderRefusedException && SupplierOrderRefusedException::NOT_EDITABLE === $failure->getReason()) {
                    continue;
                }

                Tlog::getInstance()->error(\sprintf('Supplier order %s could not be sent to its supplier: %s', (string) $supplierOrder->getRef(), $failure->getMessage()));
                $this->flag($supplierOrder, SupplierOrderAlert::SendFailed);
            }
        }
    }

    /**
     * A customer order cancelled: its supplier orders still drafts are cancelled, unless other paid
     * orders now count on them (a pack or a minimum ordered more than this order needed): those
     * drafts keep only what the stock and the other open orders leave short. The lines of articles
     * the customer order did not sell, added by the merchant, are left alone, and so is their draft.
     * The orders already sent are flagged, for the shop to tell the supplier. A draft kept earlier
     * for this order, when the customer order it belongs to was cancelled, is reviewed too.
     *
     * @return list<SupplierOrder> the orders cancelled or flagged
     */
    public function cancelFor(Order $order): array
    {
        $touched = [];
        $soldIds = $this->saleElementsOf((int) $order->getId());

        foreach (SupplierOrderQuery::create()->filterByOrderId((int) $order->getId())->find() as $supplierOrder) {
            $state = SupplierOrderState::tryFrom((string) $supplierOrder->getState());

            try {
                if (SupplierOrderState::Draft === $state) {
                    $touched[] = $this->cutOrGiveUp($supplierOrder, $soldIds);
                } elseif (true === $state?->isAwaitingGoods()) {
                    $this->flag($supplierOrder, SupplierOrderAlert::SourceOrderCancelled);
                    $touched[] = $supplierOrder;
                }
            } catch (\Throwable $failure) {
                Tlog::getInstance()->error(\sprintf('Supplier order %s was left as it was when order %s was cancelled: %s', (string) $supplierOrder->getRef(), (string) $order->getRef(), $failure->getMessage()));
            }
        }

        foreach ($this->draftsKeptForOtherOrders((int) $order->getId(), $soldIds) as [$draft, $ids]) {
            try {
                $touched[] = $this->cutOrGiveUp($draft, $ids);
            } catch (\Throwable $failure) {
                Tlog::getInstance()->error(\sprintf('Supplier order %s was left as it was when order %s was cancelled: %s', (string) $draft->getRef(), (string) $order->getRef(), $failure->getMessage()));
            }
        }

        return $touched;
    }

    /**
     * @param list<int> $soldIds
     */
    private function cutOrGiveUp(SupplierOrder $draft, array $soldIds, SupplierOrderAlert $alertIfGone = SupplierOrderAlert::SourceOrderCancelled): SupplierOrder
    {
        try {
            return $this->keepWhatIsStillShort($draft, $soldIds) ?? $this->service->giveUpDraft((int) $draft->getId(), $alertIfGone);
        } catch (SupplierOrderRefusedException $refusal) {
            // Sent while it was being cut down.
            if (SupplierOrderRefusedException::NOT_EDITABLE !== $refusal->getReason()) {
                throw $refusal;
            }

            return $this->service->giveUpDraft((int) $draft->getId(), $alertIfGone);
        }
    }

    /**
     * A paid order edited: the drafts of what it sells less of are cut to what is still short, and the
     * orders already sent are flagged while they bring more of it than the shop would order now.
     *
     * @param list<string> $lowered references of the sale elements sold less of, or no longer
     * @param list<string> $raised  references of those sold more of
     */
    public function reviewAfterEdit(Order $order, array $lowered, array $raised): void
    {
        $references = array_values(array_unique([...$lowered, ...$raised]));

        if ([] === $references) {
            return;
        }

        $loweredIds = [];

        foreach (SupplierOrderQuery::create()->filterByOrderId((int) $order->getId())->find() as $supplierOrder) {
            $changed = false;
            $lowerOnes = [];

            foreach (SupplierOrderLineQuery::create()
                ->filterBySupplierOrderId((int) $supplierOrder->getId())
                ->filterByProductSaleElementsRef($references, Criteria::IN)
                ->filterByProductSaleElementsId(null, Criteria::ISNOTNULL)
                ->find() as $line) {
                $changed = true;

                if (\in_array($line->getProductSaleElementsRef(), $lowered, true)) {
                    $lowerOnes[] = (int) $line->getProductSaleElementsId();
                }
            }

            if (!$changed) {
                continue;
            }

            $loweredIds = [...$loweredIds, ...$lowerOnes];
            $state = SupplierOrderState::tryFrom((string) $supplierOrder->getState());

            try {
                if (SupplierOrderState::Draft === $state && [] !== $lowerOnes) {
                    $this->cutOrGiveUp($supplierOrder, $lowerOnes, SupplierOrderAlert::SourceOrderReduced);
                } elseif (true === $state?->isAwaitingGoods()) {
                    $this->reviewSentOrder($supplierOrder, $lowerOnes);
                }
            } catch (\Throwable $failure) {
                Tlog::getInstance()->error(\sprintf('Supplier order %s was left as it was when order %s was edited: %s', (string) $supplierOrder->getRef(), (string) $order->getRef(), $failure->getMessage()));
            }
        }

        foreach ($this->draftsKeptForOtherOrders((int) $order->getId(), array_values(array_unique($loweredIds))) as [$draft, $soldIds]) {
            $this->cutOrGiveUp($draft, $soldIds);
        }
    }

    /**
     * @param list<int> $loweredIds the sale elements of the order the customer order now sells less of
     */
    private function reviewSentOrder(SupplierOrder $supplierOrder, array $loweredIds): void
    {
        if ([] !== array_intersect($loweredIds, $this->broughtInExcess((int) $supplierOrder->getId(), $loweredIds))) {
            $this->flag($supplierOrder, SupplierOrderAlert::SourceOrderReduced);

            return;
        }

        $this->settleReducedAlert((int) $supplierOrder->getId());
    }

    /**
     * The orders flagged for a customer order lowered that hold an article the given one sells: it may
     * need what they bring in excess.
     */
    public function settleReducedAlertsFor(Order $order): void
    {
        $ids = array_keys($this->soldOnOrder((int) $order->getId()));

        if ([] === $ids) {
            return;
        }

        foreach (SupplierOrderQuery::create()
            ->filterByAlert(SupplierOrderAlert::SourceOrderReduced->value)
            ->useSupplierOrderLineQuery()
                ->filterByProductSaleElementsId($ids, Criteria::IN)
            ->endUse()
            ->distinct()
            ->select(['Id'])
            ->find() as $supplierOrderId) {
            $this->settleReducedAlert((int) $supplierOrderId);
        }
    }

    /** Nothing is left to tell the supplier once the order brings no more than the shop would order now. */
    public function settleReducedAlert(int $supplierOrderId): void
    {
        $flagged = SupplierOrderQuery::create()->filterById($supplierOrderId)->filterByAlert(SupplierOrderAlert::SourceOrderReduced->value)->exists();

        if ($flagged && [] === $this->broughtInExcess($supplierOrderId)) {
            $this->clearAlert($supplierOrderId, SupplierOrderAlert::SourceOrderReduced);
        }
    }

    /**
     * The articles ordered at each sale a supplier order still brings more of than would be ordered
     * without it, the minimum and the pack of the supplier included: what a pack brings beyond the sale
     * is no excess, and neither is an article the merchant added to stock it.
     *
     * @param list<int> $soldIds articles to look at whatever their out-of-stock mode is now
     *
     * @return list<int> sale element ids
     */
    private function broughtInExcess(int $supplierOrderId, array $soldIds = []): array
    {
        $statement = Propel::getConnection(SupplierOrderTableMap::DATABASE_NAME)->prepare(\sprintf(
            'SELECT `line`.`product_sale_elements_id`, %s, `line`.`received_quantity`, `pse`.`quantity`, `pse`.`quantity_decimals`,
                `link`.`minimum_quantity`, `link`.`pack_quantity`
            FROM `supplier_order_line` `line`
            INNER JOIN `supplier_order` ON `supplier_order`.`id` = `line`.`supplier_order_id`
            INNER JOIN `product_sale_elements` `pse` ON `pse`.`id` = `line`.`product_sale_elements_id`
            LEFT JOIN `product_sale_elements_supplier` `link` ON `link`.`product_sale_elements_id` = `pse`.`id`
                AND `link`.`supplier_id` = `supplier_order`.`supplier_id`
            WHERE `supplier_order`.`id` = %d AND (`pse`.`out_of_stock_policy` = %d OR `pse`.`id` IN (%s))',
            ExpectedQuantityReader::STILL_EXPECTED_SQL,
            $supplierOrderId,
            OutOfStockPolicy::OrderFromSupplier->value,
            implode(',', [0, ...$soldIds]),
        ));
        $statement->execute();
        $rows = $statement->fetchAll(\PDO::FETCH_NUM);
        $expected = $this->expected->forSaleElements(array_map(static fn (array $row): int => (int) $row[0], $rows));
        $excess = [];

        foreach ($rows as [$id, $brought, $received, $stock, $decimals, $minimum, $pack]) {
            $short = self::quantityToOrder((float) $stock, $expected[(int) $id]->ordered() - (float) $brought, (int) $decimals);
            $needed = $short <= ExpectedQuantityReader::NOTHING ? 0.0 : SupplierOrderService::orderedQuantity(
                (float) $received + $short,
                null === $minimum ? null : (float) $minimum,
                null === $pack ? null : (float) $pack,
            ) - (float) $received;

            if ((float) $brought > $needed + ExpectedQuantityReader::NOTHING) {
                $excess[] = (int) $id;
            }
        }

        return $excess;
    }

    /**
     * The drafts of the other cancelled or refunded customer orders that hold an article of this one:
     * they were kept for what paid orders still lacked, which may be this one.
     *
     * @param list<int> $soldIds
     *
     * @return list<array{0: SupplierOrder, 1: list<int>}> each draft with the sale elements its own customer order sold
     */
    private function draftsKeptForOtherOrders(int $orderId, array $soldIds): array
    {
        if ([] === $soldIds) {
            return [];
        }

        $drafts = SupplierOrderQuery::create()
            ->filterByState(SupplierOrderState::Draft->value)
            ->filterByOrderId($orderId, Criteria::NOT_EQUAL)
            ->useSupplierOrderLineQuery()
                ->filterByProductSaleElementsId($soldIds, Criteria::IN)
            ->endUse()
            ->distinct()
            ->find();
        $kept = [];

        foreach ($drafts as $draft) {
            $source = OrderQuery::create()->findPk((int) $draft->getOrderId());

            if (null !== $source && ($source->isCancelled(false) || $source->isRefunded(false))) {
                $kept[] = [$draft, $this->saleElementsOf((int) $source->getId())];
            }
        }

        return $kept;
    }

    /**
     * The draft of a cancelled customer order, its lines of the articles that order sold cut down to
     * what the stock and the other open supplier orders still leave short once it is gone; null when
     * nothing is short and it holds no other line, the draft to cancel.
     *
     * @param list<int> $soldIds the sale elements the customer order sold
     */
    private function keepWhatIsStillShort(SupplierOrder $draft, array $soldIds): ?SupplierOrder
    {
        $lines = iterator_to_array(SupplierOrderLineQuery::create()
            ->filterBySupplierOrderId((int) $draft->getId())
            ->find(), false);
        $concerned = array_values(array_filter($lines, static fn (SupplierOrderLine $line): bool => \in_array((int) $line->getProductSaleElementsId(), $soldIds, true)));
        $hasOtherLines = \count($lines) > \count($concerned);

        if ([] === $concerned) {
            return $hasOtherLines ? $draft : null;
        }

        $ids = array_values(array_unique(array_map(static fn (SupplierOrderLine $line): int => (int) $line->getProductSaleElementsId(), $concerned)));
        /** @var array<int|string, float|string> $stocks */
        $stocks = ProductSaleElementsQuery::create()
            ->filterById($ids, Criteria::IN)
            ->select([ProductSaleElementsTableMap::COL_ID, ProductSaleElementsTableMap::COL_QUANTITY])
            ->find()
            ->toKeyValue(ProductSaleElementsTableMap::COL_ID, ProductSaleElementsTableMap::COL_QUANTITY);
        $expected = $this->expected->forSaleElements($ids);
        $decimals = SaleElementsDecimals::of($ids);
        $short = [];

        foreach ($concerned as $line) {
            $id = (int) $line->getProductSaleElementsId();
            $short[(int) $line->getId()] = self::quantityToOrder((float) ($stocks[$id] ?? 0.0), $expected[$id]->ordered(), $decimals[$id] ?? null);
        }

        if (!$hasOtherLines && max($short) <= ExpectedQuantityReader::NOTHING) {
            return null;
        }

        foreach ($concerned as $line) {
            $lineId = (int) $line->getId();

            if ($short[$lineId] <= ExpectedQuantityReader::NOTHING) {
                $this->service->removeLine($lineId, true);
            } elseif ($short[$lineId] < (float) $line->getQuantity() - ExpectedQuantityReader::NOTHING) {
                $this->service->updateLine($lineId, $short[$lineId], $line->getUnitPrice(), true);
            }
        }

        return SupplierOrderQuery::create()->findPk((int) $draft->getId());
    }

    /**
     * The sale elements a customer order sold, in its lines of products and of pack components,
     * whatever their out-of-stock mode is now.
     *
     * @return list<int>
     */
    private function saleElementsOf(int $orderId): array
    {
        /** @var iterable<int|string|null> $ids */
        $ids = OrderProductQuery::create()
            ->filterByOrderId($orderId)
            ->filterByLineType([OrderProduct::LINE_TYPE_PRODUCT, OrderProduct::LINE_TYPE_BUNDLE_COMPONENT], Criteria::IN)
            ->select(['ProductSaleElementsId'])
            ->find();
        $sold = [];

        foreach ($ids as $id) {
            if (null !== $id) {
                $sold[] = (int) $id;
            }
        }

        return array_values(array_unique($sold));
    }

    /** The alerts a new event of the customer order settles, taken off all its supplier orders. */
    public function clearAlertsOfOrder(int $orderId, SupplierOrderAlert ...$alerts): void
    {
        foreach (SupplierOrderQuery::create()->filterByOrderId($orderId)->select(['Id'])->find() as $supplierOrderId) {
            $this->clearAlert((int) $supplierOrderId, ...$alerts);
        }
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
     * @param list<int> $saleElementsIds
     *
     * @return array<int, float> what to order, by product sale element id
     */
    private function quantitiesUnderLock(int $orderId, array $saleElementsIds, ConnectionInterface $connection): array
    {
        $ids = array_map(intval(...), $saleElementsIds);
        sort($ids);

        $lockOrder = $connection->prepare('SELECT `id` FROM `order` WHERE `id` = :id FOR UPDATE');
        $lockOrder->bindValue(':id', $orderId, \PDO::PARAM_INT);
        $lockOrder->execute();

        $lockStock = $connection->prepare('SELECT `id`, `quantity`, `quantity_decimals` FROM `product_sale_elements` WHERE `id` IN ('.implode(',', $ids).') ORDER BY `id` FOR UPDATE');
        $lockStock->execute();
        $expected = $this->expected->forSaleElements($ids, $connection);
        $drafts = $this->expected->draftsOfOrder($orderId, $ids, $connection);
        $leaving = $this->expected->draftsAboutToLeave($orderId, $ids, new \DateTimeImmutable(self::SENDING_TIME), $connection);
        $quantities = [];

        foreach ($lockStock->fetchAll(\PDO::FETCH_NUM) as [$id, $stock, $decimals]) {
            $id = (int) $id;
            // The drafts of this order count: a recall must not add.
            $quantities[$id] = self::quantityToOrder((float) $stock, $expected[$id]->ordered() + $drafts[$id] + $leaving[$id], (int) $decimals);
        }

        return $quantities;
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
