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

namespace Thelia\Domain\OrderApproval\Service;

use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;
use Thelia\Domain\Cart\Bundle\CartLineAvailability;
use Thelia\Domain\Catalog\Bundle\BundleComposition;
use Thelia\Domain\Catalog\Stock\SellableStock;
use Thelia\Domain\OrderApproval\DTO\OrderApprovalLineView;
use Thelia\Domain\SaleUnit\SaleUnitContext;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Currency;
use Thelia\Model\CurrencyQuery;
use Thelia\Model\Map\OrderApprovalRequestTableMap;
use Thelia\Model\OrderApprovalRequest;
use Thelia\Model\OrderApprovalRequestItem;
use Thelia\Model\OrderApprovalRequestItemQuery;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsQuery;

/**
 * The frozen lines of a request, set against the catalog as it is now, by one statement over
 * the sale elements they name: the catalog price of each (the gap an approver sees before
 * deciding), and whether it can still be ordered — the sale element still exists, its product is
 * still shown, and, when the shop checks its stock, enough of it is left.
 *
 * What is left is what the cart would be told: a bundle is supplied by its components, a sale
 * element by its own stock, what its out-of-stock policy sells below it and nothing of what other
 * carts reserve, on the sale unit the cart was frozen on whatever the one the reader is on.
 *
 * The stock is not held while the request waits: an acceptance is refused when a line is short.
 */
