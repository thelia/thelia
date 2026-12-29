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

namespace Thelia\Domain\CustomerList\Service;

use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Connection\ConnectionInterface;
use Thelia\Domain\Catalog\DTO\ReferenceQuantity;
use Thelia\Domain\Catalog\DTO\ReferenceQuantityLines;
use Thelia\Domain\Catalog\Quantity\QuantityScale;
use Thelia\Domain\Company\Service\CompanyPermissionChecker;
use Thelia\Domain\CustomerList\Enum\CustomerListType;
use Thelia\Model\Cart;
use Thelia\Model\CartItemQuery;
use Thelia\Model\Customer;
use Thelia\Model\CustomerList;
use Thelia\Model\CustomerListItemQuery;
use Thelia\Model\CustomerListQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderProductQuery;
use Thelia\Model\OrderQuery;
use Thelia\Model\ProductSaleElementsQuery;

/**
 * The reads behind the purchase lists. Visibility is applied by the access
 * policy, never written here.
 */
final readonly class PurchaseListRepository
{
    public function __construct(
        private PurchaseListAccessPolicy $accessPolicy,
        private ?CompanyPermissionChecker $companyPermissionChecker = null,
    ) {
    }

    /**
     * @return list<CustomerList>
     */
    public function findReadableBy(Customer $customer): array
    {
        return array_values(
            $this->readableQuery($customer)
                ->orderByUpdatedAt(Criteria::DESC)
                ->orderById(Criteria::DESC)
                ->find()
                ->getData(),
        );
    }

    public function findOneReadableBy(Customer $customer, int $listId): ?CustomerList
    {
        return $this->readableQuery($customer)->filterById($listId)->findOne();
    }

    /**
     * Holds the customer row until the end of the transaction in progress: two
     * creations at once then count the lists one after the other.
     */
    public function lockOwner(Customer $customer, ConnectionInterface $connection): void
    {
        $this->lockRow('customer', (int) $customer->getId(), $connection);
    }

    /**
     * Holds the list row until the end of the transaction in progress: the lines
     * read after it are the ones no other write can replace before this one ends.
     */
    public function lockList(CustomerList $list, ConnectionInterface $connection): void
    {
        $this->lockRow('customer_list', (int) $list->getId(), $connection);
    }

    public function countOwnedBy(Customer $customer): int
    {
        return CustomerListQuery::create()
            ->filterByCustomerId((int) $customer->getId())
            ->filterByType(CustomerListType::Purchase->value)
            ->count();
    }

    /**
     * How many lines each list holds, in one query whatever the number of lists.
     * A list without lines is absent from the answer.
     *
     * @param list<CustomerList> $lists
     *
     * @return array<int, int> keyed by list id
     */
    public function countItemsOf(array $lists): array
    {
        if ([] === $lists) {
            return [];
        }

        $rows = CustomerListItemQuery::create()
            ->filterByCustomerListId(array_map(static fn (CustomerList $list): int => (int) $list->getId(), $lists))
            ->groupByCustomerListId()
            ->withColumn('COUNT(*)', 'ItemCount')
            ->select(['CustomerListId', 'ItemCount'])
            ->find()
            ->toArray();

        $counts = [];

        foreach ($rows as $row) {
            $counts[(int) $row['CustomerListId']] = (int) $row['ItemCount'];
        }

        return $counts;
    }

    public function linesOf(CustomerList $list): ReferenceQuantityLines
    {
        $items = CustomerListItemQuery::create()
            ->filterByCustomerListId((int) $list->getId())
            ->orderByPosition()
            ->orderById()
            ->find();

        $lines = [];

        foreach ($items as $item) {
            $lines[] = new ReferenceQuantity(
                (string) $item->getRef(),
                self::storedQuantity($item->getQuantity()),
                null !== $item->getProductSaleElementsId() ? (int) $item->getProductSaleElementsId() : null,
            );
        }

        return new ReferenceQuantityLines($lines);
    }

    /**
     * The lines of a cart, the reference being the one of its sale element.
     */
    public function linesOfCart(Cart $cart): ReferenceQuantityLines
    {
        $items = CartItemQuery::create()
            ->filterByCartId((int) $cart->getId())
            ->joinWithProductSaleElements()
            ->orderById()
            ->find();

        $lines = [];

        foreach ($items as $item) {
            $saleElements = $item->getProductSaleElements();
            $lines[] = new ReferenceQuantity(
                (string) $saleElements->getRef(),
                self::storedQuantity($item->getQuantity()),
                (int) $saleElements->getId(),
            );
        }

        return new ReferenceQuantityLines($lines);
    }

    /**
     * The lines of an order of this customer, read from what the order kept
     * rather than from the catalog: a sale element deleted since is dropped
     * from the line, its reference stays. Null when the customer may not read
     * the order: theirs, or one of their company they are allowed to see.
     *
     * A bundle is taken as its own line, the sale element of the bundle. The lines of its
     * components are never taken: they were written by the bundle, a list that held them
     * would order them again on top of the bundle that already brings them. A list keeps a
     * reference and a quantity, so the bundle comes back with its default composition.
     */
    public function linesOfOrder(Customer $customer, int $orderId): ?ReferenceQuantityLines
    {
        $order = OrderQuery::create()->findPk($orderId);

        if (null === $order || !$this->mayRead($customer, $order)) {
            return null;
        }

        $orderProducts = OrderProductQuery::create()
            ->filterByOrderId((int) $order->getId())
            ->filterByLineType(OrderProduct::LINE_TYPE_BUNDLE_COMPONENT, Criteria::NOT_EQUAL)
            ->orderById()
            ->find();

        $saleElementsIds = [];

        foreach ($orderProducts as $orderProduct) {
            $saleElementsIds[] = (int) $orderProduct->getProductSaleElementsId();
        }

        $existing = array_flip(array_map(
            intval(...),
            ProductSaleElementsQuery::create()
                ->filterById(array_unique($saleElementsIds))
                ->select(['Id'])
                ->find()
                ->toArray(),
        ));

        $lines = [];

        foreach ($orderProducts as $orderProduct) {
            $saleElementsId = (int) $orderProduct->getProductSaleElementsId();
            $reference = (string) ($orderProduct->getProductSaleElementsRef() ?: $orderProduct->getProductRef());

            $lines[] = new ReferenceQuantity(
                $reference,
                self::storedQuantity($orderProduct->getQuantity()),
                isset($existing[$saleElementsId]) ? $saleElementsId : null,
            );
        }

        return new ReferenceQuantityLines($lines);
    }

    private function readableQuery(Customer $customer): CustomerListQuery
    {
        return $this->accessPolicy->restrictToReadable(
            CustomerListQuery::create()->filterByType(CustomerListType::Purchase->value),
            $customer,
        );
    }

    /**
     * A list keeps the quantity of the cart or the order as it is, 1.25 kg included, to
     * the millionth a quantity is stored to.
     */
    private static function storedQuantity(float|int|string|null $quantity): float
    {
        return QuantityScale::micro((float) $quantity) / QuantityScale::micro(1);
    }

    private function lockRow(string $table, int $id, ConnectionInterface $connection): void
    {
        $lock = $connection->prepare(\sprintf('SELECT `id` FROM `%s` WHERE `id` = :id FOR UPDATE', $table));
        $lock->bindValue(':id', $id, \PDO::PARAM_INT);
        $lock->execute();
        $lock->closeCursor();
    }

    private function mayRead(Customer $customer, Order $order): bool
    {
        return (int) $order->getCustomerId() === (int) $customer->getId()
            || true === $this->companyPermissionChecker?->canAccessOrder($customer, $order);
    }
}
