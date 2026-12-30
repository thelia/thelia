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

namespace Thelia\Domain\Catalog\Bundle;

use Thelia\Domain\Catalog\Bundle\Exception\InvalidBundleCompositionException;
use Thelia\Domain\Catalog\Quantity\QuantityPolicy;
use Thelia\Domain\Catalog\Quantity\QuantityRefusedException;
use Thelia\Domain\Catalog\Quantity\UnreadableQuantityException;
use Thelia\Model\ConfigQuery;
use Thelia\Model\ProductBundleItem;

/**
 * Turns what a caller proposes for a bundle into the composition the bundle will hold, or
 * refuses it. The caller says which components and how many; what they cost, and whether
 * they exist, is read from the catalogue here and nowhere else.
 *
 * The bounds of an item: a quantity is allowed between its minimum and its maximum, each of
 * them its fixed quantity when not set. A required item is always in, so its quantity is at
 * least one bound above zero; an optional item may also be left out (quantity zero).
 *
 * A quantity chosen carries no more decimals than its component is sold with, except for the
 * quantities an older item itself holds (its fixed quantity and its bounds).
 *
 * The default composition holds every required item at its quantity, and every optional item
 * at its minimum when that is above zero, out otherwise; an optional item that cannot be sold,
 * or whose stock cannot supply that minimum in a shop that checks its stock, is out of it even
 * then, so that one offline housse or one lock out of stock does not make the bundle unsellable.
 *
 * A bundle with nothing in its composition has nothing to sell and is refused, whatever the
 * shop does with its stock. A component the visitor may not see (a private drop, a rule of a
 * module: ProductVisibility) cannot be bought through a public bundle either: it makes a
 * bundle that requires it unsellable for that visitor.
 */
