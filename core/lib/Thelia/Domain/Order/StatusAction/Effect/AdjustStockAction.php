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

namespace Thelia\Domain\Order\StatusAction\Effect;

use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;
use Symfony\Component\EventDispatcher\EventDispatcherInterface as ComponentEventDispatcherInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\ProductSaleElement\StockLevelChange;
use Thelia\Domain\Catalog\Stock\StockLevelAnnouncer;
use Thelia\Domain\Catalog\Stock\StockReservationService;
use Thelia\Domain\Order\Exception\InvalidOrderStatusActionPayloadException;
use Thelia\Domain\Order\Exception\StockShortageException;
use Thelia\Domain\Order\Exception\StockTakeRefusedException;
use Thelia\Domain\Order\Service\PackPreorder;
use Thelia\Domain\Order\Service\PaymentStockLock;
use Thelia\Domain\Order\Service\StockDecrementer;
use Thelia\Domain\Order\Service\StockMovement;
use Thelia\Domain\Order\Service\StockTake;
use Thelia\Domain\Order\Service\VirtualProductHandler;
use Thelia\Domain\Order\StatusAction\OrderStatusActionContext;
use Thelia\Domain\Order\StatusAction\OrderStatusActionInterface;
use Thelia\Domain\Order\StatusAction\OrderStatusActionPayloadField;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Map\ProductSaleElementsTableMap;
use Thelia\Model\ModuleQuery;
use Thelia\Model\OrderProduct;
use Thelia\Model\ProductQuery;
use Thelia\Module\BaseModule;

/**
 * The stock movement of the status changes the merchant chose: put the ordered quantities
 * back in stock, take them out, or leave the stock alone, optionally for some payment or
 * delivery modules only.
 *
 * On a status change, the action is not run by OrderStatusActionRunner: StockOperationActionResolver
 * reads it when the core asks which stock operation to apply, so the movement happens in the
 * transaction of the status change, and replaces the fixed rule of the core instead of adding
 * to it. execute() remains for a caller that moves the stock of an order by itself.
 */
