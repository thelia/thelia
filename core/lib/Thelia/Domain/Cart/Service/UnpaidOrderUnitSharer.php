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

namespace Thelia\Domain\Cart\Service;

use Thelia\Domain\Catalog\Bundle\BundleCatalogState;
use Thelia\Domain\Catalog\Bundle\BundleComposition;
use Thelia\Domain\Catalog\Bundle\BundleItemRepository;
use Thelia\Domain\Order\Service\UnpaidOrderStock;
use Thelia\Model\Cart;
use Thelia\Model\CartItemQuery;

/**
 * Shares the units the unpaid order of a cart took between the lines of that cart, the components of
 * its packs included: a unit a pack of the cart uses is not lent to the product bought alone, nor the
 * other way round. The payment replaces the order by one that asks for all the lines together: lent
 * twice, the unit would have the new order refused once the old one is cancelled.
 *
 * A cart without an unpaid order has nothing to share, and keeps the checks it had.
 */
final readonly class UnpaidOrderUnitSharer
{
    /** The line the quantity is asked for is not written yet: every line of the cart is another one. */
    public const int NEW_LINE = 0;

    public function __construct(
        private UnpaidOrderStock $unpaidOrderStock,
        private BundleCatalogState $bundleCatalogState,
        private BundleItemRepository $bundleItemRepository,
    ) {
    }

    /**
     * What to add to the stock for a line: the units the unpaid order took, less those the other lines
     * use. Below zero when they use more than the order took: they draw on the stock left too.
     *
     * The order is read when the stock does not cover the line, or when it covers a line that shares
     * the stock with a pack of the cart.
     *
     * @param int|null $lineId null when the quantity asked counts every line of the sale element: only the packs use other units
     * @param bool     $isPack whether the line asked for is a pack
     *
     * @return array<int, float> by sale element id; empty when the stock is to be read as it is
     */
    public function unitsFor(Cart $cart, bool $isCovered, ?int $lineId, bool $isPack = false): array
    {
        $unitsUsed = null;

        if ($isCovered) {
            if (!$this->bundleCatalogState->hasBundles()) {
                return [];
            }

            $unitsUsed = $this->unitsUsed($cart, $lineId, !$isPack);

            if ([] === $unitsUsed) {
                return [];
            }
        }

        $units = $this->unpaidOrderStock->takenFor($cart);

        return [] === $units ? [] : self::less($units, $unitsUsed ?? $this->unitsUsed($cart, $lineId));
    }

    /**
     * What the packs of the cart leave of the units its unpaid order took, for the lines that are not
     * packs.
     *
     * @param array<int, float> $taken by sale element id
     *
     * @return array<int, float> by sale element id, below zero as in {@see unitsFor()}
     */
    public function leftByThePacks(Cart $cart, array $taken): array
    {
        return [] === $taken ? [] : self::less($taken, $this->unitsUsed($cart, null));
    }

    /**
     * What to add to the stock for a gift the shop puts in the cart by itself: less the units every
     * other line uses, whether the cart has an unpaid order or not. The buyer cannot take a gift out,
     * so one the stock does not cover beside the other lines would have the order refused.
     *
     * @param bool $withTheUnpaidOrder add the units the unpaid order of the cart took
     *
     * @return array<int, float> by sale element id, below zero when the other lines draw on the stock
     */
    public function unitsForAGift(Cart $cart, int $lineId, bool $withTheUnpaidOrder): array
    {
        return self::less($withTheUnpaidOrder ? $this->unpaidOrderStock->takenFor($cart) : [], $this->unitsUsed($cart, $lineId));
    }

    /**
     * @param bool $onlyWithAPack answer nothing for a cart whose other lines hold no pack
     *
     * @return array<int, float> the units the other lines of the cart use, by sale element id
     */
    private function unitsUsed(Cart $cart, ?int $lineId, bool $onlyWithAPack = false): array
    {
        if (null === $lineId && !$this->bundleCatalogState->hasBundles()) {
            return [];
        }

        $lines = CartItemQuery::create()
            ->filterByCartId($cart->getId())
            ->select(['Id', 'ProductId', 'ProductSaleElementsId', 'Quantity', 'BundleComposition'])
            ->find()
            ->toArray();
        $lines = array_filter($lines, static fn (array $line): bool => (int) $line['Id'] !== $lineId);
        $packs = array_filter($lines, static fn (array $line): bool => null !== $line['BundleComposition']);

        if ($onlyWithAPack && [] === $packs) {
            return [];
        }

        $used = [];

        foreach (null === $lineId ? [] : array_diff_key($lines, $packs) as $line) {
            $id = (int) $line['ProductSaleElementsId'];
            $used[$id] = ($used[$id] ?? 0.0) + (float) $line['Quantity'];
        }

        $itemsByPack = $this->bundleItemRepository->forBundles(array_values(array_map(static fn (array $pack): int => (int) $pack['ProductId'], $packs)));

        foreach ($packs as $pack) {
            $composition = BundleComposition::fromJson((string) $pack['BundleComposition']);

            foreach ($itemsByPack[(int) $pack['ProductId']] ?? [] as $item) {
                $id = (int) $item->getProductSaleElementsId();
                $used[$id] = ($used[$id] ?? 0.0) + (float) $composition->quantityOf((int) $item->getId()) * (float) $pack['Quantity'];
            }
        }

        return array_filter($used);
    }

    /**
     * @param array<int, float> $units
     * @param array<int, float> $used
     *
     * @return array<int, float>
     */
    private static function less(array $units, array $used): array
    {
        foreach ($used as $id => $quantity) {
            $units[$id] = round(($units[$id] ?? 0.0) - $quantity, 6);
        }

        return $units;
    }
}
