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

namespace Thelia\Domain\Purchasing\Supplier;

use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Domain\Catalog\Quantity\QuantityPolicy;
use Thelia\Domain\Catalog\Quantity\QuantityRefusedException;
use Thelia\Domain\Catalog\Quantity\SaleElementsDecimals;
use Thelia\Domain\Catalog\Quantity\UnreadableQuantityException;
use Thelia\Domain\Catalog\Stock\OutOfStockPolicy;
use Thelia\Domain\Purchasing\Event\SupplierLinksChangedEvent;
use Thelia\Domain\Purchasing\Exception\InvalidSupplierDataException;
use Thelia\Domain\Purchasing\Exception\SupplierAlreadyLinkedException;
use Thelia\Domain\Purchasing\Exception\SupplierLinkNotFoundException;
use Thelia\Domain\Purchasing\Exception\SupplierNotFoundException;
use Thelia\Domain\Purchasing\Replenishment\ReplenishmentSettings;
use Thelia\Model\Map\ProductSaleElementsSupplierTableMap;
use Thelia\Model\Map\ProductSaleElementsTableMap;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Model\ProductSaleElementsSupplier;
use Thelia\Model\ProductSaleElementsSupplierQuery;
use Thelia\Model\SupplierQuery;

/**
 * The one way to link product sale elements to their suppliers. The first supplier
 * linked to a sale element becomes its main one, and a sale element never has two:
 * every change of the main supplier runs in a transaction that locks the sale element.
 */
