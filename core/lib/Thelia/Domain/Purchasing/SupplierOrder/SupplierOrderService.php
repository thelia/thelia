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
use Thelia\Domain\Catalog\Quantity\QuantityPolicy;
use Thelia\Domain\Catalog\Quantity\QuantityRefusedException;
use Thelia\Domain\Catalog\Quantity\QuantityScale;
use Thelia\Domain\Catalog\Quantity\SaleElementsDecimals;
use Thelia\Domain\Catalog\Quantity\UnreadableQuantityException;
use Thelia\Domain\Purchasing\Enum\SupplierOrderState;
use Thelia\Domain\Purchasing\Event\SupplierOrderCreatedEvent;
use Thelia\Domain\Purchasing\Event\SupplierOrderEvent;
use Thelia\Domain\Purchasing\Event\SupplierOrderLinesChangedEvent;
use Thelia\Domain\Purchasing\Event\SupplierOrderSentEvent;
use Thelia\Domain\Purchasing\Event\SupplierOrderStateChangedEvent;
use Thelia\Domain\Purchasing\Replenishment\ReplenishmentSettings;
use Thelia\Domain\Purchasing\Supplier\LeadTime;
use Thelia\Domain\Purchasing\Supplier\SupplierCalendar;
use Thelia\Domain\Purchasing\SupplierOrder\Exception\SupplierOrderRefusedException;
use Thelia\Domain\Sequence\GaplessSequenceGenerator;
use Thelia\Log\Tlog;
use Thelia\Model\AttributeCombinationQuery;
use Thelia\Model\Map\SupplierOrderTableMap;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Model\ProductSaleElementsSupplier;
use Thelia\Model\ProductSaleElementsSupplierQuery;
use Thelia\Model\Supplier;
use Thelia\Model\SupplierOrder;
use Thelia\Model\SupplierOrderLine;
use Thelia\Model\SupplierOrderLineOrder;
use Thelia\Model\SupplierOrderLineOrderQuery;
use Thelia\Model\SupplierOrderLineQuery;
use Thelia\Model\SupplierQuery;

/**
 * The only way a supplier order is written: created, filled, sent, confirmed, cancelled or
 * closed. Receptions go through SupplierOrderReceiver.
 *
 * Each write runs in a transaction, refreshes the restock date of the sale elements it touches,
 * and sends its events once committed.
 */
