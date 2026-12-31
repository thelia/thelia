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
use Psr\Clock\ClockInterface;
use Thelia\Domain\Catalog\Quantity\QuantityScale;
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
use Thelia\Model\Map\SupplierOrderTableMap;
use Thelia\Model\Order;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderQuery;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Model\ProductSaleElementsSupplierQuery;
use Thelia\Model\Supplier;
use Thelia\Model\SupplierOrder;
use Thelia\Model\SupplierOrderLineQuery;
use Thelia\Model\SupplierOrderQuery;

/**
 * The supplier orders the sales call for: for every combination sold in the mode "order from the
 * supplier" (lines of products and components of packs), what brings its national stock and what
 * is on order (the sent orders; drafts do not count) back to zero, less what the other sales
 * already asked of the drafts they opened. The sales of a supplier gather in one draft until it is
 * sent: each line keeps the customer orders that asked for it, and its quantity is what they ask
 * together, raised to the minimum of the supplier and rounded up to its pack.
 *
 * The stock and what is expected are read under the lock of the stock rows, in the transaction
 * that writes the draft and its lines, the supplier locked first: two orders paid at the same time
 * never open two drafts nor count the same units. The rule makes a second run harmless: a sale
 * already asked for asks nothing more.
 *
 * In the automatic mode the draft leaves once a day, at the hour of the supplier (sendDue(), run by
 * the command supplier-order:send-due); a sale that comes after opens the next draft.
 *
 * Nothing here ever stops the customer order: an e-mail that fails leaves the draft with an alert.
 */