final readonly class SupplierLinkService
{
    public function __construct(
        private EventDispatcherInterface $dispatcher,
        private QuantityPolicy $quantityPolicy = new QuantityPolicy(),
    ) {
    }

    /**
     * Links the supplier to the sale element; a supplier already linked to it is refused (see
     * update()). An inactive supplier is offered nowhere: it keeps its links, and gets no new one.
     *
     * @throws SupplierAlreadyLinkedException
     */
    public function attach(int $supplierId, int $productSaleElementsId, SupplierLinkData $data): ProductSaleElementsSupplier
    {
        return $this->link($supplierId, $productSaleElementsId, $data, false);
    }

    /**
     * What an import does: links the supplier, or updates the link it already has with the
     * given values. The caller passes the current values for the columns its file leaves out.
     */
    public function attachOrUpdate(int $supplierId, int $productSaleElementsId, SupplierLinkData $data): ProductSaleElementsSupplier
    {
        return $this->link($supplierId, $productSaleElementsId, $data, true);
    }

    private function link(int $supplierId, int $productSaleElementsId, SupplierLinkData $data, bool $updateExisting): ProductSaleElementsSupplier
    {
        $supplier = SupplierQuery::create()->findPk($supplierId) ?? throw SupplierNotFoundException::withId($supplierId);

        if (!ProductSaleElementsQuery::create()->filterById($productSaleElementsId)->exists()) {
            throw SupplierLinkNotFoundException::forSaleElements($productSaleElementsId);
        }

        $stored = ProductSaleElementsSupplierQuery::create()->filterBySupplierId($supplierId)->filterByProductSaleElementsId($productSaleElementsId)->findOne();
        $alreadyLinked = null !== $stored;

        if ($alreadyLinked && !$updateExisting) {
            throw SupplierAlreadyLinkedException::forLink($supplierId, $productSaleElementsId);
        }

        if (1 !== (int) $supplier->getActive() && !$alreadyLinked) {
            throw new InvalidSupplierDataException('An inactive supplier cannot be linked to a combination.', 'supplierId');
        }

        // Refused before the transaction: a nested rollback would doom the caller's one, an import for one.
        self::fill(new ProductSaleElementsSupplier(), $data, true);
        $this->assertQuantitiesFit($productSaleElementsId, $data, $stored);

        $link = $this->transaction(function (ConnectionInterface $connection) use ($supplierId, $productSaleElementsId, $data, $updateExisting): ProductSaleElementsSupplier {
            self::lock($connection, [$productSaleElementsId]);

            if (!$updateExisting && ProductSaleElementsSupplierQuery::create()->filterBySupplierId($supplierId)->filterByProductSaleElementsId($productSaleElementsId)->exists($connection)) {
                throw SupplierAlreadyLinkedException::forLink($supplierId, $productSaleElementsId);
            }

            return $this->write($connection, $supplierId, $productSaleElementsId, $data, true);
        });

        $this->dispatcher->dispatch(new SupplierLinksChangedEvent([$productSaleElementsId]));

        return $link;
    }

    public function update(int $linkId, SupplierLinkData $data): ProductSaleElementsSupplier
    {
        $link = $this->find($linkId);
        $this->assertQuantitiesFit((int) $link->getProductSaleElementsId(), $data, $link);
        self::fill($link, $data, true);
        $link->save();

        $this->dispatcher->dispatch(new SupplierLinksChangedEvent([(int) $link->getProductSaleElementsId()]));

        return $link;
    }

    public function makeMain(int $linkId): void
    {
        $link = $this->find($linkId);
        $productSaleElementsId = (int) $link->getProductSaleElementsId();

        $this->transaction(static function (ConnectionInterface $connection) use ($link, $productSaleElementsId): void {
            self::lock($connection, [$productSaleElementsId]);

            ProductSaleElementsSupplierQuery::create()
                ->filterByProductSaleElementsId($productSaleElementsId)
                ->filterById($link->getId(), Criteria::NOT_EQUAL)
                ->update(['IsMain' => 0], $connection);

            $link->setIsMain(1)->save($connection);
        });

        $this->dispatcher->dispatch(new SupplierLinksChangedEvent([$productSaleElementsId]));
    }

    /**
     * Removes the link; when it was the main one, the next link by position takes over.
     *
     * @return list<string> the reference of the sale element when it is ordered from its supplier at each
     *                      sale and no supplier is left for it: nothing will be ordered for its sales
     */
    public function detach(int $linkId): array
    {
        $link = $this->find($linkId);
        $productSaleElementsId = (int) $link->getProductSaleElementsId();

        $this->transaction(static function (ConnectionInterface $connection) use ($link, $productSaleElementsId): void {
            self::lock($connection, [$productSaleElementsId]);

            $wasMain = 1 === (int) $link->getIsMain();
            $link->delete($connection);

            if ($wasMain) {
                ProductSaleElementsSupplierQuery::create()
                    ->filterByProductSaleElementsId($productSaleElementsId)
                    ->orderByPosition()
                    ->orderById()
                    ->findOne($connection)
                    ?->setIsMain(1)
                    ->save($connection);
            }
        });

        $this->dispatcher->dispatch(new SupplierLinksChangedEvent([$productSaleElementsId]));

        return self::orderedAtEachSaleWithoutSupplier([$productSaleElementsId]);
    }

    /**
     * @param list<int> $productSaleElementsIds
     *
     * @return list<string> the references of those ordered from their supplier at each sale that have no supplier
     */
    public static function orderedAtEachSaleWithoutSupplier(array $productSaleElementsIds): array
    {
        if ([] === $productSaleElementsIds) {
            return [];
        }

        /** @var iterable<string> $references */
        $references = ProductSaleElementsQuery::create()
            ->filterById($productSaleElementsIds, Criteria::IN)
            ->filterByOutOfStockPolicy(OutOfStockPolicy::OrderFromSupplier->value)
            ->where('NOT EXISTS (SELECT 1 FROM `product_sale_elements_supplier` `link` WHERE `link`.`product_sale_elements_id` = `product_sale_elements`.`id`)')
            ->orderByRef()
            ->select(['Ref'])
            ->find();

        $names = [];

        foreach ($references as $reference) {
            $names[] = (string) $reference;
        }

        return $names;
    }

    /**
     * Copies the link onto every other sale element of the same product: a T-shirt in
     * eight sizes is entered once. A sale element already linked to the supplier gets
     * the values of the link, and keeps its own supplier reference when it has one; the
     * links of the other suppliers are never touched.
     *
     * Without $withPrice (an administrator who may not write the purchase prices), the price
     * stored on each sale element is kept, and a new link gets none.
     *
     * @return int the number of sale elements the link was copied onto
     */
    public function copyToSiblings(int $linkId, bool $withPrice = true): int
    {
        $link = $this->find($linkId);
        $supplierId = (int) $link->getSupplierId();
        $source = (int) $link->getProductSaleElementsId();
        $productId = ProductSaleElementsQuery::create()->filterById($source)->select(['ProductId'])->findOne();

        /** @var list<int> $siblings */
        $siblings = array_values(array_map(intval(...), ProductSaleElementsQuery::create()
            ->filterByProductId((int) $productId)
            ->filterById($source, Criteria::NOT_EQUAL)
            ->orderById()
            ->select(['Id'])
            ->find()
            ->getData()));

        if ([] === $siblings) {
            return 0;
        }

        // Copying creates links: an inactive supplier gets none.
        if (1 !== (int) $link->getSupplier()->getActive()) {
            throw new InvalidSupplierDataException('An inactive supplier cannot be linked to a combination.', 'supplierId');
        }

        $data = new SupplierLinkData(
            supplierRef: $link->getSupplierRef(),
            price: null === $link->getPrice() ? null : (string) $link->getPrice(),
            packQuantity: null === $link->getPackQuantity() ? null : (float) $link->getPackQuantity(),
            minimumQuantity: null === $link->getMinimumQuantity() ? null : (float) $link->getMinimumQuantity(),
            leadTimeDays: null === $link->getLeadTimeDays() ? null : (int) $link->getLeadTimeDays(),
            doNotReorder: 1 === (int) $link->getDoNotReorder(),
        );

        // Every sibling is checked first: a pack its stock cannot count refuses the whole copy.
        foreach ($siblings as $sibling) {
            $this->assertQuantitiesFit($sibling, $data, ProductSaleElementsSupplierQuery::create()->filterBySupplierId($supplierId)->filterByProductSaleElementsId($sibling)->findOne());
        }

        $this->transaction(function (ConnectionInterface $connection) use ($siblings, $supplierId, $data, $withPrice): void {
            self::lock($connection, $siblings);

            foreach ($siblings as $sibling) {
                $this->write($connection, $supplierId, $sibling, $data, false, !$withPrice);
            }
        });

        $this->dispatcher->dispatch(new SupplierLinksChangedEvent(array_merge([$source], $siblings)));

        return \count($siblings);
    }

    /**
     * Inside the transaction, with the sale element locked.
     */
    private function write(ConnectionInterface $connection, int $supplierId, int $productSaleElementsId, SupplierLinkData $data, bool $overwriteReference, bool $keepPrice = false): ProductSaleElementsSupplier
    {
        $links = ProductSaleElementsSupplierQuery::create()
            ->filterByProductSaleElementsId($productSaleElementsId)
            ->find($connection);

        $link = null;
        $hasMain = false;
        $lastPosition = 0;

        foreach ($links as $existing) {
            if ((int) $existing->getSupplierId() === $supplierId) {
                $link = $existing;
            }

            $hasMain = $hasMain || 1 === (int) $existing->getIsMain();
            $lastPosition = max($lastPosition, (int) $existing->getPosition());
        }

        if (null === $link) {
            $link = (new ProductSaleElementsSupplier())
                ->setSupplierId($supplierId)
                ->setProductSaleElementsId($productSaleElementsId)
                ->setIsMain($hasMain ? 0 : 1)
                ->setPosition([] === $links->getData() ? 0 : $lastPosition + 1);
            $overwriteReference = true;
        }

        if ($keepPrice) {
            $data = new SupplierLinkData(
                supplierRef: $data->supplierRef,
                price: $link->isNew() || null === $link->getPrice() ? null : (string) $link->getPrice(),
                packQuantity: $data->packQuantity,
                minimumQuantity: $data->minimumQuantity,
                leadTimeDays: $data->leadTimeDays,
                doNotReorder: $data->doNotReorder,
            );
        }

        self::fill($link, $data, $overwriteReference || null === $link->getSupplierRef());
        $link->save($connection);

        return $link;
    }

    /**
     * What is ordered from the supplier follows its pack and its minimum: neither carries more
     * decimals than the sale element is sold with. A value left as it is stored is not judged.
     */
    private function assertQuantitiesFit(int $productSaleElementsId, SupplierLinkData $data, ?ProductSaleElementsSupplier $stored): void
    {
        $decimals = SaleElementsDecimals::of([$productSaleElementsId])[$productSaleElementsId] ?? 0;

        if (!$this->fits($data->packQuantity, $decimals, $stored?->getPackQuantity())) {
            throw new InvalidSupplierDataException('A pack cannot carry more decimals than the combination is sold with.', 'packQuantity');
        }

        if (!$this->fits($data->minimumQuantity, $decimals, $stored?->getMinimumQuantity())) {
            throw new InvalidSupplierDataException('A minimum quantity cannot carry more decimals than the combination is sold with.', 'minimumQuantity');
        }
    }

    private function fits(?float $quantity, int $decimals, float|string|null $stored): bool
    {
        if (null === $quantity) {
            return true;
        }

        try {
            $this->quantityPolicy->assertLineFits($quantity, $decimals, ...(null === $stored ? [] : [(float) $stored]));
        } catch (QuantityRefusedException|UnreadableQuantityException) {
            return false;
        }

        return true;
    }

    private static function fill(ProductSaleElementsSupplier $link, SupplierLinkData $data, bool $withReference): void
    {
        if (null !== $data->packQuantity && $data->packQuantity <= 0) {
            throw new InvalidSupplierDataException('A pack holds at least one unit.', 'packQuantity');
        }

        if (null !== $data->minimumQuantity && $data->minimumQuantity < 0) {
            throw new InvalidSupplierDataException('A minimum quantity cannot be negative.', 'minimumQuantity');
        }

        if (null !== $data->leadTimeDays && $data->leadTimeDays < 0) {
            throw new InvalidSupplierDataException('A lead time cannot be negative.', 'leadTimeDays');
        }

        // The arrivals are counted day by day: the bound of the default lead time of the shop.
        if (null !== $data->leadTimeDays && $data->leadTimeDays > ReplenishmentSettings::MAXIMUM_DAYS) {
            throw new InvalidSupplierDataException(\sprintf('A lead time cannot be longer than %d days.', ReplenishmentSettings::MAXIMUM_DAYS), 'leadTimeDays');
        }

        $reference = null === $data->supplierRef ? null : trim($data->supplierRef);

        if (null !== $reference && mb_strlen($reference) > 255) {
            throw new InvalidSupplierDataException('The reference is longer than 255 characters.', 'supplierRef');
        }

        if ($withReference) {
            $link->setSupplierRef('' === $reference ? null : $reference);
        }

        $link
            ->setPrice(SupplierAmount::normalize($data->price, 'price'))
            ->setPackQuantity($data->packQuantity)
            ->setMinimumQuantity($data->minimumQuantity)
            ->setLeadTimeDays($data->leadTimeDays)
            ->setDoNotReorder($data->doNotReorder ? 1 : 0);
    }

    private function find(int $linkId): ProductSaleElementsSupplier
    {
        return ProductSaleElementsSupplierQuery::create()->findPk($linkId) ?? throw SupplierLinkNotFoundException::withId($linkId);
    }

    /**
     * @template T
     *
     * @param callable(ConnectionInterface): T $work
     *
     * @return T
     */
    private function transaction(callable $work): mixed
    {
        $connection = Propel::getServiceContainer()->getWriteConnection(ProductSaleElementsSupplierTableMap::DATABASE_NAME);
        $connection->beginTransaction();

        try {
            $result = $work($connection);
            $connection->commit();

            return $result;
        } catch (\Throwable $exception) {
            $connection->rollBack();

            throw $exception;
        }
    }

    /**
     * Two writers of the main supplier of the same sale element wait for each other.
     *
     * @param list<int> $productSaleElementsIds
     */
    private static function lock(ConnectionInterface $connection, array $productSaleElementsIds): void
    {
        $statement = $connection->prepare(\sprintf(
            'SELECT `id` FROM `%s` WHERE `id` IN (%s) FOR UPDATE',
            ProductSaleElementsTableMap::TABLE_NAME,
            implode(', ', array_map(intval(...), $productSaleElementsIds)),
        ));
        $statement->execute();
    }
}