final readonly class SupplierOrderService
{
    /** The counter the sales of a supplier take in turn, followed by its id. */
    public const string SALE_DRAFT_SEQUENCE = 'supplier_sale_draft_';

    public function __construct(
        private SupplierOrderRefAllocator $refAllocator,
        private SupplierCalendar $calendar,
        private RestockDateUpdater $restockDateUpdater,
        private EventDispatcherInterface $dispatcher,
        private ReplenishmentSettings $settings = new ReplenishmentSettings(),
        private QuantityPolicy $quantityPolicy = new QuantityPolicy(),
        private GaplessSequenceGenerator $sequenceGenerator = new GaplessSequenceGenerator(),
    ) {
    }

    public function createDraft(int $supplierId): SupplierOrder
    {
        $supplier = SupplierQuery::create()->findPk($supplierId) ?? throw SupplierOrderRefusedException::supplierNotFound($supplierId);

        $order = $this->write(function (ConnectionInterface $connection) use ($supplier): array {
            $order = new SupplierOrder();
            $order
                ->setRef($this->refAllocator->allocate($connection))
                ->setSupplierId((int) $supplier->getId())
                ->setCurrencyId((int) $supplier->getCurrencyId())
                ->setState(SupplierOrderState::Draft->value)
                ->save($connection);

            return [$order, [], [new SupplierOrderCreatedEvent($order)]];
        });

        return $order;
    }

    /**
     * Adds a product sale element, or more of it when the order already has it. The reference
     * and the price of the supplier come from its link; the quantity is raised to the minimum it
     * takes, then rounded up to its pack. A sale element the supplier is not linked to is added
     * too, without a supplier reference nor a price.
     *
     * @param float|null $quantity null: the minimum, or one pack, or one unit
     * @param string     $locale   the language the line title is frozen in
     */
    public function addLine(int $supplierOrderId, int $productSaleElementsId, ?float $quantity, string $locale): SupplierOrderLine
    {
        if (null !== $quantity) {
            self::assertQuantity($quantity);
        }

        $saleElements = ProductSaleElementsQuery::create()->findPk($productSaleElementsId)
            ?? throw SupplierOrderRefusedException::saleElementNotFound($productSaleElementsId);
        self::assertNotBundle($saleElements);

        if (null !== $quantity) {
            $this->assertFits($quantity, (int) $saleElements->getQuantityDecimals());
        }

        return $this->write(function (ConnectionInterface $connection) use ($supplierOrderId, $saleElements, $quantity, $locale): array {
            $order = $this->lockOpenOrder($supplierOrderId, $connection);
            $line = self::putLine($order, $saleElements, $quantity, $locale, $connection);
            self::keepThePartOfTheMerchant($order, $line, $connection);
            $this->markChangedAfterSending($order, $connection);

            return [$line, [(int) $saleElements->getId()], [new SupplierOrderLinesChangedEvent($order)]];
        });
    }

    /**
     * What a paid customer order asks of one supplier, added to the draft the sales opened at this
     * supplier, or to a new one: one draft per supplier gathers the sales until it is sent. A draft
     * the merchant made by hand is left to him, and an order already sent never gets a new line.
     *
     * Decided in the transaction that writes, each sale of the supplier in its turn (two sales paid
     * at the same time never open two drafts) and under the lock of the draft, read again under its lock: the merchant
     * may have sent or cancelled it between two sales. The closure is given the connection and
     * answers what the sale asks of each product sale element, by id, under the locks it takes.
     * Each line keeps what each customer order asked of it; its quantity is what they ask together
     * on top of what the merchant added by hand, raised to the minimum of the supplier and rounded
     * up to its pack. Nothing is written when the sale asks for nothing.
     *
     * @param \Closure(ConnectionInterface): array<int, float> $askedUnderLock
     * @param string|null                                      $alert          what the merchant must look at
     */
    public function addSaleToDraft(int $supplierId, int $customerOrderId, \Closure $askedUnderLock, string $locale, ?string $alert = null): ?SupplierOrder
    {
        $supplier = SupplierQuery::create()->findPk($supplierId) ?? throw SupplierOrderRefusedException::supplierNotFound($supplierId);

        return $this->write(function (ConnectionInterface $connection) use ($supplier, $customerOrderId, $askedUnderLock, $locale, $alert): array {
            // Not the row of the supplier: moving an order to sent holds it, through the index of its
            // foreign key, for as long as the e-mail takes, and the sale would wait for the mail server.
            $this->sequenceGenerator->next(self::SALE_DRAFT_SEQUENCE.$supplier->getId(), $connection);

            $draft = $this->openSaleDraft((int) $supplier->getId(), $connection);
            $asked = array_filter($askedUnderLock($connection), static fn (float $quantity): bool => $quantity > ExpectedQuantityReader::NOTHING);

            if ([] === $asked) {
                return [null, [], []];
            }

            // Every line checked before anything is written.
            array_map(self::assertQuantity(...), $asked);
            $saleElements = ProductSaleElementsQuery::create()->filterById(array_keys($asked), Criteria::IN)->orderById()->find($connection);
            $events = [];

            if (null === $draft) {
                $draft = new SupplierOrder();
                $draft
                    ->setRef($this->refAllocator->allocate($connection))
                    ->setSupplierId((int) $supplier->getId())
                    ->setCurrencyId((int) $supplier->getCurrencyId())
                    ->setState(SupplierOrderState::Draft->value)
                    ->setSaleTriggered(1)
                    // Deprecated, kept for what reads the single customer order of 3.5: the first one to ask.
                    ->setOrderId($customerOrderId)
                    // At the second: MySQL rounds a fraction up, and a draft opened at 16:59:59.6
                    // would be stored at 17:00:00, after the hour it should leave at.
                    ->setCreatedAt(self::atTheSecond(new \DateTimeImmutable()))
                    ->setAlert($alert)
                    ->save($connection);
                $events[] = new SupplierOrderCreatedEvent($draft);
            } else {
                if (null !== $alert && null === $draft->getAlert()) {
                    $draft->setAlert($alert)->save($connection);
                }

                $events[] = new SupplierOrderLinesChangedEvent($draft);
            }

            foreach ($saleElements as $each) {
                $this->askOfLine($draft, $each, $customerOrderId, $asked[(int) $each->getId()], $locale, $connection);
            }

            // A draft dates no restock: refreshing it would wait for the orders of the same articles being e-mailed.
            return [$draft, [], $events];
        });
    }

    /**
     * What a customer order cancelled or edited down no longer asks, taken off a draft the sales
     * opened. Each line it asked for, and each line of a sale element it gave units back of, is
     * counted again: this order asks no more than it still sells, the sales together no more than
     * what is still short, this order giving way first, then the last of the others. The line holds
     * what they still ask on top of what the merchant added by hand; a line the merchant cut down is
     * never raised back. A line nobody asks for any more is removed, and a draft left empty is
     * cancelled. An order no longer a draft is given back as it is: the caller tells the merchant.
     *
     * The closure is given the connection and the product sale elements of the lines, and answers by
     * id, under the locks it takes, what is still short for this draft and what this order may still
     * ask of it. A line whose combination was deleted has no stock to read: only what this order no
     * longer sells is taken off it, by the ref the line kept.
     *
     * @param \Closure(ConnectionInterface, list<int>): array<int, array{short: float, kept: float}> $shortUnderLock
     * @param list<int>                                                                              $givenBack      the sale elements the order gave units back of
     * @param array<string, float>                                                                   $keptByRef      what the order still sells, by ref; empty once cancelled
     */
    public function withdrawSaleFromDraft(int $supplierOrderId, int $customerOrderId, \Closure $shortUnderLock, array $givenBack = [], array $keptByRef = []): SupplierOrder
    {
        return $this->write(function (ConnectionInterface $connection) use ($supplierOrderId, $customerOrderId, $shortUnderLock, $givenBack, $keptByRef): array {
            $order = $this->lockOrder($supplierOrderId, $connection);

            if (SupplierOrderState::Draft !== SupplierOrderState::from((string) $order->getState())) {
                return [$order, [], []];
            }

            $lines = $this->linesOf($order, $connection);

            // What this order and the other sales asked of each line, read under lock: no plain
            // read before the closure locks the stock, whose snapshot would hide what was received.
            /** @var array<int, SupplierOrderLineOrder> $own */
            $own = [];
            /** @var array<int, list<SupplierOrderLineOrder>> $others */
            $others = [];

            foreach (SupplierOrderLineOrderQuery::create()->filterBySupplierOrderLineId(array_keys($lines), Criteria::IN)->orderById()->lockForUpdate()->find($connection) as $asked) {
                if ((int) $asked->getOrderId() === $customerOrderId) {
                    $own[(int) $asked->getSupplierOrderLineId()] = $asked;
                } else {
                    $others[(int) $asked->getSupplierOrderLineId()][] = $asked;
                }
            }

            $counted = array_filter($lines, static fn (SupplierOrderLine $line, int $lineId): bool => isset($own[$lineId])
                || (isset($others[$lineId]) && \in_array((int) $line->getProductSaleElementsId(), $givenBack, true)), \ARRAY_FILTER_USE_BOTH);

            if ([] === $counted) {
                return [$order, [], []];
            }

            $saleElementsIds = self::saleElementsOf($counted);
            $short = [] === $saleElementsIds ? [] : $shortUnderLock($connection, $saleElementsIds);
            $ownLeft = [];
            $othersLeft = [];
            $quantities = [];
            $changed = false;

            foreach ($counted as $lineId => $line) {
                $saleElementsId = $line->getProductSaleElementsId();
                $askedByOrder = isset($own[$lineId]) ? (float) $own[$lineId]->getQuantity() : 0.0;
                $askedByOthers = self::sumOf($others[$lineId] ?? []);
                $kept = min($askedByOrder, null === $saleElementsId ? $keptByRef[(string) $line->getProductSaleElementsRef()] ?? 0.0 : $short[(int) $saleElementsId]['kept'] ?? 0.0);
                $stillShort = null === $saleElementsId ? $kept + $askedByOthers : $short[(int) $saleElementsId]['short'] ?? 0.0;

                $othersLeft[$lineId] = min($askedByOthers, $stillShort);
                $ownLeft[$lineId] = max(0.0, round(min($kept, $stillShort - $othersLeft[$lineId]), QuantityScale::MAXIMUM_DECIMALS));
                $quantities[$lineId] = min((float) $line->getQuantity(), self::quantityOfLine(
                    (float) $line->getMerchantQuantity() + $ownLeft[$lineId] + $othersLeft[$lineId],
                    null === $saleElementsId ? null : self::linkOf($order, (int) $saleElementsId, $connection),
                ));
                $changed = $changed || isset($own[$lineId]) && $ownLeft[$lineId] < $askedByOrder - ExpectedQuantityReader::NOTHING
                    || $othersLeft[$lineId] < $askedByOthers - ExpectedQuantityReader::NOTHING;
            }

            if (!$changed) {
                return [$order, [], []];
            }

            // Nothing left to ask on the whole draft: it is cancelled as it was, its lines kept for the record.
            if ([] === array_filter($quantities, static fn (float $quantity): bool => $quantity > ExpectedQuantityReader::NOTHING) && \count($counted) === \count($lines)) {
                $event = $this->moveTo($order, SupplierOrderState::Cancelled);
                $order->save($connection);

                return [$order, [], [$event]];
            }

            foreach ($counted as $lineId => $line) {
                if ($quantities[$lineId] <= ExpectedQuantityReader::NOTHING) {
                    $line->delete($connection);

                    continue;
                }

                self::capAsked(isset($own[$lineId]) ? [$own[$lineId]] : [], $ownLeft[$lineId], $connection);
                self::capAsked($others[$lineId] ?? [], $othersLeft[$lineId], $connection);
                $line->setQuantity($quantities[$lineId])->save($connection);
            }

            return [$order, [], [new SupplierOrderLinesChangedEvent($order)]];
        });
    }

    /**
     * What a line holds for what the merchant and the sales ask of it together: nothing for
     * nothing, else at least the minimum of the supplier, rounded up to its pack.
     */
    private static function quantityOfLine(float $asked, ?ProductSaleElementsSupplier $link): float
    {
        if ($asked <= ExpectedQuantityReader::NOTHING) {
            return 0.0;
        }

        return self::orderedQuantity(
            round($asked, QuantityScale::MAXIMUM_DECIMALS),
            null !== $link?->getMinimumQuantity() ? (float) $link->getMinimumQuantity() : null,
            null !== $link?->getPackQuantity() ? (float) $link->getPackQuantity() : null,
        );
    }

    /**
     * The merchant set the quantity of a line on a draft of the sales: what it holds above what the
     * sales ask is his, and stays when they ask less. A line he left at what they ask, or cut down
     * below it, holds nothing of his.
     */
    private static function keepThePartOfTheMerchant(SupplierOrder $order, SupplierOrderLine $line, ConnectionInterface $connection): void
    {
        if (1 !== (int) $order->getSaleTriggered() || SupplierOrderState::Draft->value !== $order->getState()) {
            return;
        }

        $asked = self::askedTogether($line, $connection);
        $quantity = (float) $line->getQuantity();
        $link = null === $line->getProductSaleElementsId() ? null : self::linkOf($order, (int) $line->getProductSaleElementsId(), $connection);
        $line
            ->setMerchantQuantity($quantity > self::quantityOfLine($asked, $link) + ExpectedQuantityReader::NOTHING ? round($quantity - $asked, QuantityScale::MAXIMUM_DECIMALS) : 0.0)
            ->save($connection);
    }

    /** What the sales ask of a line together, by a locking read: what was last committed. */
    private static function askedTogether(SupplierOrderLine $line, ConnectionInterface $connection): float
    {
        $statement = $connection->prepare('SELECT `quantity` FROM `supplier_order_line_order` WHERE `supplier_order_line_id` = :lineId FOR UPDATE');
        $statement->bindValue(':lineId', (int) $line->getId(), \PDO::PARAM_INT);
        $statement->execute();

        return (float) array_sum(array_map(floatval(...), $statement->fetchAll(\PDO::FETCH_COLUMN)));
    }

    /** @param list<SupplierOrderLineOrder> $asked */
    private static function sumOf(array $asked): float
    {
        return (float) array_sum(array_map(static fn (SupplierOrderLineOrder $each): float => (float) $each->getQuantity(), $asked));
    }

    /**
     * The orders of a line never ask more than what is still short: what the stock got back
     * meanwhile is taken off the last of them first, an order left asking nothing let go.
     *
     * @param list<SupplierOrderLineOrder> $asked in the order they asked
     */
    private static function capAsked(array $asked, float $cap, ConnectionInterface $connection): void
    {
        $excess = round(self::sumOf($asked) - $cap, QuantityScale::MAXIMUM_DECIMALS);

        foreach (array_reverse($asked) as $each) {
            if ($excess <= ExpectedQuantityReader::NOTHING) {
                return;
            }

            $taken = min($excess, (float) $each->getQuantity());
            $excess = round($excess - $taken, QuantityScale::MAXIMUM_DECIMALS);
            $left = round((float) $each->getQuantity() - $taken, QuantityScale::MAXIMUM_DECIMALS);

            if ($left <= ExpectedQuantityReader::NOTHING) {
                $each->delete($connection);

                continue;
            }

            $each->setQuantity($left)->save($connection);
        }
    }

    /**
     * The draft the sales opened at a supplier and that is still a draft, held under its lock;
     * null when there is none. A locking read, so that what it finds is what was last committed:
     * a draft sent or cancelled while the sale waited is not found. A draft another transaction
     * holds (being sent, its lines changed by the merchant, a sale withdrawn) is passed over: the
     * sale opens the next draft rather than wait for an e-mail to leave.
     */
    private function openSaleDraft(int $supplierId, ConnectionInterface $connection): ?SupplierOrder
    {
        $statement = $connection->prepare(\sprintf(
            'SELECT `id` FROM `%s` WHERE `supplier_id` = :supplierId AND `sale_triggered` = 1 AND `state` = :draft ORDER BY `id` LIMIT 1 FOR UPDATE SKIP LOCKED',
            SupplierOrderTableMap::TABLE_NAME,
        ));
        $statement->bindValue(':supplierId', $supplierId, \PDO::PARAM_INT);
        $statement->bindValue(':draft', SupplierOrderState::Draft->value);
        $statement->execute();
        $candidate = $statement->fetchColumn();

        if (!is_numeric($candidate)) {
            return null;
        }

        $draft = $this->lockOrder((int) $candidate, $connection);

        return SupplierOrderState::Draft === SupplierOrderState::from((string) $draft->getState()) ? $draft : null;
    }

    /**
     * What one customer order asks of the line of a sale element on a draft the sales opened: the
     * line is added or raised to what the sales ask together on top of the part of the merchant,
     * after the minimum and the pack of the supplier, and never lowered.
     */
    private function askOfLine(SupplierOrder $draft, ProductSaleElements $saleElements, int $customerOrderId, float $quantity, string $locale, ConnectionInterface $connection): void
    {
        $line = SupplierOrderLineQuery::create()
            ->filterBySupplierOrderId((int) $draft->getId())
            ->filterByProductSaleElementsId((int) $saleElements->getId())
            ->findOne($connection);

        if (null === $line) {
            $line = self::putLine($draft, $saleElements, $quantity, $locale, $connection);
        }

        $asked = SupplierOrderLineOrderQuery::create()
            ->filterBySupplierOrderLineId((int) $line->getId())
            ->filterByOrderId($customerOrderId)
            ->findOneOrCreate($connection);
        $asked->setQuantity((float) $asked->getQuantity() + $quantity)->save($connection);

        $quantityOfLine = self::quantityOfLine(
            (float) $line->getMerchantQuantity() + self::askedTogether($line, $connection),
            self::linkOf($draft, (int) $saleElements->getId(), $connection),
        );

        if ($quantityOfLine > (float) $line->getQuantity() + ExpectedQuantityReader::NOTHING) {
            $line->setQuantity($quantityOfLine)->save($connection);
        }
    }

    /**
     * Several drafts and their lines written at once, in one transaction: all of them or none.
     * Every supplier, sale element and quantity is checked before anything is written; the events
     * are sent once the whole lot is committed. A supplier left with nothing to order gets no draft.
     *
     * @param array<int, array<int, float>> $quantitiesBySupplier what to order, by supplier id then product sale element id
     * @param string                        $locale               the language the line titles are frozen in
     *
     * @return list<SupplierOrder> the drafts, in the order of the suppliers given
     */
    public function createDrafts(array $quantitiesBySupplier, string $locale): array
    {
        $quantitiesBySupplier = array_filter(array_map(
            static fn (array $quantities): array => array_filter($quantities, static fn (float $quantity): bool => $quantity > 0),
            $quantitiesBySupplier,
        ));

        if ([] === $quantitiesBySupplier) {
            return [];
        }

        $suppliers = [];

        foreach (SupplierQuery::create()->findPks(array_keys($quantitiesBySupplier)) as $supplier) {
            $suppliers[(int) $supplier->getId()] = $supplier;
        }

        $saleElementIds = [];

        foreach ($quantitiesBySupplier as $supplierId => $quantities) {
            isset($suppliers[$supplierId]) || throw SupplierOrderRefusedException::supplierNotFound($supplierId);
            array_map(self::assertQuantity(...), $quantities);
            $saleElementIds += array_fill_keys(array_keys($quantities), true);
        }

        $saleElements = [];

        foreach (ProductSaleElementsQuery::create()->filterById(array_keys($saleElementIds), Criteria::IN)->joinWithProduct()->find() as $each) {
            self::assertNotBundle($each);
            $saleElements[(int) $each->getId()] = $each;
        }

        foreach (array_keys($saleElementIds) as $id) {
            isset($saleElements[$id]) || throw SupplierOrderRefusedException::saleElementNotFound($id);
        }

        foreach ($quantitiesBySupplier as $quantities) {
            foreach ($quantities as $id => $quantity) {
                try {
                    $this->quantityPolicy->assertLineFits($quantity, (int) $saleElements[$id]->getQuantityDecimals());
                } catch (QuantityRefusedException|UnreadableQuantityException $refusal) {
                    throw SupplierOrderRefusedException::quantityDoesNotFit($refusal, (string) $saleElements[$id]->getRef());
                }
            }
        }

        return $this->write(function (ConnectionInterface $connection) use ($quantitiesBySupplier, $suppliers, $saleElements, $locale): array {
            $drafts = [];
            $events = [];
            // The articles before the reference numbers, as an order at a sale takes them: the other way
            // round, the two wait for each other and one of them is lost.
            self::lockSaleElements(array_keys($saleElements), $connection);

            foreach ($quantitiesBySupplier as $supplierId => $quantities) {
                $order = new SupplierOrder();
                $order
                    ->setRef($this->refAllocator->allocate($connection))
                    ->setSupplierId($supplierId)
                    ->setCurrencyId((int) $suppliers[$supplierId]->getCurrencyId())
                    ->setState(SupplierOrderState::Draft->value)
                    ->save($connection);

                foreach ($quantities as $id => $quantity) {
                    self::putLine($order, $saleElements[$id], $quantity, $locale, $connection);
                }

                $drafts[] = $order;
                $events[] = new SupplierOrderCreatedEvent($order);
            }

            return [$drafts, [], $events];
        });
    }

    /**
     * In the ascending id the sales lock them in.
     *
     * @param list<int> $productSaleElementsIds
     */
    private static function lockSaleElements(array $productSaleElementsIds, ConnectionInterface $connection): void
    {
        $ids = array_map(intval(...), $productSaleElementsIds);
        sort($ids);
        $connection->prepare('SELECT `id` FROM `product_sale_elements` WHERE `id` IN ('.implode(',', $ids).') ORDER BY `id` FOR UPDATE')->execute();
    }

    /**
     * The line of a sale element on an order, added or raised: the reference and the price of
     * the supplier from its link, the quantity raised to its minimum, then rounded up to its pack.
     */
    private static function putLine(SupplierOrder $order, ProductSaleElements $saleElements, ?float $quantity, string $locale, ConnectionInterface $connection): SupplierOrderLine
    {
        $link = self::linkOf($order, (int) $saleElements->getId(), $connection);

        $minimum = null !== $link?->getMinimumQuantity() ? (float) $link->getMinimumQuantity() : null;
        $pack = null !== $link?->getPackQuantity() ? (float) $link->getPackQuantity() : null;

        $line = SupplierOrderLineQuery::create()
            ->filterBySupplierOrderId($order->getId())
            ->filterByProductSaleElementsId($saleElements->getId())
            ->findOne($connection);

        if (null !== $line) {
            // The same article scanned or searched again: more of it, by the same rule.
            $added = $quantity ?? $pack ?? 1.0;
            $line->setQuantity(self::orderedQuantity((float) $line->getQuantity() + $added, $minimum, $pack));

            // As when the line is changed: the supplier did not confirm the new quantity.
            $line->setConfirmedQuantity(null)->setConfirmedOn(null);
        } else {
            $supplier = $order->getSupplier();
            $samePriceCurrency = null !== $supplier && (int) $supplier->getCurrencyId() === (int) $order->getCurrencyId();

            $line = new SupplierOrderLine();
            $line
                ->setSupplierOrderId((int) $order->getId())
                ->setProductSaleElementsId((int) $saleElements->getId())
                ->setProductSaleElementsRef((string) $saleElements->getRef())
                ->setSupplierRef($link?->getSupplierRef())
                ->setTitle(mb_substr(self::titleOf($saleElements, $locale, $connection), 0, 255))
                ->setUnitPrice($samePriceCurrency && null !== $link?->getPrice() ? self::decimal((string) $link->getPrice()) : null)
                ->setQuantity(self::orderedQuantity($quantity ?? $minimum ?? $pack ?? 1.0, $minimum, $pack))
                ->setPosition(self::nextPosition((int) $order->getId(), $connection));
        }

        $line->save($connection);

        return $line;
    }

    /**
     * A new quantity is raised to the minimum of the supplier and rounded up to its pack, as when the
     * line is added: the line holds the quantity actually ordered.
     *
     * @param string|null $unitPrice excluding taxes, in the currency of the order; null: unknown
     */
    public function updateLine(int $lineId, float $quantity, ?string $unitPrice): SupplierOrderLine
    {
        self::assertQuantity($quantity);

        if (null !== $unitPrice && (!is_numeric($unitPrice) || (float) $unitPrice < 0)) {
            throw SupplierOrderRefusedException::invalidPrice($unitPrice);
        }

        $orderId = self::orderIdOf($lineId);

        return $this->write(function (ConnectionInterface $connection) use ($orderId, $lineId, $quantity, $unitPrice): array {
            $order = $this->lockOpenOrder($orderId, $connection);
            $line = SupplierOrderLock::line($lineId, $connection) ?? throw SupplierOrderRefusedException::lineNotFound($lineId);

            $decimals = SaleElementsDecimals::of(self::saleElementsOf([$line]), $connection);
            $this->assertFits($quantity, $decimals[(int) $line->getProductSaleElementsId()] ?? QuantityScale::MAXIMUM_DECIMALS, (float) $line->getQuantity(), (float) $line->getReceivedQuantity());

            $changed = false;

            // The quantity it has already is left alone, whatever the supplier or a reception made of it since.
            if (abs($quantity - (float) $line->getQuantity()) > ExpectedQuantityReader::NOTHING) {
                // As when it is added: at least the minimum of the supplier, then a whole number of packs.
                $quantity = self::quantityOfLine($quantity, self::linkOf($order, (int) $line->getProductSaleElementsId(), $connection));

                if ($quantity < (float) $line->getReceivedQuantity() - ExpectedQuantityReader::NOTHING) {
                    throw SupplierOrderRefusedException::lineReceived($lineId);
                }

                $changed = abs($quantity - (float) $line->getQuantity()) > ExpectedQuantityReader::NOTHING;

                // The supplier did not confirm the new quantity: what it confirmed for the old one goes.
                if ($changed) {
                    $line->setConfirmedQuantity(null)->setConfirmedOn(null);
                }

                $line->setQuantity($quantity);
            }

            $line
                ->setUnitPrice(null === $unitPrice ? null : self::decimal($unitPrice))
                ->save($connection);

            if ($changed) {
                self::keepThePartOfTheMerchant($order, $line, $connection);
            }

            $this->markChangedAfterSending($order, $connection);

            return [$line, self::saleElementsOf([$line]), [new SupplierOrderLinesChangedEvent($order), ...$this->settleAfterLineChange($order, $connection)]];
        });
    }

    public function removeLine(int $lineId): void
    {
        $orderId = self::orderIdOf($lineId);

        $this->write(function (ConnectionInterface $connection) use ($orderId, $lineId): array {
            $order = $this->lockOpenOrder($orderId, $connection);
            $line = SupplierOrderLock::line($lineId, $connection) ?? throw SupplierOrderRefusedException::lineNotFound($lineId);

            if ((float) $line->getReceivedQuantity() > ExpectedQuantityReader::NOTHING) {
                throw SupplierOrderRefusedException::lineReceived($lineId);
            }

            $touched = self::saleElementsOf([$line]);
            $line->delete($connection);
            $this->markChangedAfterSending($order, $connection);

            return [null, $touched, [new SupplierOrderLinesChangedEvent($order), ...$this->settleAfterLineChange($order, $connection)]];
        });
    }

    /**
     * A line cut down or taken off an order already partly received may leave nothing more to wait
     * for: the order moves to received, as a reception or a confirmation would move it.
     *
     * @return list<SupplierOrderEvent>
     */
    private function settleAfterLineChange(SupplierOrder $order, ConnectionInterface $connection): array
    {
        $state = SupplierOrderState::from((string) $order->getState());

        if (SupplierOrderState::PartiallyReceived !== $state) {
            return [];
        }

        $progress = ReceptionProgress::stateOf($this->linesOf($order, $connection));

        if ($progress === $state || SupplierOrderState::Sent === $progress) {
            return [];
        }

        $event = $this->moveTo($order, $progress);
        $order->save($connection);

        return [$event];
    }

    /**
     * The order left the shop: by e-mail (SupplierOrderSender) or another way. Each line gets the
     * date it should arrive, its lead time counted from the sending, closures of the supplier
     * skipped (with no lead time on the link nor on the supplier, the default lead time of the
     * shop), or the date entered on the draft; the order expects the latest. Sending an order again
     * after a change keeps the dates already given and clears the call to send it again.
     *
     * @param bool                                 $emailed whether it left by e-mail, from SupplierOrderSender
     * @param string|null                          $message the message that went with it, kept on the order
     * @param (\Closure(SupplierOrder): void)|null $deliver sends the order, held and dated as the supplier
     *                                                      will read it; what it throws leaves the order as it was
     */
    public function markSent(int $id, \DateTimeImmutable $sentAt, bool $emailed = false, ?string $message = null, ?\Closure $deliver = null): SupplierOrder
    {
        return $this->write(function (ConnectionInterface $connection) use ($id, $sentAt, $emailed, $message): array {
            $order = $this->lockOrder($id, $connection);
            $state = SupplierOrderState::from((string) $order->getState());
            $events = [];

            if (!$state->isOpen()) {
                throw SupplierOrderRefusedException::notEditable($state);
            }

            // Read under the lock: a second click, or a second admin, finds the order already sent.
            if ($emailed && SupplierOrderState::Draft !== $state && 1 !== (int) $order->getResendNeeded()) {
                throw SupplierOrderRefusedException::alreadySent($id);
            }

            $lines = $this->linesOf($order, $connection);

            if ([] === $lines) {
                throw SupplierOrderRefusedException::emptyOrder($id);
            }

            if (SupplierOrderState::Draft === $state) {
                $events[] = $this->moveTo($order, SupplierOrderState::Sent);
                $order->setSentAt($sentAt);

                /** @var \DateTimeInterface|null $entered */
                $entered = $order->getExpectedOn();

                // The day entered on the draft is the one the shop agreed with the supplier.
                foreach (null === $entered ? [] : $lines as $line) {
                    $line->setExpectedOn($entered)->save($connection);
                }
            }

            $this->dateLines($order, $lines, $sentAt, $connection);

            if ($emailed) {
                $order->setMessage($message);
            }

            $order->setResendNeeded(0)->save($connection);
            $events[] = new SupplierOrderSentEvent($order, $emailed);

            return [$order, self::saleElementsOf($lines), $events];
        }, $deliver);
    }

    /**
     * Notes the acknowledgement of the supplier. What it confirms replaces what was ordered and
     * expected; an order nobody confirms behaves as before.
     */
    public function confirm(int $id, SupplierAcknowledgement $acknowledgement): SupplierOrder
    {
        return $this->write(function (ConnectionInterface $connection) use ($id, $acknowledgement): array {
            $order = $this->lockOrder($id, $connection);
            $state = SupplierOrderState::from((string) $order->getState());

            if (!$state->isAwaitingGoods()) {
                throw SupplierOrderRefusedException::notEditable($state);
            }

            $lines = $this->linesOf($order, $connection);
            $decimals = SaleElementsDecimals::of(self::saleElementsOf(array_intersect_key($lines, $acknowledgement->lines)), $connection);
            $events = [] === $acknowledgement->lines ? [] : [new SupplierOrderLinesChangedEvent($order)];

            foreach ($acknowledgement->lines as $lineId => $confirmed) {
                $line = $lines[(int) $lineId] ?? throw SupplierOrderRefusedException::lineNotFound((int) $lineId);

                if (\array_key_exists('quantity', $confirmed)) {
                    if (null !== $confirmed['quantity']) {
                        // A confirmed quantity of zero is a line the supplier will not deliver.
                        if (!is_finite($confirmed['quantity']) || $confirmed['quantity'] < 0) {
                            throw SupplierOrderRefusedException::invalidQuantity($confirmed['quantity']);
                        }

                        $this->assertFits(
                            $confirmed['quantity'],
                            $decimals[(int) $line->getProductSaleElementsId()] ?? QuantityScale::MAXIMUM_DECIMALS,
                            (float) $line->getQuantity(),
                            (float) $line->getConfirmedQuantity(),
                            (float) $line->getReceivedQuantity(),
                        );
                    }

                    $line->setConfirmedQuantity($confirmed['quantity']);
                }

                if (\array_key_exists('date', $confirmed)) {
                    $line->setConfirmedOn($confirmed['date']);
                }

                $line->save($connection);
            }

            // The dates the supplier confirmed move the date the order is expected.
            self::expectTheLatest($order, $lines);

            if (!$acknowledgement->keepsDate) {
                $order->setAcknowledgedOn($acknowledgement->date);
            }

            if (!$acknowledgement->keepsRef) {
                $order->setAcknowledgementRef(null === $acknowledgement->ref || '' === trim($acknowledgement->ref) ? null : mb_substr(trim($acknowledgement->ref), 0, 255));
            }

            // A confirmed quantity at or under what was received ends the waiting.
            $progress = ReceptionProgress::stateOf($lines);

            if ($progress !== $state && SupplierOrderState::Sent !== $progress) {
                $events[] = $this->moveTo($order, $progress);
            }

            $order->save($connection);

            return [$order, self::saleElementsOf($lines), $events];
        });
    }

    /**
     * The day the shop expects the order. On a draft, it dates the lines when the order is sent. Once
     * sent, a new day moves the lines the supplier gave no date for, and their restock date with them.
     */
    public function setExpectedOn(int $id, \DateTimeImmutable $date): SupplierOrder
    {
        return $this->write(function (ConnectionInterface $connection) use ($id, $date): array {
            $order = $this->lockOrder($id, $connection);
            $state = SupplierOrderState::from((string) $order->getState());

            if (!$state->isOpen()) {
                throw SupplierOrderRefusedException::notEditable($state);
            }

            /** @var \DateTimeInterface|null $current */
            $current = $order->getExpectedOn();
            $moved = [];

            // The same day saved again says nothing of the lines expected before it.
            if ($state->isAwaitingGoods() && $current?->format('Y-m-d') !== $date->format('Y-m-d')) {
                $moved = array_filter($this->linesOf($order, $connection), static fn (SupplierOrderLine $line): bool => null === $line->getConfirmedOn());

                foreach ($moved as $line) {
                    $line->setExpectedOn($date)->save($connection);
                }
            }

            $order->setExpectedOn($date)->save($connection);

            return [$order, self::saleElementsOf($moved), []];
        });
    }

    /**
     * Whether the expected dates of this order set the restock date of its sale elements.
     */
    public function setUpdatesRestockDate(int $id, bool $updates): SupplierOrder
    {
        return $this->write(function (ConnectionInterface $connection) use ($id, $updates): array {
            $order = $this->lockOrder($id, $connection);
            $order->setUpdatesRestockDate($updates ? 1 : 0)->save($connection);

            return [$order, self::saleElementsOf($this->linesOf($order, $connection)), []];
        });
    }

    /** A draft, or a sent order nothing was received of, is given up. */
    public function cancel(int $id): SupplierOrder
    {
        return $this->transition($id, SupplierOrderState::Cancelled);
    }

    /** A partially received order is closed: what was not received is given up. */
    public function close(int $id): SupplierOrder
    {
        return $this->transition($id, SupplierOrderState::Closed);
    }

    /**
     * What is added: at least the minimum, rounded up to a whole number of packs.
     */
    public static function orderedQuantity(float $quantity, ?float $minimum, ?float $pack): float
    {
        if (null !== $minimum && $minimum > 0 && $quantity < $minimum) {
            $quantity = $minimum;
        }

        if (null !== $pack && $pack > 0) {
            // A quantity that is already a multiple, up to the noise of a float, stays as it is.
            $quantity = ceil(round($quantity / $pack, 6)) * $pack;
        }

        return $quantity;
    }

    private static function linkOf(SupplierOrder $order, int $productSaleElementsId, ConnectionInterface $connection): ?ProductSaleElementsSupplier
    {
        return ProductSaleElementsSupplierQuery::create()
            ->filterBySupplierId($order->getSupplierId())
            ->filterByProductSaleElementsId($productSaleElementsId)
            ->findOne($connection);
    }

    private function transition(int $id, SupplierOrderState $to): SupplierOrder
    {
        return $this->write(function (ConnectionInterface $connection) use ($id, $to): array {
            $order = $this->lockOrder($id, $connection);
            // A sent order that started to arrive cannot be cancelled any more: canMoveTo() says
            // so, and it is closed instead.
            $events = [$this->moveTo($order, $to)];
            $order->save($connection);

            return [$order, self::saleElementsOf($this->linesOf($order, $connection)), $events];
        });
    }

    /**
     * @param array<int, SupplierOrderLine> $lines
     */
    private function dateLines(SupplierOrder $order, array $lines, \DateTimeImmutable $sentAt, ConnectionInterface $connection): void
    {
        /** @var Supplier|null $supplier */
        $supplier = $order->getSupplier($connection);
        $undated = array_filter($lines, static fn (SupplierOrderLine $line): bool => null === $line->getExpectedOn());

        if ([] !== $undated && null !== $supplier) {
            $links = [];

            foreach (ProductSaleElementsSupplierQuery::create()
                ->filterBySupplierId($supplier->getId())
                ->filterByProductSaleElementsId(array_values(array_filter(array_map(static fn (SupplierOrderLine $line): ?int => $line->getProductSaleElementsId(), $undated))), Criteria::IN)
                ->find($connection) as $link) {
                $links[(int) $link->getProductSaleElementsId()] = $link;
            }

            $leadTimes = [];
            $defaultLeadTimeDays = $this->settings->defaultLeadTimeDays();

            foreach ($undated as $lineId => $line) {
                $leadTimes[$lineId] = LeadTime::resolve(
                    ($links[(int) $line->getProductSaleElementsId()] ?? null)?->getLeadTimeDays(),
                    $supplier->getLeadTimeDays(),
                    $defaultLeadTimeDays,
                );
            }

            $departure = $sentAt->setTime(0, 0);

            foreach ($this->calendar->arrivalDates((int) $supplier->getId(), $departure, $leadTimes) as $lineId => $date) {
                $lines[$lineId]->setExpectedOn($date)->save($connection);
            }
        }

        self::expectTheLatest($order, $lines);
    }

    /**
     * The order expects its latest line: the date the supplier confirmed, or the computed one.
     *
     * @param array<int, SupplierOrderLine> $lines
     */
    private static function expectTheLatest(SupplierOrder $order, array $lines): void
    {
        $latest = null;

        foreach ($lines as $line) {
            /** @var \DateTimeInterface|null $date */
            $date = $line->getConfirmedOn() ?? $line->getExpectedOn();

            if (null !== $date && (null === $latest || $date > $latest)) {
                $latest = \DateTimeImmutable::createFromInterface($date);
            }
        }

        if (null !== $latest) {
            $order->setExpectedOn($latest);
        }
    }

    /** A sent order changed: the shop is offered to send it again. */
    private function markChangedAfterSending(SupplierOrder $order, ConnectionInterface $connection): void
    {
        if (SupplierOrderState::Draft->value !== $order->getState()) {
            $order->setResendNeeded(1)->save($connection);
        }
    }

    private function moveTo(SupplierOrder $order, SupplierOrderState $to): SupplierOrderStateChangedEvent
    {
        $from = SupplierOrderState::from((string) $order->getState());

        if (!$from->canMoveTo($to)) {
            throw SupplierOrderRefusedException::transitionRefused($from, $to);
        }

        $order->setState($to->value);

        return new SupplierOrderStateChangedEvent($order, $from, $to);
    }

    /**
     * Read before the transaction: its first plain read fixes what it sees of the database, and
     * that one must come once the order is held.
     */
    private static function orderIdOf(int $lineId): int
    {
        $line = SupplierOrderLineQuery::create()->findPk($lineId, Propel::getWriteConnection(SupplierOrderTableMap::DATABASE_NAME));

        return (int) ($line ?? throw SupplierOrderRefusedException::lineNotFound($lineId))->getSupplierOrderId();
    }

    private function lockOrder(int $id, ConnectionInterface $connection): SupplierOrder
    {
        return SupplierOrderLock::order($id, $connection);
    }

    private function lockOpenOrder(int $id, ConnectionInterface $connection): SupplierOrder
    {
        $order = $this->lockOrder($id, $connection);
        $state = SupplierOrderState::from((string) $order->getState());

        if (!$state->isOpen()) {
            throw SupplierOrderRefusedException::notEditable($state);
        }

        return $order;
    }

    /**
     * @return array<int, SupplierOrderLine> by id, in their order
     */
    private function linesOf(SupplierOrder $order, ConnectionInterface $connection): array
    {
        return SupplierOrderLock::lines((int) $order->getId(), $connection);
    }

    /**
     * Runs a write in a transaction, refreshes the restock dates it touched, hands the result to
     * what must succeed for the write to stand, then sends its events once committed. The restock
     * dates of a write that is delivered are refreshed once it is.
     *
     * @template T
     *
     * @param callable(ConnectionInterface): array{0: T, 1: list<int>, 2: list<SupplierOrderEvent>} $write
     * @param (\Closure(T): void)|null                                                              $beforeCommit
     *
     * @return T
     */
    private function write(callable $write, ?\Closure $beforeCommit = null): mixed
    {
        $connection = Propel::getWriteConnection(SupplierOrderTableMap::DATABASE_NAME);
        $connection->beginTransaction();

        try {
            [$result, $touchedSaleElements, $events] = $write($connection);

            if (null === $beforeCommit) {
                $this->restockDateUpdater->refresh($touchedSaleElements, $connection);
            } else {
                $beforeCommit($result);
            }

            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();

            throw $exception;
        }

        // Refreshing holds the stock rows: the sales would wait for them as long as an e-mail takes.
        // Once it left, nothing may take the order back, so the dates are refreshed after the commit.
        if (null !== $beforeCommit) {
            try {
                $this->restockDateUpdater->refresh($touchedSaleElements, $connection);
            } catch (\Throwable $exception) {
                Tlog::getInstance()->error(\sprintf('The restock dates were not refreshed after the sending of a supplier order: %s', $exception->getMessage()));
            }
        }

        foreach ($events as $event) {
            $this->dispatcher->dispatch($event);
        }

        return $result;
    }

    /**
     * @param iterable<SupplierOrderLine> $lines
     *
     * @return list<int>
     */
    private static function saleElementsOf(iterable $lines): array
    {
        $ids = [];

        foreach ($lines as $line) {
            if (null !== $line->getProductSaleElementsId()) {
                $ids[] = (int) $line->getProductSaleElementsId();
            }
        }

        return $ids;
    }

    private static function nextPosition(int $supplierOrderId, ConnectionInterface $connection): int
    {
        $last = SupplierOrderLineQuery::create()
            ->filterBySupplierOrderId($supplierOrderId)
            ->orderByPosition(Criteria::DESC)
            ->findOne($connection);

        return null === $last ? 1 : (int) $last->getPosition() + 1;
    }

    /**
     * The title of the product, followed by the values of the attributes of the sale element:
     * "T-shirt - Black, M".
     */
    private static function titleOf(ProductSaleElements $saleElements, string $locale, ConnectionInterface $connection): string
    {
        $product = $saleElements->getProduct($connection);
        $title = null === $product ? (string) $saleElements->getRef() : (string) $product->setLocale($locale)->getTitle();
        $values = [];

        foreach (AttributeCombinationQuery::create()
            ->filterByProductSaleElementsId($saleElements->getId())
            ->joinWithAttributeAv()
            ->find($connection) as $combination) {
            $value = $combination->getAttributeAv($connection);

            if (null !== $value) {
                $values[] = (string) $value->setLocale($locale)->getTitle();
            }
        }

        $values = array_filter($values, static fn (string $value): bool => '' !== $value);

        if ('' === $title) {
            $title = (string) $saleElements->getRef();
        }

        return [] === $values ? $title : $title.' - '.implode(', ', $values);
    }

    private static function atTheSecond(\DateTimeImmutable $moment): \DateTimeImmutable
    {
        return $moment->setTime((int) $moment->format('G'), (int) $moment->format('i'), (int) $moment->format('s'));
    }

    /**
     * No more decimals than the sale element is sold with, except for a quantity the line holds already.
     */
    private function assertFits(float $quantity, int $decimals, float ...$held): void
    {
        try {
            $this->quantityPolicy->assertLineFits($quantity, $decimals, ...$held);
        } catch (QuantityRefusedException|UnreadableQuantityException $refusal) {
            throw SupplierOrderRefusedException::quantityDoesNotFit($refusal);
        }
    }

    private static function assertNotBundle(ProductSaleElements $saleElements): void
    {
        if (1 === (int) $saleElements->getProduct()?->getIsBundle()) {
            throw SupplierOrderRefusedException::bundleNotOrdered((string) $saleElements->getRef());
        }
    }

    private static function assertQuantity(float $quantity): void
    {
        if (!is_finite($quantity) || $quantity <= 0) {
            throw SupplierOrderRefusedException::invalidQuantity($quantity);
        }
    }

    private static function decimal(string $amount): string
    {
        return number_format((float) $amount, 6, '.', '');
    }
}
