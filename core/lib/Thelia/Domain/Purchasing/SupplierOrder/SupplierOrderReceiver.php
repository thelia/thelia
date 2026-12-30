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
use Thelia\Core\Event\ProductSaleElement\StockLevelChange;
use Thelia\Domain\Catalog\Quantity\QuantityPolicy;
use Thelia\Domain\Catalog\Quantity\QuantityRefusedException;
use Thelia\Domain\Catalog\Quantity\SaleElementsDecimals;
use Thelia\Domain\Catalog\Quantity\UnreadableQuantityException;
use Thelia\Domain\Catalog\Stock\StockLevelAnnouncer;
use Thelia\Domain\Pricing\CurrencyConverter;
use Thelia\Domain\Purchasing\Cost\ReferenceCostProvider;
use Thelia\Domain\Purchasing\Enum\SupplierOrderState;
use Thelia\Domain\Purchasing\Event\SupplierOrderEvent;
use Thelia\Domain\Purchasing\Event\SupplierOrderReceivedEvent;
use Thelia\Domain\Purchasing\Event\SupplierOrderReceptionCancelledEvent;
use Thelia\Domain\Purchasing\Event\SupplierOrderStateChangedEvent;
use Thelia\Domain\Purchasing\SupplierOrder\Exception\SupplierOrderRefusedException;
use Thelia\Model\Currency;
use Thelia\Model\CurrencyQuery;
use Thelia\Model\Map\ProductSaleElementsTableMap;
use Thelia\Model\Map\SupplierOrderLineTableMap;
use Thelia\Model\Map\SupplierOrderTableMap;
use Thelia\Model\SupplierOrder;
use Thelia\Model\SupplierOrderLine;
use Thelia\Model\SupplierOrderReception;
use Thelia\Model\SupplierOrderReceptionLine;
use Thelia\Model\SupplierOrderReceptionLineQuery;
use Thelia\Model\SupplierOrderReceptionQuery;

/**
 * Brings the goods of a supplier order into stock, and takes the last reception back out.
 *
 * Each reception runs in one transaction that holds the order (SELECT … FOR UPDATE): two
 * receptions of the same order run one after the other, the second reading what the first left.
 * The stock is raised in SQL (`quantity = quantity + q`), never rounded, and the change is told
 * through StockLevelAnnouncer, which waits for the transaction of a caller to end. A reception is
 * dated and signed; its cancellation is an inverse write, also dated and signed.
 *
 * Unless told not to, a reception turns the cost of each combination into the weighted average
 * of the stock it had and of what arrives: (stock × cost + quantity × price) / (stock + quantity).
 */