final readonly class SaleTriggeredSupplierOrders
{
    private const int ATTEMPTS = 3;

    private const int ER_LOCK_WAIT_TIMEOUT = 1205;

    public function __construct(
        private SupplierOrderService $service,
        private SupplierOrderSender $sender,
        private OrderingSupplierResolver $resolver,
        private ExpectedQuantityReader $expected,
        private ClockInterface $clock,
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
     * What to order so that the stock and what is on order come back to zero: -3 in stock and 1 on
     * order call for 2; a stock or an ordered quantity that covers the shortfall calls for nothing.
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
     * What one sale asks of the draft of its supplier: its part of the shortfall the other sales
     * did not already ask for, never more than it sold, less what it asked before (an order
     * edited, or paid again).
     *
     * @param float $shortfall    what the stock and what is on order leave short
     * @param float $sold         what the order sold of the combination
     * @param float $askedByOrder what the order already asked of the drafts the sales opened
     * @param float $askedByOther what the other orders asked of them
     */
    public static function askedBySale(float $shortfall, float $sold, float $askedByOrder, float $askedByOther): float
    {
        $share = min($sold, max(0.0, $shortfall - $askedByOther));

        return max(0.0, round($share - $askedByOrder, QuantityScale::MAXIMUM_DECIMALS));
    }

    /**
     * Adds what a paid customer order calls for to the draft of each supplier, opened when there is
     * none, and gives back the drafts it changed. A combination with no supplier still ordered from
     * is ordered from its main supplier, else its first one, the draft flagged for the merchant.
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
        $changed = [];

        foreach ($bySupplier as $supplierId => $saleElementsIds) {
            try {
                $supplierOrder = self::retried(fn (): ?SupplierOrder => $this->service->addSaleToDraft(
                    $supplierId,
                    $orderId,
                    fn (ConnectionInterface $connection): array => $this->askedUnderLock($orderId, array_intersect_key($sold, array_flip($saleElementsIds)), $connection),
                    $locale,
                    isset($flagged[$supplierId]) ? SupplierOrderAlert::SupplierInactive->value : null,
                ));
            } catch (\Throwable $failure) {
                // The draft and its lines are written together or not at all: the other suppliers still get theirs.
                Tlog::getInstance()->error(\sprintf('Nothing was ordered for order %s from supplier #%d: %s', (string) $order->getRef(), $supplierId, $failure->getMessage()));

                continue;
            }

            if (null !== $supplierOrder) {
                $changed[] = $supplierOrder;
            }
        }

        return $changed;
    }

    /**
     * Sends the drafts the sales opened at the suppliers set to the automatic mode, once the hour
     * of their supplier has come: a draft opened after that hour waits for the next day. An e-mail
     * that fails leaves the draft, flagged; a draft sent, cancelled or emptied meanwhile is left as
     * it is; a draft flagged waits for the merchant, and a supplier inactive, or set to the manual
     * mode, gets nothing.
     *
     * @return list<SupplierOrder> the drafts sent
     */
    public function sendDue(?int $limit = null): array
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone(date_default_timezone_get()));
        $candidates = SupplierOrderQuery::create()
            ->filterBySaleTriggered(1)
            ->filterByState(SupplierOrderState::Draft->value)
            ->filterByAlert(null, Criteria::ISNULL)
            ->useSupplierQuery()
                ->filterByActive(1)
                ->filterBySendingMode(SupplierSendingMode::Automatic->value)
            ->endUse()
            ->orderById()
            ->find();
        $sent = [];

        foreach ($candidates as $draft) {
            if (null !== $limit && \count($sent) >= $limit) {
                break;
            }

            $supplier = $draft->getSupplier();

            if (null === $supplier || !self::isDue($draft, $supplier, $now)) {
                continue;
            }

            try {
                $sent[] = $this->sender->send((int) $draft->getId(), null, [], Lang::getDefaultLanguage()->getLocale(), null);
            } catch (SupplierOrderRefusedException $refused) {
                // Sent or cancelled meanwhile, by the merchant or another run, or left empty: nothing failed.
                Tlog::getInstance()->info(\sprintf('Supplier order %s was not sent automatically: %s', (string) $draft->getRef(), $refused->getMessage()));
            } catch (\Throwable $failure) {
                Tlog::getInstance()->error(\sprintf('Supplier order %s could not be sent to its supplier: %s', (string) $draft->getRef(), $failure->getMessage()));
                $this->flag($draft, SupplierOrderAlert::SendFailed);
            }
        }

        return $sent;
    }

    /**
     * The last time the hour of the supplier came, at or before now: today at that hour once it
     * has come, else yesterday.
     */
    public static function lastSendingSlot(Supplier $supplier, \DateTimeImmutable $now): \DateTimeImmutable
    {
        $time = $supplier->getSendingTime('H:i:s');
        [$hour, $minute, $second] = array_map(intval(...), explode(':', \is_string($time) && '' !== $time ? $time : '17:00:00') + [1 => '0', 2 => '0']);
        $slot = $now->setTime($hour, $minute, $second);

        return $slot > $now ? $slot->modify('-1 day') : $slot;
    }

    /** A draft is due once the hour of its supplier came after it was opened. */
    private static function isDue(SupplierOrder $draft, Supplier $supplier, \DateTimeImmutable $now): bool
    {
        $openedAt = $draft->getCreatedAt();

        return $openedAt instanceof \DateTimeInterface
            && \DateTimeImmutable::createFromInterface($openedAt) < self::lastSendingSlot($supplier, $now);
    }

    /**
     * A customer order cancelled: what it asked goes from the drafts the sales opened, and the units
     * it gives back to the stock cover the other sales. Each line of the articles it sold comes back
     * to what the paid orders still ask and the stock still lacks; a draft left empty is cancelled.
     * The orders already sent and still awaited are flagged, for the shop to tell the supplier.
     *
     * @param list<string> $refsGivenBack the refs an edit took off the order before, whose stock came back too
     *
     * @return list<SupplierOrder> the orders changed, cancelled or flagged
     */
    public function cancelFor(Order $order, array $refsGivenBack = []): array
    {
        $touched = $this->withdraw($order, $refsGivenBack, true);

        foreach ($this->supplierOrdersAskedBy((int) $order->getId()) as $supplierOrder) {
            if (true === SupplierOrderState::tryFrom((string) $supplierOrder->getState())?->isAwaitingGoods()) {
                $this->flag($supplierOrder, SupplierOrderAlert::SourceOrderCancelled);
                $touched[] = $supplierOrder;
            }
        }

        return $touched;
    }

    /**
     * A paid customer order edited: what it no longer sells goes from the drafts the sales opened,
     * as for a cancelled one. What it newly lacks is asked by createFor(), called after.
     *
     * @param list<string> $refsGivenBack the refs the edit took off the order
     *
     * @return list<SupplierOrder> the drafts changed or cancelled
     */
    public function reduceFor(Order $order, array $refsGivenBack = []): array
    {
        return $this->withdraw($order, $refsGivenBack, false);
    }

    /**
     * The drafts are read from the last one opened: when the stock covers a part of what the sales
     * ask, the last ones to ask give way first, across the drafts as on a line.
     *
     * @param list<string> $refsGivenBack
     *
     * @return list<SupplierOrder>
     */
    private function withdraw(Order $order, array $refsGivenBack, bool $cancelled): array
    {
        $orderId = (int) $order->getId();
        $keptById = [];
        $keptByRef = [];

        foreach ($this->linesOfOrder($orderId) as [$saleElementsId, $ref, $quantity]) {
            $keptById[$saleElementsId] = ($keptById[$saleElementsId] ?? 0.0) + $quantity;
            $keptByRef[$ref] = ($keptByRef[$ref] ?? 0.0) + $quantity;
        }

        $givenBack = array_keys($keptById);

        if ([] !== $refsGivenBack) {
            foreach (ProductSaleElementsQuery::create()->filterByRef($refsGivenBack, Criteria::IN)->select(['Id'])->find() as $id) {
                $givenBack[] = (int) $id;
            }
        }

        if ($cancelled) {
            $keptById = [];
            $keptByRef = [];
        }

        $touched = [];

        foreach ($this->saleDraftsOf($orderId, $givenBack) as $draft) {
            $draftId = (int) $draft->getId();

            try {
                $touched[] = self::retried(fn (): SupplierOrder => $this->service->withdrawSaleFromDraft(
                    $draftId,
                    $orderId,
                    fn (ConnectionInterface $connection, array $saleElementsIds): array => $this->shortUnderLock($draftId, $orderId, $saleElementsIds, $keptById, $connection),
                    $givenBack,
                    $keptByRef,
                ));
            } catch (\Throwable $failure) {
                Tlog::getInstance()->error(\sprintf('Supplier order %s was left as it was when order %s was cancelled or edited: %s', (string) $draft->getRef(), (string) $order->getRef(), $failure->getMessage()));
            }
        }

        return $touched;
    }

    /**
     * What the order sells now, products and components of packs, whatever the mode of the
     * combination is today: it may have changed since the sale.
     *
     * @return list<array{0: int, 1: string, 2: float}> product sale element id, ref, quantity
     */
    private function linesOfOrder(int $orderId): array
    {
        $statement = Propel::getConnection(OrderProductTableMap::DATABASE_NAME)->prepare(
            'SELECT `product_sale_elements_id`, `product_sale_elements_ref`, `quantity` FROM `order_product`'
            .' WHERE `order_id` = :orderId AND `line_type` IN (:product, :component)',
        );
        $statement->bindValue(':orderId', $orderId, \PDO::PARAM_INT);
        $statement->bindValue(':product', OrderProduct::LINE_TYPE_PRODUCT);
        $statement->bindValue(':component', OrderProduct::LINE_TYPE_BUNDLE_COMPONENT);
        $statement->execute();

        return array_map(static fn (array $row): array => [(int) $row[0], (string) $row[1], (float) $row[2]], $statement->fetchAll(\PDO::FETCH_NUM));
    }

    /**
     * The drafts of the sales a customer order asked of, or where a sale asks for one of these
     * sale elements, the last opened first.
     *
     * @param list<int> $saleElementsIds
     *
     * @return list<SupplierOrder>
     */
    private function saleDraftsOf(int $orderId, array $saleElementsIds): array
    {
        $statement = Propel::getConnection(SupplierOrderTableMap::DATABASE_NAME)->prepare(\sprintf(
            'SELECT DISTINCT `supplier_order`.`id` FROM `supplier_order_line_order` `asked`
            INNER JOIN `supplier_order_line` `line` ON `line`.`id` = `asked`.`supplier_order_line_id`
            INNER JOIN `supplier_order` ON `supplier_order`.`id` = `line`.`supplier_order_id`
            WHERE `supplier_order`.`sale_triggered` = 1 AND `supplier_order`.`state` = :draft
                AND (`asked`.`order_id` = :orderId OR `line`.`product_sale_elements_id` IN (%s))',
            implode(',', [0, ...array_map(intval(...), $saleElementsIds)]),
        ));
        $statement->bindValue(':draft', SupplierOrderState::Draft->value);
        $statement->bindValue(':orderId', $orderId, \PDO::PARAM_INT);
        $statement->execute();

        return iterator_to_array(SupplierOrderQuery::create()
            ->filterById(array_map(intval(...), $statement->fetchAll(\PDO::FETCH_COLUMN)), Criteria::IN)
            ->orderById(Criteria::DESC)
            ->find(), false);
    }

    /**
     * The supplier orders whose lines a customer order asked for, in one query.
     *
     * @return list<SupplierOrder>
     */
    public function supplierOrdersAskedBy(int $orderId): array
    {
        return iterator_to_array(SupplierOrderQuery::create()
            ->useSupplierOrderLineQuery()
                ->useSupplierOrderLineOrderQuery()
                    ->filterByOrderId($orderId)
                ->endUse()
            ->endUse()
            ->distinct()
            ->orderById()
            ->find(), false);
    }

    /**
     * A customer order cancelled then paid again: the supplier is no longer to be told, unless
     * another customer order given up asked of the same supplier order.
     */
    public function clearCancelledAlertsOf(Order $order): void
    {
        foreach ($this->supplierOrdersAskedBy((int) $order->getId()) as $supplierOrder) {
            if (SupplierOrderAlert::SourceOrderCancelled === SupplierOrderAlert::fromStored($supplierOrder->getAlert()) && !$this->isAskedByAnOrderGivenUp((int) $supplierOrder->getId())) {
                $this->clearAlert((int) $supplierOrder->getId(), SupplierOrderAlert::SourceOrderCancelled);
            }
        }
    }

    private function isAskedByAnOrderGivenUp(int $supplierOrderId): bool
    {
        foreach (OrderQuery::create()
            ->useSupplierOrderLineOrderQuery()
                ->useSupplierOrderLineQuery()
                    ->filterBySupplierOrderId($supplierOrderId)
                ->endUse()
            ->endUse()
            ->distinct()
            ->find() as $order) {
            if ($order->isCancelled(false) || $order->isRefunded(false)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A paid order edited: the supplier orders already sent that it asked of are flagged while they
     * bring more of an article it sells less of than the shop would order now. The alert of a
     * customer order cancelled stays: it already calls the shop to tell the supplier.
     *
     * @param list<string> $lowered references of the sale elements sold less of, or no longer
     * @param list<string> $raised  references of those sold more of
     */
    public function reviewSentOrders(Order $order, array $lowered, array $raised): void
    {
        $references = array_values(array_unique([...$lowered, ...$raised]));

        if ([] === $references) {
            return;
        }

        foreach ($this->supplierOrdersAskedBy((int) $order->getId()) as $supplierOrder) {
            if (true !== SupplierOrderState::tryFrom((string) $supplierOrder->getState())?->isAwaitingGoods()
                || SupplierOrderAlert::SourceOrderCancelled === SupplierOrderAlert::fromStored($supplierOrder->getAlert())) {
                continue;
            }

            $loweredIds = [];
            $changed = false;

            foreach (SupplierOrderLineQuery::create()
                ->filterBySupplierOrderId((int) $supplierOrder->getId())
                ->filterByProductSaleElementsRef($references, Criteria::IN)
                ->filterByProductSaleElementsId(null, Criteria::ISNOTNULL)
                ->find() as $line) {
                $changed = true;

                if (\in_array($line->getProductSaleElementsRef(), $lowered, true)) {
                    $loweredIds[] = (int) $line->getProductSaleElementsId();
                }
            }

            if (!$changed) {
                continue;
            }

            if ([] !== array_intersect($loweredIds, $this->broughtInExcess((int) $supplierOrder->getId(), $loweredIds))) {
                $this->flag($supplierOrder, SupplierOrderAlert::SourceOrderReduced);

                continue;
            }

            $this->settleReducedAlert((int) $supplierOrder->getId());
        }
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
     * without it, the minimum and the pack of the supplier included: what a pack brings beyond the sales
     * is no excess, and neither is what the merchant added to stock it, a line of his or his part of one.
     *
     * @param list<int> $soldIds articles to look at whatever their out-of-stock mode is now
     *
     * @return list<int> sale element ids
     */
    private function broughtInExcess(int $supplierOrderId, array $soldIds = []): array
    {
        $statement = Propel::getConnection(SupplierOrderTableMap::DATABASE_NAME)->prepare(\sprintf(
            'SELECT `line`.`product_sale_elements_id`, %s, `line`.`received_quantity`, `line`.`merchant_quantity`, `pse`.`quantity`,
                `pse`.`quantity_decimals`, `link`.`minimum_quantity`, `link`.`pack_quantity`
            FROM `supplier_order_line` `line`
            INNER JOIN `supplier_order` ON `supplier_order`.`id` = `line`.`supplier_order_id`
            INNER JOIN `product_sale_elements` `pse` ON `pse`.`id` = `line`.`product_sale_elements_id`
            LEFT JOIN `product_sale_elements_supplier` `link` ON `link`.`product_sale_elements_id` = `pse`.`id`
                AND `link`.`supplier_id` = `supplier_order`.`supplier_id`
            WHERE `supplier_order`.`id` = %d AND (`pse`.`out_of_stock_policy` = %d OR `pse`.`id` IN (%s))',
            ExpectedQuantityReader::STILL_EXPECTED_SQL,
            $supplierOrderId,
            OutOfStockPolicy::OrderFromSupplier->value,
            implode(',', [0, ...array_map(intval(...), $soldIds)]),
        ));
        $statement->execute();
        $rows = $statement->fetchAll(\PDO::FETCH_NUM);
        $expected = $this->expected->forSaleElements(array_map(static fn (array $row): int => (int) $row[0], $rows));
        $excess = [];

        foreach ($rows as [$id, $brought, $received, $merchant, $stock, $decimals, $minimum, $pack]) {
            // Counted as if nothing of this order had come in: what was received is in the stock already.
            $needed = self::quantityToOrder((float) $stock - (float) $received, $expected[(int) $id]->ordered() - (float) $brought, (int) $decimals) + (float) $merchant;
            $ordered = $needed <= ExpectedQuantityReader::NOTHING ? 0.0 : SupplierOrderService::orderedQuantity(
                $needed,
                null === $minimum ? null : (float) $minimum,
                null === $pack ? null : (float) $pack,
            );

            if ((float) $brought > max(0.0, $ordered - (float) $received) + ExpectedQuantityReader::NOTHING) {
                $excess[] = (int) $id;
            }
        }

        return $excess;
    }

    /** An alert the event that settles it makes pointless is taken off. */
    public function clearAlert(int $supplierOrderId, SupplierOrderAlert ...$alerts): void
    {
        $supplierOrder = SupplierOrderQuery::create()->findPk($supplierOrderId);

        if (null !== $supplierOrder && \in_array(SupplierOrderAlert::fromStored($supplierOrder->getAlert()), $alerts, true)) {
            $supplierOrder->setAlert(null)->save();
        }
    }

    /**
     * A write the database gave up on (a deadlock, a lock waited for too long: the e-mail of a
     * draft of the same article was leaving) is rolled back as a whole, and decided again from
     * what the database holds then, up to three times in all.
     *
     * @template T
     *
     * @param \Closure(): T $write
     *
     * @return T
     */
    private static function retried(\Closure $write): mixed
    {
        for ($attempt = 1;; ++$attempt) {
            try {
                return $write();
            } catch (\Throwable $failure) {
                // Inside the transaction of a caller, the caller decides: only it can start again.
                if ($attempt >= self::ATTEMPTS || !self::isLockConflict($failure) || Propel::getWriteConnection(SupplierOrderTableMap::DATABASE_NAME)->inTransaction()) {
                    throw $failure;
                }
            }
        }
    }

    private static function isLockConflict(\Throwable $failure): bool
    {
        if (LockConflictDetector::isLockConflict($failure)) {
            return true;
        }

        for ($current = $failure; null !== $current; $current = $current->getPrevious()) {
            if ($current instanceof \PDOException && self::ER_LOCK_WAIT_TIMEOUT === (int) ($current->errorInfo[1] ?? 0)) {
                return true;
            }
        }

        return false;
    }

    private function flag(SupplierOrder $supplierOrder, SupplierOrderAlert $alert): void
    {
        $supplierOrder->setAlert($alert->value)->save();
    }

    /**
     * What one sale asks of the draft of one supplier, decided in the transaction that writes it:
     * the customer order and the stock rows locked, in the ascending id the payments lock them in.
     *
     * @param array<int, float> $sold what the order sold, by product sale element id
     *
     * @return array<int, float> what the sale asks, by product sale element id
     */
    private function askedUnderLock(int $orderId, array $sold, ConnectionInterface $connection): array
    {
        $ids = array_map(intval(...), array_keys($sold));
        sort($ids);

        $lockOrder = $connection->prepare('SELECT `id` FROM `order` WHERE `id` = :id FOR UPDATE');
        $lockOrder->bindValue(':id', $orderId, \PDO::PARAM_INT);
        $lockOrder->execute();

        $stocks = $this->lockStock($ids, $connection);
        $expected = $this->expected->forSaleElements($ids, $connection);
        $asked = $this->expected->askedOfSaleDrafts($orderId, $ids, $connection);
        $quantities = [];

        foreach ($stocks as $id => [$stock, $decimals]) {
            $quantities[$id] = self::askedBySale(
                self::quantityToOrder($stock, $expected[$id]->ordered(), $decimals),
                $sold[$id],
                $asked[$id]['own'],
                $asked[$id]['others'],
            );
        }

        return $quantities;
    }

    /**
     * What is still short of each sale element for one draft, once an order cancelled or edited down
     * gives back what it no longer sells: the stock and what is on order back to zero, less what the
     * sales still ask of their other drafts. What this order asked elsewhere counts only up to what
     * it still sells, and is not asked twice.
     *
     * @param list<int>         $saleElementsIds
     * @param array<int, float> $keptById        what the order still sells; empty once cancelled
     *
     * @return array<int, array{short: float, kept: float}> by product sale element id
     */
    private function shortUnderLock(int $supplierOrderId, int $orderId, array $saleElementsIds, array $keptById, ConnectionInterface $connection): array
    {
        $ids = array_values(array_unique(array_map(intval(...), $saleElementsIds)));
        sort($ids);

        $stocks = $this->lockStock($ids, $connection);
        $expected = $this->expected->forSaleElements($ids, $connection);
        $elsewhere = $this->expected->askedOfSaleDrafts($orderId, $ids, $connection, $supplierOrderId);
        $short = [];

        foreach ($stocks as $id => [$stock, $decimals]) {
            $kept = $keptById[$id] ?? 0.0;
            $keptElsewhere = min($kept, $elsewhere[$id]['own']);
            $short[$id] = [
                'short' => max(0.0, self::quantityToOrder($stock, $expected[$id]->ordered(), $decimals) - $elsewhere[$id]['others'] - $keptElsewhere),
                'kept' => $kept - $keptElsewhere,
            ];
        }

        return $short;
    }

    /**
     * @param list<int> $ids ascending
     *
     * @return array<int, array{0: float, 1: int}> the national stock and the decimals the article is sold with, by product sale element id
     */
    private function lockStock(array $ids, ConnectionInterface $connection): array
    {
        $lockStock = $connection->prepare('SELECT `id`, `quantity`, `quantity_decimals` FROM `product_sale_elements` WHERE `id` IN ('.implode(',', $ids).') ORDER BY `id` FOR UPDATE');
        $lockStock->execute();
        $stocks = [];

        foreach ($lockStock->fetchAll(\PDO::FETCH_NUM) as [$id, $stock, $decimals]) {
            $stocks[(int) $id] = [(float) $stock, (int) $decimals];
        }

        return $stocks;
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
