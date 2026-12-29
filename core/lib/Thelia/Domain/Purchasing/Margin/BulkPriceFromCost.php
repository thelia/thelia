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

namespace Thelia\Domain\Purchasing\Margin;

use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\ProductSaleElement\ProductSaleElementUpdateEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Catalog\Bundle\BundleComposition;
use Thelia\Domain\Catalog\Bundle\BundleCompositionResolver;
use Thelia\Domain\Catalog\Bundle\BundleItemRepository;
use Thelia\Domain\Catalog\Bundle\BundlePriceMode;
use Thelia\Domain\Purchasing\Cost\ReferenceCostProvider;
use Thelia\Model\Currency;
use Thelia\Model\Map\ProductSaleElementsTableMap;
use Thelia\Model\ProductPrice;
use Thelia\Model\ProductPriceQuery;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsQuery;

/**
 * Sets the selling prices of a selection of products from their cost, in two steps: a preview
 * that writes nothing, then the application of it. Only the default currency is priced (the
 * others keep following their own rule), the promotion price is never touched, and a
 * combination without a known cost is left alone, never priced from a cost of zero. A bundle
 * has no cost of its own: its combinations are priced from the sum of the costs of the
 * components of its default composition, and left alone without a resolver of compositions. A
 * bundle whose price is computed from its components is left alone: it sells at that price.
 *
 * Each price is written by the event of the price update of a combination, so the modules
 * that listen to it see the change as they see one made by hand; all of them in a single
 * transaction, so a refused write leaves every price as it was.
 */