final readonly class BundleCompositionResolver
{
    public function __construct(
        private BundleItemRepository $bundleItemRepository,
        private BundleComponentReader $bundleComponentReader,
        private QuantityPolicy $quantityPolicy = new QuantityPolicy(),
    ) {
    }

    /**
     * @param BundleComposition|null $proposed null for the default composition
     *
     * @throws InvalidBundleCompositionException the composition cannot be held by the bundle
     */
    public function resolve(int $bundleProductId, ?BundleComposition $proposed = null): BundleComposition
    {
        $verdict = $this->resolveMany([[$bundleProductId, $proposed]])[0];

        if ($verdict instanceof InvalidBundleCompositionException) {
            throw $verdict;
        }

        return $verdict;
    }

    /**
     * The same judgement for several compositions at once, the catalogue read once for all of them:
     * the items of every bundle, the components they name and what the visitor may not see.
     *
     * A refusal is returned, never thrown, so that the caller sees the verdict of every request and
     * not only of the first one that fails.
     *
     * @param array<int|string, array{0: int, 1: BundleComposition|null}> $requests bundle product id and proposed
     *                                                                              composition (null for the default one), by the key the caller wants the answer under
     *
     * @return array<int|string, BundleComposition|InvalidBundleCompositionException> the same keys
     */
    public function resolveMany(array $requests): array
    {
        if ([] === $requests) {
            return [];
        }

        $bundleProductIds = array_values(array_unique(array_map(static fn (array $request): int => $request[0], $requests)));
        $areBundles = array_fill_keys($this->bundleItemRepository->bundleProductIds($bundleProductIds), true);
        $itemsByBundle = $this->bundleItemRepository->forBundles(array_keys($areBundles));
        $saleElementsIds = [];

        foreach ($itemsByBundle as $items) {
            foreach ($items as $item) {
                $saleElementsIds[] = $item->getProductSaleElementsId();
            }
        }

        $components = $this->bundleComponentReader->read($saleElementsIds);
        $hidden = array_fill_keys($this->bundleComponentReader->hiddenFromVisitor($saleElementsIds), true);

        $verdicts = [];

        foreach ($requests as $key => [$bundleProductId, $proposed]) {
            try {
                $verdicts[$key] = isset($areBundles[$bundleProductId])
                    ? $this->judge($bundleProductId, $itemsByBundle[$bundleProductId] ?? [], $proposed, $components, $hidden)
                    : throw InvalidBundleCompositionException::notABundle($bundleProductId);
            } catch (InvalidBundleCompositionException $refusal) {
                $verdicts[$key] = $refusal;
            }
        }

        return $verdicts;
    }

    /**
     * @param list<ProductBundleItem>     $items
     * @param array<int, BundleComponent> $components
     * @param array<int, true>            $hidden
     *
     * @throws InvalidBundleCompositionException
     */
    private function judge(int $bundleProductId, array $items, ?BundleComposition $proposed, array $components, array $hidden): BundleComposition
    {
        if (null === $proposed) {
            $effective = self::defaultComposition($items, $components, $hidden);
        } else {
            $effective = $this->validate($bundleProductId, $items, $proposed, $components);
        }

        if ($effective->isEmpty()) {
            throw InvalidBundleCompositionException::bundleHoldsNothing($bundleProductId);
        }

        $this->assertSellable($items, $effective, $components, $hidden);

        return $effective;
    }

    /**
     * Without any read of the catalogue: the items alone settle it. An optional item at a
     * minimum above zero is in, unless the caller, which has read the catalogue, hands over
     * the components and this one cannot be sold (or the visitor may not see it), or, not
     * being virtual, has less in stock than that minimum while the shop checks its stock.
     *
     * @param list<ProductBundleItem>          $items
     * @param array<int, BundleComponent>|null $components the components the items name, by sale element id; null when the caller has not read them
     * @param array<int, true>                 $hidden     the sale elements the visitor may not see, by id
     */
    public static function defaultComposition(array $items, ?array $components = null, array $hidden = []): BundleComposition
    {
        $lines = [];

        foreach ($items as $item) {
            $micro = $item->getRequired()
                ? BundleDecimal::toMicro((string) $item->getQuantity())
                : (null === $item->getMinQuantity() ? 0 : BundleDecimal::toMicro((string) $item->getMinQuantity()));

            $saleElementsId = (int) $item->getProductSaleElementsId();

            if (!$item->getRequired() && null !== $components && 0 !== $micro && !self::canSupply($components[$saleElementsId] ?? null, $micro, isset($hidden[$saleElementsId]))) {
                $micro = 0;
            }

            $lines[] = ['bundleItemId' => (int) $item->getId(), 'quantity' => BundleDecimal::fromMicro($micro)];
        }

        return BundleComposition::fromArray($lines);
    }

    private static function canSupply(?BundleComponent $component, int $micro, bool $hidden): bool
    {
        if (null === $component || !$component->sellable || $hidden) {
            return false;
        }

        return $component->virtual
            || $component->unlimited
            || !ConfigQuery::checkAvailableStock()
            || (int) round(max(0.0, $component->availableQuantity) * BundleDecimal::SCALE) >= $micro;
    }

    /**
     * @param list<ProductBundleItem>     $items
     * @param array<int, BundleComponent> $components
     */
    private function validate(int $bundleProductId, array $items, BundleComposition $proposed, array $components): BundleComposition
    {
        $itemsById = [];

        foreach ($items as $item) {
            $itemsById[(int) $item->getId()] = $item;
        }

        foreach ($proposed->lines as $line) {
            if (!isset($itemsById[$line->bundleItemId])) {
                throw InvalidBundleCompositionException::unknownItem($line->bundleItemId, $bundleProductId);
            }
        }

        $lines = [];

        foreach ($itemsById as $itemId => $item) {
            $chosen = BundleDecimal::toMicro($proposed->quantityOf($itemId));
            $lowest = BundleDecimal::toMicro((string) ($item->getMinQuantity() ?? $item->getQuantity()));
            $highest = BundleDecimal::toMicro((string) ($item->getMaxQuantity() ?? $item->getQuantity()));

            if (0 === $chosen) {
                if ($item->getRequired()) {
                    throw InvalidBundleCompositionException::requiredItemMissing($itemId);
                }

                continue;
            }

            if ($chosen < $lowest || $chosen > $highest) {
                throw InvalidBundleCompositionException::quantityOutOfBounds($itemId, BundleDecimal::fromMicro($chosen), BundleDecimal::fromMicro($lowest), BundleDecimal::fromMicro($highest));
            }

            $component = $components[(int) $item->getProductSaleElementsId()] ?? null;

            // A component that is gone is refused with those that cannot be sold.
            if (null !== $component) {
                $this->assertFits($itemId, $chosen, $component, (string) $item->getQuantity(), BundleDecimal::fromMicro($lowest), BundleDecimal::fromMicro($highest));
            }

            $lines[] = ['bundleItemId' => $itemId, 'quantity' => BundleDecimal::fromMicro($chosen)];
        }

        return BundleComposition::fromArray($lines);
    }

    private function assertFits(int $bundleItemId, int $chosenMicro, BundleComponent $component, string ...$held): void
    {
        try {
            $this->quantityPolicy->assertLineFits((float) BundleDecimal::fromMicro($chosenMicro), $component->quantityDecimals, ...array_map(floatval(...), $held));
        } catch (QuantityRefusedException|UnreadableQuantityException $refusal) {
            throw InvalidBundleCompositionException::quantityDoesNotFit($bundleItemId, $refusal);
        }
    }

    /**
     * @param list<ProductBundleItem>     $items
     * @param array<int, BundleComponent> $components
     * @param array<int, true>            $hidden
     */
    private function assertSellable(array $items, BundleComposition $effective, array $components, array $hidden): void
    {
        foreach ($items as $item) {
            if ('0' === $effective->quantityOf((int) $item->getId())) {
                continue;
            }

            $saleElementsId = $item->getProductSaleElementsId();

            if (null === $saleElementsId || !($components[$saleElementsId]->sellable ?? false) || isset($hidden[$saleElementsId])) {
                throw InvalidBundleCompositionException::componentNotSellable((int) $item->getId());
            }
        }
    }
}