final readonly class OrderApprovalLineInspector
{
    public function __construct(
        private SellableStock $sellableStock,
        private CartLineAvailability $cartLineAvailability,
        private SaleUnitContext $saleUnitContext,
    ) {
    }

    /**
     * @return list<OrderApprovalLineView>
     */
    public function linesOf(OrderApprovalRequest $request, ?ConnectionInterface $connection = null): array
    {
        $items = OrderApprovalRequestItemQuery::create()
            ->filterByOrderApprovalRequestId((int) $request->getId())
            ->orderByPosition()
            ->orderById()
            ->find($connection);

        $pseIds = [];

        foreach ($items as $item) {
            if (null !== $item->getProductSaleElementsId()) {
                $pseIds[] = (int) $item->getProductSaleElementsId();
            }
        }

        $catalog = $this->catalogOf(array_values(array_unique($pseIds)), (int) $request->getCurrencyId(), $connection);
        $available = $this->availableOf([...$items], $request, $connection);
        $lines = [];

        foreach ($items as $item) {
            $lines[] = $this->lineOf($item, $catalog[(int) $item->getProductSaleElementsId()] ?? null, $available[(int) $item->getId()] ?? null);
        }

        return $lines;
    }

    /**
     * @param array{visible: bool, price: string|null}|null $catalog
     * @param float|null                                    $available the units the shop can supply, null for no limit
     */
    private function lineOf(OrderApprovalRequestItem $item, ?array $catalog, ?float $available): OrderApprovalLineView
    {
        $promo = 1 === (int) $item->getPromo();
        $frozen = OrderApprovalAmount::normalize($promo ? $item->getPromoPrice() : $item->getPrice());
        $taxed = OrderApprovalAmount::normalize($item->getTaxedPrice());
        $quantity = (float) $item->getQuantity();

        $availability = match (true) {
            null === $item->getProductSaleElementsId() || null === $catalog => OrderApprovalLineView::DELETED,
            !$catalog['visible'] => OrderApprovalLineView::NOT_VISIBLE,
            null !== $available && $available < $quantity => OrderApprovalLineView::OUT_OF_STOCK,
            default => OrderApprovalLineView::AVAILABLE,
        };

        $current = $catalog['price'] ?? null;

        return new OrderApprovalLineView(
            (int) $item->getId(),
            (int) $item->getPosition(),
            null === $item->getProductId() ? null : (int) $item->getProductId(),
            null === $item->getProductSaleElementsId() ? null : (int) $item->getProductSaleElementsId(),
            $item->getProductRef(),
            $item->getProductSaleElementsRef(),
            (string) $item->getTitle(),
            $quantity,
            $frozen,
            $taxed,
            OrderApprovalAmount::multiply($taxed, $quantity),
            $current,
            null === $current ? null : OrderApprovalAmount::subtract($current, $frozen),
            $availability,
        );
    }

    /**
     * @param list<OrderApprovalRequestItem> $items
     *
     * @return array<int, float|null> the units the shop can supply, by line; null, or no answer, when nothing limits them
     */
    private function availableOf(array $items, OrderApprovalRequest $request, ?ConnectionInterface $connection): array
    {
        $current = $this->saleUnitContext->getSaleUnit();
        $saleUnit = $request->getSaleUnit($connection);
        // The cart of a unit turned off since is ordered on the shop.
        $saleUnit = true === $saleUnit?->getActive() ? $saleUnit : null;
        // The stock and the settings of the shop are read on the sale unit of the context.
        $this->saleUnitContext->setSaleUnit($saleUnit);

        try {
            if (!ConfigQuery::checkAvailableStock()) {
                return [];
            }

            $saleElements = [];

            foreach (ProductSaleElementsQuery::create()
                ->filterById(array_map(static fn (OrderApprovalRequestItem $item): int => (int) $item->getProductSaleElementsId(), $items), Criteria::IN)
                ->joinWithProduct()
                ->find($connection) as $one) {
                $saleElements[(int) $one->getId()] = $one;
            }

            $bundles = [];
            $lineSaleElements = [];

            foreach ($items as $item) {
                $one = $saleElements[(int) $item->getProductSaleElementsId()] ?? null;

                if (null === $one) {
                    continue;
                }

                $composition = (string) $item->getBundleComposition();

                if ('' !== $composition) {
                    $bundles[(int) $item->getId()] = [$one, BundleComposition::fromJson($composition)];
                } elseif (1 !== (int) $one->getProduct()->getVirtual()) {
                    $lineSaleElements[(int) $item->getId()] = $one;
                }
            }

            $sellable = $this->sellableStock->forMany($lineSaleElements, null === $saleUnit ? null : (int) $saleUnit->getId());

            return array_map(static fn (ProductSaleElements $one): ?float => $sellable[(int) $one->getId()] ?? null, $lineSaleElements)
                + $this->cartLineAvailability->forBundleLines($bundles);
        } finally {
            $this->saleUnitContext->setSaleUnit($current);
        }
    }

    /**
     * The sale elements as the catalog holds them now, with the price (the promotional one when
     * the sale element is on promotion) in the currency of the request: the price of that
     * currency when one is written for it, the price of the default currency at its rate otherwise.
     *
     * @param list<int> $pseIds
     *
     * @return array<int, array{visible: bool, price: string|null}>
     */
    private function catalogOf(array $pseIds, int $currencyId, ?ConnectionInterface $connection): array
    {
        if ([] === $pseIds) {
            return [];
        }

        $connection ??= Propel::getConnection(OrderApprovalRequestTableMap::DATABASE_NAME);
        $default = Currency::getDefaultCurrency();
        $defaultId = (int) $default->getId();
        $rate = (float) (CurrencyQuery::create()->findPk($currencyId)?->getRate() ?? 1.0);

        $placeholders = implode(', ', array_fill(0, \count($pseIds), '?'));
        $statement = $connection->prepare(
            'SELECT pse.id, pse.promo, product.visible, pp.currency_id, pp.price, pp.promo_price, pp.from_default_currency
            FROM product_sale_elements AS pse
            INNER JOIN product ON product.id = pse.product_id
            LEFT JOIN product_price AS pp ON pp.product_sale_elements_id = pse.id AND pp.currency_id IN (?, ?)
            WHERE pse.id IN ('.$placeholders.')',
        );
        $statement->execute([$currencyId, $defaultId, ...$pseIds]);

        $catalog = [];
        $prices = [];

        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $pseId = (int) $row['id'];
            $catalog[$pseId] ??= [
                'visible' => 1 === (int) $row['visible'],
                'price' => null,
            ];

            if (null !== $row['currency_id']) {
                $prices[$pseId][(int) $row['currency_id']] = [
                    1 === (int) $row['promo'] ? (string) $row['promo_price'] : (string) $row['price'],
                    1 === (int) $row['from_default_currency'],
                ];
            }
        }

        foreach ($catalog as $pseId => $line) {
            $own = $prices[$pseId][$currencyId] ?? null;
            $fromDefault = $prices[$pseId][$defaultId] ?? null;

            if (null !== $own && (!$own[1] || $currencyId === $defaultId)) {
                $catalog[$pseId]['price'] = OrderApprovalAmount::normalize($own[0]);
            } elseif (null !== $fromDefault) {
                $catalog[$pseId]['price'] = OrderApprovalAmount::multiply(OrderApprovalAmount::normalize($fromDefault[0]), $rate);
            }
        }

        return $catalog;
    }
}