final readonly class BulkPriceFromCost
{
    public function __construct(
        private ReferenceCostProvider $costs,
        private EventDispatcherInterface $dispatcher,
        private ?BundleCompositionResolver $bundles = null,
        private BundleItemRepository $bundleItems = new BundleItemRepository(),
    ) {
    }

    /**
     * @param list<int> $productIds
     *
     * @throws \Thelia\Domain\Purchasing\Exception\InvalidPriceTargetException when a price cannot be computed
     */
    public function preview(array $productIds, PriceTarget $target): BulkPricePreview
    {
        $productIds = array_values(array_unique(array_map(intval(...), $productIds)));

        if ([] === $productIds) {
            return new BulkPricePreview($target, [], []);
        }

        $saleElements = ProductSaleElementsQuery::create()
            ->filterByProductId($productIds, Criteria::IN)
            ->joinWithProduct()
            ->orderByProductId()
            ->orderById()
            ->find();

        $ids = array_map(static fn (ProductSaleElements $row): int => (int) $row->getId(), iterator_to_array($saleElements));
        $costs = $this->costs->forSaleElements($ids);
        $bundleCosts = $this->bundleCosts(array_values(array_unique(array_map(
            static fn (ProductSaleElements $row): int => (int) $row->getProductId(),
            array_filter(iterator_to_array($saleElements), static fn (ProductSaleElements $row): bool => (bool) $row->getProduct()->getIsBundle()),
        ))));
        $prices = $this->pricesOf($ids);

        $lines = [];
        $skipped = [];

        foreach ($saleElements as $row) {
            $id = (int) $row->getId();
            $product = $row->getProduct();

            if ($product->getIsBundle() && BundlePriceMode::Computed->value === $product->getBundlePriceMode()) {
                $skipped[] = new BulkPriceSkippedLine((int) $product->getId(), (string) $product->getRef(), $id, (string) $row->getRef(), BulkPriceSkippedLine::REASON_COMPUTED_PRICE);

                continue;
            }

            $cost = $product->getIsBundle() ? $bundleCosts[(int) $product->getId()] ?? null : $costs[$id] ?? null;

            if (null === $cost) {
                $skipped[] = new BulkPriceSkippedLine((int) $product->getId(), (string) $product->getRef(), $id, (string) $row->getRef());

                continue;
            }

            // A cost of zero is a cost, but a price computed from it would be zero: left aside too.
            if (0 === MarginDecimal::toMicro($cost)) {
                $skipped[] = new BulkPriceSkippedLine((int) $product->getId(), (string) $product->getRef(), $id, (string) $row->getRef(), BulkPriceSkippedLine::REASON_ZERO_COST);

                continue;
            }

            $newPrice = $target->priceFor($cost);
            $current = $prices[$id] ?? null;
            $oldPrice = null === $current ? null : MarginDecimal::fromMicro(MarginDecimal::toMicro((string) $current->getPrice()));
            $salePrice = $row->getPromo() && null !== $current ? MarginDecimal::fromMicro(MarginDecimal::toMicro((string) $current->getPromoPrice())) : null;

            $lines[] = new BulkPricePreviewLine(
                (int) $product->getId(),
                (string) $product->getRef(),
                $id,
                (string) $row->getRef(),
                $cost,
                $oldPrice,
                $newPrice,
                PriceFromCost::isBelowCost($newPrice, $cost),
                $salePrice,
                null !== $salePrice && PriceFromCost::isBelowCost($salePrice, $cost),
            );
        }

        return new BulkPricePreview($target, $lines, $skipped);
    }

    /**
     * Writes the prices of the preview that really change, all or none.
     *
     * @return int the number of combinations repriced
     *
     * @throws \Throwable what a write or a listener refused, once everything is rolled back
     */
    public function apply(BulkPricePreview $preview): int
    {
        $changes = $preview->changes();

        if ([] === $changes) {
            return 0;
        }

        $currency = Currency::getDefaultCurrency();
        $connection = Propel::getWriteConnection(ProductSaleElementsTableMap::DATABASE_NAME);
        $connection->beginTransaction();

        try {
            foreach ($changes as $line) {
                $this->write($line, $currency, $connection);
            }

            $connection->commit();
        } catch (\Throwable $exception) {
            $connection->rollBack();

            throw $exception;
        }

        return \count($changes);
    }

    private function write(BulkPricePreviewLine $line, Currency $currency, ConnectionInterface $connection): void
    {
        // The update writes back the stock the event carries: it is read held (SELECT … FOR UPDATE)
        // until the commit, from the database rather than from the memory of Propel, so a sale paid
        // meanwhile waits for the prices instead of being put back in stock by them.
        ProductSaleElementsTableMap::removeInstanceFromPool($line->saleElementsId);
        $row = ProductSaleElementsQuery::create()->filterById($line->saleElementsId)->lockForUpdate()->findOne($connection)
            ?? throw new \RuntimeException(\sprintf('The combination %d no longer exists.', $line->saleElementsId));
        $current = ProductPriceQuery::create()
            ->filterByProductSaleElementsId($line->saleElementsId)
            ->filterByCurrencyId($currency->getId())
            ->findOne();
        $product = $row->getProduct();

        // The event carries every field of the combination and the update writes them all: it
        // starts from the stored values and changes the price only. The event takes the price as
        // a float: the decimal computed to the cent goes through it unchanged at any shop price.
        $event = (new ProductSaleElementUpdateEvent($product, $line->saleElementsId))
            ->setReference((string) $row->getRef())
            ->setPrice((float) $line->newPrice)
            ->setCurrencyId((int) $currency->getId())
            ->setWeight((float) $row->getWeight())
            ->setQuantity((float) $row->getQuantity())
            ->setSalePrice(null === $current ? 0.0 : (float) $current->getPromoPrice())
            ->setOnsale($row->getPromo() ? 1 : 0)
            ->setIsnew($row->getNewness() ? 1 : 0)
            ->setIsdefault((bool) $row->getIsDefault())
            ->setEanCode($row->getEanCode())
            ->setTaxRuleId((int) $product->getTaxRuleId())
            ->setFromDefaultCurrency(0);

        $this->dispatcher->dispatch($event, TheliaEvents::PRODUCT_UPDATE_PRODUCT_SALE_ELEMENT);
    }

    /**
     * The cost of each bundle, the same for all its combinations: the sum of the costs of the
     * components of its default composition, as an order of it would freeze it. Unknown as soon
     * as one component has none, or when the composition cannot be resolved.
     *
     * @param list<int> $bundleProductIds
     *
     * @return array<int, string|null> by bundle product id
     */
    private function bundleCosts(array $bundleProductIds): array
    {
        if ([] === $bundleProductIds || null === $this->bundles) {
            return array_fill_keys($bundleProductIds, null);
        }

        $compositions = $this->bundles->resolveMany(array_combine(
            $bundleProductIds,
            array_map(static fn (int $bundleProductId): array => [$bundleProductId, null], $bundleProductIds),
        ));
        $items = $this->bundleItems->forBundles($bundleProductIds);
        $costs = [];

        foreach ($bundleProductIds as $bundleProductId) {
            $composition = $compositions[$bundleProductId] ?? null;
            $quantities = [];

            if ($composition instanceof BundleComposition) {
                foreach ($items[$bundleProductId] ?? [] as $item) {
                    $quantity = (float) $composition->quantityOf((int) $item->getId());

                    if ($quantity > 0 && null !== $item->getProductSaleElementsId()) {
                        $saleElementsId = (int) $item->getProductSaleElementsId();
                        $quantities[$saleElementsId] = ($quantities[$saleElementsId] ?? 0.0) + $quantity;
                    }
                }
            }

            $costs[$bundleProductId] = $this->costs->forComposition($quantities);
        }

        return $costs;
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, ProductPrice> the price in the default currency, by combination id
     */
    private function pricesOf(array $ids): array
    {
        $prices = [];

        foreach (ProductPriceQuery::create()
            ->filterByProductSaleElementsId($ids, Criteria::IN)
            ->filterByCurrencyId(Currency::getDefaultCurrency()->getId())
            ->find() as $price) {
            $prices[(int) $price->getProductSaleElementsId()] = $price;
        }

        return $prices;
    }
}
