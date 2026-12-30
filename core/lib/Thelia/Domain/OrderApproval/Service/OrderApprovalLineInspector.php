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
use Thelia\Domain\Cart\Bundle\CartLineAvailability;
use Thelia\Domain\Cart\Service\CartLinePricer;
use Thelia\Domain\Catalog\Bundle\BundleComposition;
use Thelia\Domain\Catalog\Stock\SellableStock;
use Thelia\Domain\OrderApproval\DTO\OrderApprovalLineView;
use Thelia\Domain\Pricing\OrderLineRounding;
use Thelia\Domain\SaleUnit\SaleUnitContext;
use Thelia\Model\CartItem;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Currency;
use Thelia\Model\CurrencyQuery;
use Thelia\Model\OrderApprovalRequest;
use Thelia\Model\OrderApprovalRequestItem;
use Thelia\Model\OrderApprovalRequestItemQuery;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsQuery;

/**
 * The frozen lines of a request, set against the shop as it is now: what the buyer of the request
 * would pay for each today (the gap an approver sees before deciding), and whether it can still be
 * ordered — the sale element still exists, its product is still shown, and, when the shop checks
 * its stock, enough of it is left.
 *
 * The price of today is the one the cart would give the buyer, not the catalog price: it follows
 * their price list, the discounts of their group and of their account, the composition of a bundle
 * and what a module adds. A line nothing prices again (the line of a quote, an offered line) keeps
 * the price it was frozen at.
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
        private CartLinePricer $cartLinePricer,
    ) {
    }

    /**
     * @return list<OrderApprovalLineView>
     */
    public function linesOf(OrderApprovalRequest $request, ?ConnectionInterface $connection = null): array
    {
        $items = [...OrderApprovalRequestItemQuery::create()
            ->filterByOrderApprovalRequestId((int) $request->getId())
            ->orderByPosition()
            ->orderById()
            ->find($connection)];

        $saleElements = $this->saleElementsOf($items, $connection);
        $currentSaleUnit = $this->saleUnitContext->getSaleUnit();
        $saleUnit = $request->getSaleUnit($connection);
        // The cart of a unit turned off since is ordered on the shop.
        $saleUnit = true === $saleUnit?->getActive() ? $saleUnit : null;
        // The prices, the stock and the settings of the shop are read on the sale unit of the context.
        $this->saleUnitContext->setSaleUnit($saleUnit);

        try {
            $prices = $this->currentPricesOf($items, $saleElements, $request, $connection);
            $available = $this->availableOf($items, $saleElements, null === $saleUnit ? null : (int) $saleUnit->getId());
        } finally {
            $this->saleUnitContext->setSaleUnit($currentSaleUnit);
        }

        $lines = [];

        foreach ($items as $item) {
            $lines[] = $this->lineOf(
                $item,
                $saleElements[(int) $item->getProductSaleElementsId()] ?? null,
                $prices[(int) $item->getId()] ?? null,
                $available[(int) $item->getId()] ?? null,
            );
        }

        return $lines;
    }

    /**
     * @param string|null $current   what the buyer would pay today for one unit, null when nothing prices the line
     * @param float|null  $available the units the shop can supply, null for no limit
     */
    private function lineOf(OrderApprovalRequestItem $item, ?ProductSaleElements $saleElements, ?string $current, ?float $available): OrderApprovalLineView
    {
        $frozen = $this->frozenUnitPriceOf($item);
        $taxed = OrderApprovalAmount::normalize($item->getTaxedPrice());
        $quantity = (float) $item->getQuantity();
        // The total the order will charge for the line, so that the lines add up to the total of the request.
        $total = OrderLineRounding::inMode(ConfigQuery::getOrderRoundingMode(), false, false)->lineTotal(
            $quantity,
            (float) $frozen,
            OrderApprovalSubmitter::unitTaxes(json_decode((string) $item->getTaxes(), true) ?: [], 1 === (int) $item->getPromo()),
        );

        $availability = match (true) {
            null === $item->getProductSaleElementsId() || null === $saleElements => OrderApprovalLineView::DELETED,
            1 !== (int) $saleElements->getProduct()->getVisible() => OrderApprovalLineView::NOT_VISIBLE,
            null !== $available && $available < $quantity => OrderApprovalLineView::OUT_OF_STOCK,
            default => OrderApprovalLineView::AVAILABLE,
        };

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
            OrderApprovalAmount::fromFloat($total),
            $current,
            null === $current ? null : OrderApprovalAmount::subtract($current, $frozen),
            $availability,
        );
    }

    private function frozenUnitPriceOf(OrderApprovalRequestItem $item): string
    {
        return OrderApprovalAmount::normalize(1 === (int) $item->getPromo() ? $item->getPromoPrice() : $item->getPrice());
    }

    /**
     * @param list<OrderApprovalRequestItem> $items
     *
     * @return array<int, ProductSaleElements> the sale elements the lines name that still exist, with their product, by id
     */
    private function saleElementsOf(array $items, ?ConnectionInterface $connection): array
    {
        $ids = [];

        foreach ($items as $item) {
            if (null !== $item->getProductSaleElementsId()) {
                $ids[] = (int) $item->getProductSaleElementsId();
            }
        }

        if ([] === $ids) {
            return [];
        }

        $saleElements = [];

        foreach (ProductSaleElementsQuery::create()
            ->filterById(array_values(array_unique($ids)), Criteria::IN)
            ->joinWithProduct()
            ->find($connection) as $one) {
            $saleElements[(int) $one->getId()] = $one;
        }

        return $saleElements;
    }

    /**
     * What the buyer of the request would pay today for one unit of each line, without taxes, in the
     * currency of the request: the lines are priced together, as the lines of one cart, on copies
     * that belong to no cart and are never saved.
     *
     * @param list<OrderApprovalRequestItem>  $items
     * @param array<int, ProductSaleElements> $saleElements
     *
     * @return array<int, string> by line; a line nothing can price is absent
     */
    private function currentPricesOf(array $items, array $saleElements, OrderApprovalRequest $request, ?ConnectionInterface $connection): array
    {
        $prices = [];
        $copies = [];

        foreach ($items as $item) {
            if (!isset($saleElements[(int) $item->getProductSaleElementsId()])) {
                continue;
            }

            // Nothing prices these again: the quote settled one, the promotion that pays for it the other.
            if (null !== $item->getQuoteItemId() || 1 === (int) $item->getIsOffered()) {
                $prices[(int) $item->getId()] = $this->frozenUnitPriceOf($item);

                continue;
            }

            $copies[(int) $item->getId()] = (new CartItem())
                ->setProductId((int) $item->getProductId())
                ->setProductSaleElementsId((int) $item->getProductSaleElementsId())
                ->setQuantity((float) $item->getQuantity())
                ->setBundleComposition($item->getBundleComposition())
                ->setSubscriptionPlanId($item->getSubscriptionPlanId())
                ->setIsOffered(0);
        }

        $priced = [];
        $currency = CurrencyQuery::create()->findPk($request->getCurrencyId(), $connection) ?? Currency::getDefaultCurrency();

        // A line that is new is written whenever it has a price: the others have none.
        foreach ($this->cartLinePricer->price($copies, $currency, $request->getRequester($connection)) as $line) {
            $priced[spl_object_id($line)] = true;
        }

        foreach ($copies as $itemId => $copy) {
            if (isset($priced[spl_object_id($copy)])) {
                $prices[$itemId] = OrderApprovalAmount::normalize(1 === (int) $copy->getPromo() ? $copy->getPromoPrice() : $copy->getPrice());
            }
        }

        return $prices;
    }

    /**
     * @param list<OrderApprovalRequestItem>  $items
     * @param array<int, ProductSaleElements> $saleElements
     *
     * @return array<int, float|null> the units the shop can supply, by line; null, or no answer, when nothing limits them
     */
    private function availableOf(array $items, array $saleElements, ?int $saleUnitId): array
    {
        if (!ConfigQuery::checkAvailableStock()) {
            return [];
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

        $sellable = $this->sellableStock->forMany($lineSaleElements, $saleUnitId);

        return array_map(static fn (ProductSaleElements $one): ?float => $sellable[(int) $one->getId()] ?? null, $lineSaleElements)
            + $this->cartLineAvailability->forBundleLines($bundles);
    }
}