final readonly class SupplierOrderReceiver
{
    public function __construct(
        private StockLevelAnnouncer $stockLevelAnnouncer,
        private RestockDateUpdater $restockDateUpdater,
        private CurrencyConverter $currencyConverter,
        private EventDispatcherInterface $dispatcher,
        private ReferenceCostProvider $referenceCosts,
        private QuantityPolicy $quantityPolicy = new QuantityPolicy(),
    ) {
    }

    /**
     * @param array<int, float|int|string>      $quantitiesByLineId   what arrived, by supplier order line id; more than
     *                                                                expected is a surplus, accepted
     * @param bool                              $updatePurchasePrice  the purchase price of each sale element becomes the
     *                                                                average of its stock and of what arrives, the
     *                                                                price of the lines at today's rate of the shop
     * @param array<int, float|int|string>|null $receivedSeenByLineId what the screen or the client saw received on
     *                                                                each line; a line received since is refused,
     *                                                                so a form sent twice adds nothing twice
     */
    public function receive(int $id, array $quantitiesByLineId, ?int $adminId, bool $updatePurchasePrice = true, ?array $receivedSeenByLineId = null): SupplierOrderReception
    {
        $quantities = [];

        foreach ($quantitiesByLineId as $lineId => $quantity) {
            $quantity = (float) $quantity;

            if (!is_finite($quantity) || $quantity < 0) {
                throw SupplierOrderRefusedException::invalidQuantity($quantity);
            }

            if ($quantity > ExpectedQuantityReader::NOTHING) {
                $quantities[(int) $lineId] = $quantity;
            }
        }

        return $this->receiveLines(
            $id,
            static function (array $lines) use ($quantities, $receivedSeenByLineId): array {
                if (null !== $receivedSeenByLineId) {
                    foreach (array_keys($quantities) as $lineId) {
                        $line = $lines[$lineId] ?? null;

                        if (null === $line) {
                            continue;
                        }

                        $seen = $receivedSeenByLineId[$lineId] ?? null;

                        if (null === $seen || !is_numeric($seen) || abs((float) $line->getReceivedQuantity() - (float) $seen) > ExpectedQuantityReader::NOTHING) {
                            throw SupplierOrderRefusedException::receptionChanged($lineId);
                        }
                    }
                }

                return $quantities;
            },
            $adminId,
            $updatePurchasePrice,
        );
    }

    /** Everything each line still expects, received at once. */
    public function receiveAll(int $id, ?int $adminId, bool $updatePurchasePrice = true): SupplierOrderReception
    {
        return $this->receiveLines(
            $id,
            static function (array $lines): array {
                $quantities = [];

                /** @var SupplierOrderLine $line */
                foreach ($lines as $lineId => $line) {
                    $stillExpected = ReceptionProgress::stillExpected($line);

                    // A line whose sale element was deleted cannot come into stock: it is closed with the order.
                    if (null !== $line->getProductSaleElementsId() && $stillExpected > ExpectedQuantityReader::NOTHING) {
                        $quantities[$lineId] = $stillExpected;
                    }
                }

                return $quantities;
            },
            $adminId,
            $updatePurchasePrice,
        );
    }

    /**
     * Takes the last reception that stands back out of stock, even when the stock was sold since
     * and goes below zero, and puts the order back where it was.
     */
    public function cancelLastReception(int $id, ?int $adminId): SupplierOrderReception
    {
        $connection = Propel::getWriteConnection(SupplierOrderTableMap::DATABASE_NAME);
        $connection->beginTransaction();

        try {
            $order = $this->lockOrder($id, $connection);
            $state = SupplierOrderState::from((string) $order->getState());

            if (!\in_array($state, [SupplierOrderState::PartiallyReceived, SupplierOrderState::Received], true)) {
                throw SupplierOrderRefusedException::noReception($id);
            }

            $reception = SupplierOrderReceptionQuery::create()
                ->filterBySupplierOrderId($id)
                ->filterByCancelledAt(null, Criteria::ISNULL)
                ->orderById(Criteria::DESC)
                ->findOne($connection) ?? throw SupplierOrderRefusedException::noReception($id);

            $lines = $this->linesOf($id, $connection);
            $byLine = [];
            $receptionLines = SupplierOrderReceptionLineQuery::create()->filterBySupplierOrderReceptionId($reception->getId())->find($connection);

            foreach ($receptionLines as $receptionLine) {
                $byLine[(int) $receptionLine->getSupplierOrderLineId()] = ($byLine[(int) $receptionLine->getSupplierOrderLineId()] ?? 0.0) + (float) $receptionLine->getQuantity();
            }

            $byLine = array_map(static fn (float $quantity): float => -$quantity, $byLine);
            $changes = $this->moveStock($lines, $byLine, $connection);
            self::addToReceived($byLine, $connection);
            self::putPurchasePricesBack($receptionLines, $lines, $connection);

            $reception
                ->setCancelledAt(new \DateTime())
                ->setCancelledByAdminId($adminId)
                ->save($connection);

            $events = $this->settleState($order, $id, $connection);
            $order->save($connection);
            $this->restockDateUpdater->refresh(self::saleElementsOf($lines), $connection);
            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();

            throw $exception;
        }

        $this->stockLevelAnnouncer->announceChanges($changes);

        foreach ([new SupplierOrderReceptionCancelledEvent($order, $reception), ...$events] as $event) {
            $this->dispatcher->dispatch($event);
        }

        return $reception;
    }

    /**
     * @param callable(array<int, SupplierOrderLine>): array<int, float> $quantitiesOf what to receive, read from the
     *                                                                                 lines once the order is held
     */
    private function receiveLines(int $id, callable $quantitiesOf, ?int $adminId, bool $updatePurchasePrice): SupplierOrderReception
    {
        $connection = Propel::getWriteConnection(SupplierOrderTableMap::DATABASE_NAME);
        $connection->beginTransaction();

        try {
            $order = $this->lockOrder($id, $connection);
            $state = SupplierOrderState::from((string) $order->getState());

            if (!$state->isAwaitingGoods()) {
                throw SupplierOrderRefusedException::notEditable($state);
            }

            $lines = $this->linesOf($id, $connection);
            $quantities = $quantitiesOf($lines);

            foreach (array_keys($quantities) as $lineId) {
                $line = $lines[$lineId] ?? throw SupplierOrderRefusedException::lineNotFound($lineId);

                if (null === $line->getProductSaleElementsId()) {
                    throw SupplierOrderRefusedException::saleElementDeleted($lineId);
                }
            }

            if ([] === $quantities) {
                throw SupplierOrderRefusedException::nothingToReceive($id);
            }

            $this->assertQuantitiesFit($lines, $quantities, $connection);

            $reception = new SupplierOrderReception();
            $reception
                ->setSupplierOrderId($id)
                ->setAdminId($adminId)
                ->setReceivedAt(new \DateTime())
                ->save($connection);

            $changes = $this->moveStock($lines, $quantities, $connection);
            self::addToReceived($quantities, $connection);
            $priceChanges = $updatePurchasePrice ? $this->updatePurchasePrices($order, $lines, $quantities, self::stockBefore($changes), $connection) : [];
            self::recordReceptionLines((int) $reception->getId(), $quantities, $lines, $priceChanges, $connection);

            $events = $this->settleState($order, $id, $connection);
            $order->save($connection);
            $this->restockDateUpdater->refresh(self::saleElementsOf($lines), $connection);
            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();

            throw $exception;
        }

        // Out of the transaction: told now, or when the transaction of a caller is over.
        $this->stockLevelAnnouncer->announceChanges($changes);

        foreach ([new SupplierOrderReceivedEvent($order, $reception), ...$events] as $event) {
            $this->dispatcher->dispatch($event);
        }

        return $reception;
    }

    /**
     * What arrives enters the stock as it is: no more decimals than the sale element is sold with,
     * except for exactly what an older line still expects.
     *
     * @param array<int, SupplierOrderLine> $lines
     * @param array<int, float>             $quantitiesByLineId
     */
    private function assertQuantitiesFit(array $lines, array $quantitiesByLineId, ConnectionInterface $connection): void
    {
        $received = array_intersect_key($lines, $quantitiesByLineId);
        $decimals = SaleElementsDecimals::of(self::saleElementsOf($received), $connection);

        foreach ($received as $lineId => $line) {
            try {
                $this->quantityPolicy->assertLineFits(
                    $quantitiesByLineId[$lineId],
                    $decimals[(int) $line->getProductSaleElementsId()] ?? 0,
                    ReceptionProgress::stillExpected($line),
                );
            } catch (QuantityRefusedException|UnreadableQuantityException $refusal) {
                throw SupplierOrderRefusedException::quantityDoesNotFit($refusal);
            }
        }
    }

    /**
     * Raises (or lowers) the stock of the sale elements of the lines, in one statement.
     *
     * @param array<int, SupplierOrderLine> $lines
     * @param array<int, float>             $quantitiesByLineId
     *
     * @return list<StockLevelChange>
     */
    private function moveStock(array $lines, array $quantitiesByLineId, ConnectionInterface $connection): array
    {
        $bySaleElements = [];

        foreach ($quantitiesByLineId as $lineId => $quantity) {
            $saleElementsId = ($lines[$lineId] ?? null)?->getProductSaleElementsId();

            if (null !== $saleElementsId) {
                $bySaleElements[(int) $saleElementsId] = ($bySaleElements[(int) $saleElementsId] ?? 0.0) + $quantity;
            }
        }

        if ([] === $bySaleElements) {
            return [];
        }

        $ids = implode(', ', array_keys($bySaleElements));
        $before = [];

        // Held until the commit: the stock read here is the one the change is told from.
        foreach ($connection->query(\sprintf('SELECT `id`, `quantity` FROM `%s` WHERE `id` IN (%s) FOR UPDATE', ProductSaleElementsTableMap::TABLE_NAME, $ids))->fetchAll(\PDO::FETCH_NUM) as [$saleElementsId, $quantity]) {
            $before[(int) $saleElementsId] = (float) $quantity;
        }

        [$case, $parameters] = self::caseOf($bySaleElements);
        $statement = $connection->prepare(\sprintf(
            'UPDATE `%s` SET `quantity` = `quantity` + (CASE `id` %s END), `updated_at` = NOW() WHERE `id` IN (%s)',
            ProductSaleElementsTableMap::TABLE_NAME,
            $case,
            $ids,
        ));
        $statement->execute($parameters);

        // Written in SQL: a sale element the request already loaded would read its old stock.
        foreach (array_keys($bySaleElements) as $saleElementsId) {
            ProductSaleElementsTableMap::removeInstanceFromPool($saleElementsId);
        }

        $after = [];

        foreach ($connection->query(\sprintf('SELECT `id`, `quantity` FROM `%s` WHERE `id` IN (%s)', ProductSaleElementsTableMap::TABLE_NAME, $ids))->fetchAll(\PDO::FETCH_NUM) as [$saleElementsId, $quantity]) {
            $after[(int) $saleElementsId] = (float) $quantity;
        }

        $changes = [];

        foreach ($before as $saleElementsId => $quantity) {
            $changes[] = new StockLevelChange($saleElementsId, $quantity, $after[$saleElementsId] ?? $quantity);
        }

        return $changes;
    }

    /**
     * @param array<int, float> $quantitiesByLineId
     */
    private static function addToReceived(array $quantitiesByLineId, ConnectionInterface $connection): void
    {
        [$case, $parameters] = self::caseOf($quantitiesByLineId);
        $statement = $connection->prepare(\sprintf(
            'UPDATE `supplier_order_line` SET `received_quantity` = `received_quantity` + (CASE `id` %s END), `updated_at` = NOW() WHERE `id` IN (%s)',
            $case,
            implode(', ', array_map(intval(...), array_keys($quantitiesByLineId))),
        ));
        $statement->execute($parameters);

        // Written in SQL: the lines are read again for the state of the order, never from the pool.
        foreach (array_keys($quantitiesByLineId) as $lineId) {
            SupplierOrderLineTableMap::removeInstanceFromPool((int) $lineId);
        }
    }

    /**
     * Each line keeps the purchase price the reception found and the one it wrote, so that its
     * cancellation can put the first back.
     *
     * @param array<int, float>                            $quantitiesByLineId
     * @param array<int, SupplierOrderLine>                $lines
     * @param array<int, array{0: string|null, 1: string}> $priceChanges       the price before and the price written, by sale element id
     */
    private static function recordReceptionLines(int $receptionId, array $quantitiesByLineId, array $lines, array $priceChanges, ConnectionInterface $connection): void
    {
        $rows = [];
        $parameters = [];

        foreach ($quantitiesByLineId as $lineId => $quantity) {
            [$before, $written] = $priceChanges[(int) $lines[$lineId]->getProductSaleElementsId()] ?? [null, null];
            $rows[] = '(?, ?, ?, ?, ?)';
            array_push($parameters, $receptionId, (int) $lineId, $quantity, $before, $written);
        }

        $connection
            ->prepare('INSERT INTO `supplier_order_reception_line` (`supplier_order_reception_id`, `supplier_order_line_id`, `quantity`, `purchase_price_before`, `purchase_price_written`) VALUES '.implode(', ', $rows))
            ->execute($parameters);
    }

    /**
     * A cancelled reception puts back the purchase price it wrote, unless the price changed since:
     * a later reception or a price entered by hand stands.
     *
     * @param iterable<SupplierOrderReceptionLine> $receptionLines
     * @param array<int, SupplierOrderLine>        $lines          the lines of the order, by id
     *
     * @return list<int> the sale elements whose price came back
     */
    private static function putPurchasePricesBack(iterable $receptionLines, array $lines, ConnectionInterface $connection): array
    {
        $restored = [];
        $statement = $connection->prepare(\sprintf(
            'UPDATE `%s` SET `purchase_price` = ? WHERE `id` = ? AND `purchase_price` = ?',
            ProductSaleElementsTableMap::TABLE_NAME,
        ));

        foreach ($receptionLines as $receptionLine) {
            $written = $receptionLine->getPurchasePriceWritten();
            $saleElementsId = ($lines[(int) $receptionLine->getSupplierOrderLineId()] ?? null)?->getProductSaleElementsId();

            if (null === $written || null === $saleElementsId || isset($restored[(int) $saleElementsId])) {
                continue;
            }

            $statement->execute([$receptionLine->getPurchasePriceBefore(), (int) $saleElementsId, $written]);

            if ($statement->rowCount() > 0) {
                $restored[(int) $saleElementsId] = true;
                ProductSaleElementsTableMap::removeInstanceFromPool((int) $saleElementsId);
            }
        }

        return array_keys($restored);
    }

    /**
     * The purchase price of each sale element received becomes the weighted average of the stock
     * it had and of what arrives, the price of the lines converted to the default currency at the
     * rate of the day. Several lines of the same sale element are added up first.
     *
     * @param array<int, SupplierOrderLine> $lines
     * @param array<int, float>             $quantitiesByLineId
     * @param array<int, float>             $stockBefore        by sale element id, read under the lock of the stock
     *
     * @return array<int, array{0: string|null, 1: string}> the price before and the price written, by sale element id
     */
    private function updatePurchasePrices(SupplierOrder $order, array $lines, array $quantitiesByLineId, array $stockBefore, ConnectionInterface $connection): array
    {
        /** @var Currency|null $currency */
        $currency = CurrencyQuery::create()->findPk($order->getCurrencyId(), $connection);

        if (null === $currency) {
            return [];
        }

        // By sale element: the quantity received at a known price, and what it cost.
        $received = [];

        foreach ($quantitiesByLineId as $lineId => $quantity) {
            $line = $lines[$lineId];

            // A line without price says nothing of the cost: its units come into stock without moving it.
            if (null === $line->getUnitPrice() || null === $line->getProductSaleElementsId()) {
                continue;
            }

            $price = $currency->getByDefault()
                ? (float) $line->getUnitPrice()
                : $this->currencyConverter->toDefaultCurrency((float) $line->getUnitPrice(), $currency);

            if (null !== $price) {
                $saleElementsId = (int) $line->getProductSaleElementsId();
                $received[$saleElementsId][0] = ($received[$saleElementsId][0] ?? 0.0) + $quantity;
                $received[$saleElementsId][1] = ($received[$saleElementsId][1] ?? 0.0) + $quantity * $price;
            }
        }

        if ([] === $received) {
            return [];
        }

        $ids = implode(', ', array_keys($received));
        $before = $connection->prepare(\sprintf('SELECT `id`, `purchase_price` FROM `%s` WHERE `id` IN (%s) FOR UPDATE', ProductSaleElementsTableMap::TABLE_NAME, $ids));
        $before->execute();
        $stored = [];

        foreach ($before->fetchAll(\PDO::FETCH_NUM) as [$id, $price]) {
            $stored[(int) $id] = null === $price ? null : (string) $price;
        }

        // Without a purchase price, the stock is valued as the margins value it: at the price of its main supplier.
        $withoutPrice = array_keys(array_filter($stored, static fn (?string $price): bool => null === $price));
        $referenceCosts = [] === $withoutPrice ? [] : $this->referenceCosts->forSaleElements($withoutPrice);
        $prices = [];
        $changes = [];

        foreach ($stored as $saleElementsId => $price) {
            [$quantity, $amount] = $received[$saleElementsId];
            $prices[$saleElementsId] = self::averageCost($stockBefore[$saleElementsId] ?? 0.0, $price ?? $referenceCosts[$saleElementsId] ?? null, $quantity, $amount);
            $changes[$saleElementsId] = [$price, $prices[$saleElementsId]];
        }

        if ([] === $prices) {
            return [];
        }

        [$case, $parameters] = self::caseOf($prices);
        $connection
            ->prepare(\sprintf(
                'UPDATE `%s` SET `purchase_price` = (CASE `id` %s END) WHERE `id` IN (%s)',
                ProductSaleElementsTableMap::TABLE_NAME,
                $case,
                implode(', ', array_keys($prices)),
            ))
            ->execute($parameters);

        // Written in SQL: a sale element the request already loaded would read its old price.
        foreach (array_keys($prices) as $saleElementsId) {
            ProductSaleElementsTableMap::removeInstanceFromPool($saleElementsId);
        }

        return $changes;
    }

    /**
     * (stock × cost + amount received) / (stock + quantity received), to six decimals like the
     * column. Without a cost, or without a stock to value (none, or sold ahead of the
     * reception), the price received is the cost: there is never a division by zero, since the
     * quantity received is always above zero.
     */
    private static function averageCost(float $stock, ?string $cost, float $quantity, float $amount): string
    {
        $average = null === $cost || $stock <= ExpectedQuantityReader::NOTHING
            ? $amount / $quantity
            : ($stock * (float) $cost + $amount) / ($stock + $quantity);

        return number_format($average, 6, '.', '');
    }

    /**
     * @param list<StockLevelChange> $changes
     *
     * @return array<int, float> the stock before the reception, by sale element id
     */
    private static function stockBefore(array $changes): array
    {
        $stock = [];

        foreach ($changes as $change) {
            $stock[$change->productSaleElementsId] = $change->previousQuantity;
        }

        return $stock;
    }

    /**
     * The state the receptions now put the order in, moved to when it changed.
     *
     * @return list<SupplierOrderEvent>
     */
    private function settleState(SupplierOrder $order, int $id, ConnectionInterface $connection): array
    {
        $from = SupplierOrderState::from((string) $order->getState());
        $to = ReceptionProgress::stateOf($this->linesOf($id, $connection));

        if ($from === $to) {
            return [];
        }

        if (!$from->canMoveTo($to)) {
            throw SupplierOrderRefusedException::transitionRefused($from, $to);
        }

        $order->setState($to->value);

        return [new SupplierOrderStateChangedEvent($order, $from, $to)];
    }

    private function lockOrder(int $id, ConnectionInterface $connection): SupplierOrder
    {
        return SupplierOrderLock::order($id, $connection);
    }

    /**
     * @return array<int, SupplierOrderLine> by id, in one query
     */
    private function linesOf(int $supplierOrderId, ConnectionInterface $connection): array
    {
        return SupplierOrderLock::lines($supplierOrderId, $connection);
    }

    /**
     * @param array<int, SupplierOrderLine> $lines
     *
     * @return list<int>
     */
    private static function saleElementsOf(array $lines): array
    {
        return array_values(array_filter(array_map(static fn (SupplierOrderLine $line): ?int => $line->getProductSaleElementsId(), $lines)));
    }

    /**
     * A CASE over the ids with bound values: the quantities keep every decimal.
     *
     * @param array<int, float|string> $valuesById
     *
     * @return array{0: string, 1: list<float|int|string>}
     */
    private static function caseOf(array $valuesById): array
    {
        $case = '';
        $parameters = [];

        foreach ($valuesById as $id => $value) {
            $case .= ' WHEN ? THEN ?';
            array_push($parameters, (int) $id, $value);
        }

        return [$case, $parameters];
    }
}