final readonly class AdjustStockAction implements OrderStatusActionInterface
{
    public const string FIELD_OPERATION = 'operation';
    public const string FIELD_PAYMENT_MODULES = 'payment_modules';
    public const string FIELD_DELIVERY_MODULES = 'delivery_modules';
    public const string OPERATION_INCREASE = 'increase';
    public const string OPERATION_DECREASE = 'decrease';
    public const string OPERATION_NONE = 'none';

    private const array OPERATIONS = [self::OPERATION_INCREASE, self::OPERATION_DECREASE, self::OPERATION_NONE];

    /** Undoes the movements of ONE run of this action inside a transaction the caller owns. */
    private const string SAVEPOINT = 'thelia_adjust_stock';

    public function __construct(
        private StockDecrementer $stockDecrementer,
        private ?StockReservationService $stockReservation = null,
        private ?StockLevelAnnouncer $stockLevelAnnouncer = null,
        private ?EventDispatcherInterface $dispatcher = null,
        private ?RequestStack $requestStack = null,
        private ?VirtualProductHandler $virtualProductHandler = null,
    ) {
    }

    public static function getType(): string
    {
        return 'adjust_stock';
    }

    public function describePayload(): array
    {
        return [
            OrderStatusActionPayloadField::choice(self::FIELD_OPERATION, 'Stock operation', [
                self::OPERATION_INCREASE => 'Put the ordered quantities back in stock',
                self::OPERATION_DECREASE => 'Take the ordered quantities out of stock',
                self::OPERATION_NONE => 'Leave the stock as it is',
            ]),
            OrderStatusActionPayloadField::multipleChoice(
                self::FIELD_PAYMENT_MODULES,
                'Only for the orders paid with',
                $this->moduleChoices(BaseModule::PAYMENT_MODULE_TYPE),
            ),
            OrderStatusActionPayloadField::multipleChoice(
                self::FIELD_DELIVERY_MODULES,
                'Only for the orders delivered by',
                $this->moduleChoices(BaseModule::DELIVERY_MODULE_TYPE),
            ),
        ];
    }

    public function normalizePayload(array $payload): array
    {
        $allowedFields = [self::FIELD_OPERATION, self::FIELD_PAYMENT_MODULES, self::FIELD_DELIVERY_MODULES];

        if ([] !== array_diff(array_keys($payload), $allowedFields)) {
            throw InvalidOrderStatusActionPayloadException::unexpectedFields(self::getType(), $payload, $allowedFields);
        }

        $operation = $payload[self::FIELD_OPERATION] ?? null;

        if (!\in_array($operation, self::OPERATIONS, true)) {
            throw InvalidOrderStatusActionPayloadException::invalidValue(self::getType(), self::FIELD_OPERATION, 'must be "increase", "decrease" or "none"');
        }

        $normalized = [self::FIELD_OPERATION => $operation];

        // A module listed here may be gone since: the payload stays valid, the resolver ignores it.
        foreach ([self::FIELD_PAYMENT_MODULES, self::FIELD_DELIVERY_MODULES] as $field) {
            $codes = $this->moduleCodes($payload[$field] ?? [], $field);

            if ([] !== $codes) {
                $normalized[$field] = $codes;
            }
        }

        return $normalized;
    }

    public function execute(OrderStatusActionContext $context): void
    {
        if (self::OPERATION_NONE === $context->payload[self::FIELD_OPERATION]) {
            return;
        }

        $increase = self::OPERATION_INCREASE === $context->payload[self::FIELD_OPERATION];
        $checkAvailableStock = ConfigQuery::checkAvailableStock();

        $connection = Propel::getConnection(ProductSaleElementsTableMap::DATABASE_NAME);

        // Read before the transaction, whose first statement locks the stock rows (takeOut()). In
        // the ascending id of the sale element, the order the placement locked the stock rows in.
        $orderProducts = $context->order->getOrderProducts()->getData();
        usort($orderProducts, static fn (OrderProduct $first, OrderProduct $second): int => (int) $first->getProductSaleElementsId() <=> (int) $second->getProductSaleElementsId());

        // The sale element of a pack holds no stock: its component lines carry the movement. A
        // virtual product moves none either, unless a module asks for it, as on a status change
        // (Action\Order::updateQuantity()): the stock rows locked are the ones that move.
        $movingLines = array_values(array_filter(
            $orderProducts,
            fn (OrderProduct $orderProduct): bool => null !== $orderProduct->getProductSaleElementsId()
                && (float) $orderProduct->getQuantity() > 0
                && $orderProduct->movesStockOfItsOwn()
                && $this->lineUsesStock($context, $orderProduct),
        ));

        // The order is adjusted as a whole or not at all, WHATEVER the surrounding transaction.
        // A caller may dispatch the status change inside one (the core no longer does, a module
        // still can), so this action does not always own it; a nested rollBack would poison the caller's commit,
        // and doing nothing left the products adjusted before the failing one decremented for good.
        // A savepoint undoes exactly what this action wrote, and nothing of what the caller wrote.
        $ownTransaction = !$connection->inTransaction();

        if ($ownTransaction) {
            $connection->beginTransaction();
        } else {
            $connection->exec('SAVEPOINT '.self::SAVEPOINT);
        }

        // The stock of the sale unit the order was placed on, when the unit keeps a row
        // for the sale element: the same rule the checkout decremented by.
        $saleUnitId = $context->order->getSaleUnitId();

        try {
            $changes = $increase
                ? $this->putBack($movingLines, $saleUnitId, $connection)
                : $this->takeOut($context, $movingLines, $saleUnitId, $checkAvailableStock, $connection);

            if ($ownTransaction) {
                $connection->commit();
            } else {
                $connection->exec('RELEASE SAVEPOINT '.self::SAVEPOINT);
            }
        } catch (\Throwable $throwable) {
            if ($ownTransaction) {
                $connection->rollBack();
            } else {
                $connection->exec('ROLLBACK TO SAVEPOINT '.self::SAVEPOINT);
            }

            throw $throwable;
        }

        // Once written: inside the transaction of a caller, when that one is over, never when it
        // is rolled back. Without an announcer, the changes are told at once.
        if (null !== $this->stockLevelAnnouncer) {
            $this->stockLevelAnnouncer->announceChanges($changes);
        } elseif (null !== $this->dispatcher) {
            StockLevelAnnouncer::tell($this->dispatcher, $changes);
        }
    }

    /**
     * @param list<OrderProduct> $lines
     *
     * @return list<StockLevelChange> what went back to each stock: the sale unit's own, or the shared counter
     */
    private function putBack(array $lines, ?int $saleUnitId, ConnectionInterface $connection): array
    {
        /** @var array<int, float> $putBack by sale element id */
        $putBack = [];

        foreach ($lines as $orderProduct) {
            $productSaleElementsId = (int) $orderProduct->getProductSaleElementsId();
            $quantity = (float) $orderProduct->getQuantity();

            $this->stockDecrementer->increment($productSaleElementsId, $quantity, $connection, $saleUnitId);
            $putBack[$productSaleElementsId] = ($putBack[$productSaleElementsId] ?? 0.0) + $quantity;
        }

        if (null === $this->stockLevelAnnouncer && null === $this->dispatcher) {
            return [];
        }

        return $this->stockDecrementer->levelsAfterPutBack($putBack, $connection, $saleUnitId);
    }

    /**
     * The rule of the order creation, edition and status change (VirtualProductHandler), read on
     * the product: a virtual product moves no stock unless a module answers
     * VIRTUAL_PRODUCT_ORDER_HANDLE with setUseStock(true).
     */
    private function lineUsesStock(OrderStatusActionContext $context, OrderProduct $orderProduct): bool
    {
        if (null === $this->virtualProductHandler || !$this->dispatcher instanceof ComponentEventDispatcherInterface) {
            return true;
        }

        $product = ProductQuery::create()->findOneByRef($orderProduct->getProductRef());

        return null === $product
            || $this->virtualProductHandler->resolve($this->dispatcher, $context->order, $product, (int) $orderProduct->getProductSaleElementsId())->useStock;
    }

    /**
     * Takes the lines out of the stock the way a payment does: the stock rows locked first when the
     * shop reserves its stock, what the other carts hold left to them, and a line taken below zero
     * frozen as a preorder. Inside the transaction of a caller the rows were locked by the caller
     * before it read anything, as the admin API does for the actions of the transition
     * (PaymentStockLock::planFor()); locked again here, which waits on nothing. Any other caller that
     * opens a transaction and reads before the dispatch still locks after its own reads.
     *
     * @param list<OrderProduct> $lines
     *
     * @return list<StockLevelChange> what was taken from each stock: the sale unit's own, or the shared counter
     */
    private function takeOut(OrderStatusActionContext $context, array $lines, ?int $saleUnitId, bool $checkAvailableStock, ConnectionInterface $connection): array
    {
        $productSaleElementsIds = PaymentStockLock::stockRowsOf($lines);
        $cartId = (int) $context->order->getCartId();

        $this->stockReservation?->lockStockRows($productSaleElementsIds, $connection);
        $reservedByOtherCarts = $checkAvailableStock && null !== $this->stockReservation
            ? $this->stockReservation->reservedByOtherCartsOf($productSaleElementsIds, $saleUnitId, $cartId > 0 ? $cartId : null, $connection)
            : [];

        $takes = [];

        foreach ($lines as $index => $orderProduct) {
            $productSaleElementsId = (int) $orderProduct->getProductSaleElementsId();
            $takes[$index] = new StockTake($productSaleElementsId, (float) $orderProduct->getQuantity(), $checkAvailableStock, $reservedByOtherCarts[$productSaleElementsId] ?? 0.0);
        }

        try {
            $movementOfLine = $this->stockDecrementer->decrementAll($takes, !$checkAvailableStock, $connection, $saleUnitId);
        } catch (StockTakeRefusedException $shortage) {
            $reference = $lines[$shortage->takeKey]->getProductSaleElementsRef();

            throw new StockShortageException($reference, $shortage, $reference.' : Not enough stock');
        }

        /** @var list<StockMovement|null> $movements */
        $movements = [];
        /** @var array<int, list<StockMovement|null>> $componentMovementsByPack */
        $componentMovementsByPack = [];

        foreach ($lines as $index => $orderProduct) {
            $movement = $movementOfLine[$index] ?? null;

            if (true === $movement?->preorder && 1 !== (int) $orderProduct->getIsPreorder()) {
                $orderProduct->setIsPreorder(1)->setRestockDate($movement->restockDate)->save($connection);
            }

            if (null !== $orderProduct->getParent()) {
                $componentMovementsByPack[(int) $orderProduct->getParent()][] = $movement;
            }

            $movements[] = $movement;
        }

        // A pack is a preorder when one of its components is, and waits for the latest date.
        foreach ($context->order->getOrderProducts() as $orderProduct) {
            if (!isset($componentMovementsByPack[(int) $orderProduct->getId()])) {
                continue;
            }

            $packPreorder = PackPreorder::of($componentMovementsByPack[(int) $orderProduct->getId()]);

            if ($packPreorder['isPreorder'] && 1 !== (int) $orderProduct->getIsPreorder()) {
                $orderProduct->setIsPreorder(1)->setRestockDate($packPreorder['restockDate'])->save($connection);
            }
        }

        // One change per stock, from before the first line to after the last.
        return StockMovement::foldIntoChanges($movements);
    }

    /**
     * @return list<string>
     *
     * @throws InvalidOrderStatusActionPayloadException
     */
    private function moduleCodes(mixed $codes, string $field): array
    {
        if (!\is_array($codes) || !array_is_list($codes)) {
            throw InvalidOrderStatusActionPayloadException::invalidValue(self::getType(), $field, 'must be a list of module codes');
        }

        foreach ($codes as $code) {
            if (!\is_string($code) || '' === trim($code)) {
                throw InvalidOrderStatusActionPayloadException::invalidValue(self::getType(), $field, 'must be a list of module codes');
            }
        }

        if ([] === $codes) {
            return [];
        }

        // A code is compared as the module spells it: "cheque" names the module "Cheque". A
        // code no module answers to is kept as written, and the action is told it names a gone module.
        $installedCodes = [];

        foreach (ModuleQuery::create()->select(['Code'])->find()->getData() as $installedCode) {
            $installedCodes[strtolower((string) $installedCode)] = (string) $installedCode;
        }

        return array_values(array_unique(array_map(
            static fn (string $code): string => $installedCodes[strtolower(trim($code))] ?? trim($code),
            $codes,
        )));
    }

    /**
     * The title alone can be a sentence ("There's nothing to pay for this order"): the code follows it,
     * as on the modules page.
     *
     * @return array<string, string> module code => "Title (CODE)", or the code alone when the module has no title of its own
     */
    private function moduleChoices(int $moduleType): array
    {
        $choices = [];
        // The language the back office is shown in; a module without a title in it keeps its own.
        $locale = $this->requestStack?->getCurrentRequest()?->getLocale();

        foreach (ModuleQuery::create()->filterByType($moduleType)->orderByCode()->find() as $module) {
            $code = (string) $module->getCode();
            $title = trim((string) $module->getTitle());

            if (null !== $locale) {
                $ownLocale = $module->getLocale();
                $translated = trim((string) $module->setLocale($locale)->getTitle());
                $module->setLocale($ownLocale);
                $title = '' === $translated ? $title : $translated;
            }

            $choices[$code] = '' === $title || $title === $code ? $code : \sprintf('%s (%s)', $title, $code);
        }

        return $choices;
    }
}
