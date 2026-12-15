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

namespace Thelia\Domain\Purchasing\Replenishment;

use Propel\Runtime\Propel;
use Thelia\Domain\Purchasing\Cost\ReferenceCostProvider;
use Thelia\Domain\Purchasing\Forecast\SalesForecastInterface;
use Thelia\Domain\Purchasing\Margin\MarginDecimal;
use Thelia\Domain\Purchasing\SupplierOrder\ExpectedQuantityReader;
use Thelia\Domain\Purchasing\SupplierOrder\OpenSupplierOrderReader;
use Thelia\Model\LangQuery;
use Thelia\Model\Map\ProductI18nTableMap;

/**
 * The items the shop holds more of than it sells, computed when asked.
 *
 * An item is listed when its stock, plus what the sent supplier orders still expect, covers more
 * days of forecast sales than the days allowed. Coverage is that quantity over the forecast per
 * day; the surplus is what exceeds the forecast sales of the days allowed, rounded down to the unit the stock is counted in; its value is the surplus
 * at the reference cost, or unknown (null, never zero) when the item has no cost. An item with no
 * forecast sales is never listed: it is a dormant item, not an overstocked one, and dividing by its
 * forecast would give an endless coverage. The forecast is the one the shop chose, read over the
 * days allowed, once for all the items; the drafts of supplier orders are not ordered yet and
 * count for nothing.
 *
 * The largest value of surplus comes first, the items without a known value after them.
 */
final readonly class OverstockCalculator
{
    private const int BATCH = 5000;

    /** The days of the forecast read: a year, the span the seasonal forecast can look back on. */
    private const int LONGEST_HORIZON = 365;

    public function __construct(
        private OverstockCandidateReader $candidates,
        private ExpectedQuantityReader $expectedQuantities,
        private OpenSupplierOrderReader $openOrders,
        private SalesForecastInterface $forecast,
        private ReferenceCostProvider $costs,
    ) {
    }

    /**
     * @param int            $coverageDays the days of forecast sales an item may cover, 1 or more
     * @param list<int>|null $saleUnitIds  only the items sold on these sale units, null for all of them; the stock and the forecast stay those of the whole shop
     * @param string|null    $locale       the language of the titles, the default language of the shop when null or without title
     *
     * @return list<OverstockRow>
     */
    public function compute(int $coverageDays, ?array $saleUnitIds = null, ?string $locale = null, ?\DateTimeImmutable $today = null): array
    {
        $coverageDays = max(1, $coverageDays);
        $today = ($today ?? new \DateTimeImmutable())->setTime(0, 0);
        $candidates = [];

        foreach ($this->candidates->candidates($saleUnitIds) as $candidate) {
            $candidates[$candidate['id']] = $candidate;
        }

        if ([] === $candidates) {
            return [];
        }

        // Only the sales per day count here. The seasonal forecast reads the same days a year earlier: past a year they are
        // days still to come, which sold nothing, and the daily rate would shrink with the horizon.
        $forecasts = $this->forecast->forecast(array_fill_keys(array_keys($candidates), min($coverageDays, self::LONGEST_HORIZON)), $today);
        $selling = array_keys(array_filter($forecasts, static fn ($forecast): bool => $forecast->perDay > 0.0));
        $expected = [];

        foreach (array_chunk($selling, self::BATCH) as $batch) {
            $expected += $this->expectedQuantities->forSaleElements($batch);
        }

        $listed = [];

        foreach ($selling as $id) {
            $perDay = $forecasts[$id]->perDay;
            $ordered = ($expected[$id] ?? null)?->ordered() ?? 0.0;
            $available = $candidates[$id]['stock'] + $ordered;
            $surplus = self::roundedDown($available - $perDay * $coverageDays, $candidates[$id]['decimals']);

            if ($available <= ExpectedQuantityReader::NOTHING || $surplus <= ExpectedQuantityReader::NOTHING) {
                continue;
            }

            $listed[$id] = ['ordered' => $ordered, 'inDraft' => $expected[$id]->inDraft ?? 0.0, 'perDay' => $perDay, 'coverage' => $available / $perDay, 'surplus' => $surplus];
        }

        return $this->rows($candidates, $listed, $locale);
    }

    /**
     * The surplus in whole units of the stock, rounded down: an item sold by the piece has a surplus in
     * pieces, one sold by weight keeps the decimals its stock is counted in. A surplus under one unit is none.
     */
    private static function roundedDown(float $surplus, int $decimals): float
    {
        $scale = 10 ** $decimals;

        return floor(round($surplus * $scale, 6)) / $scale;
    }

    /**
     * @param array<int, array{id: int, productId: int, reference: string, stock: float, decimals: int}>        $candidates
     * @param array<int, array{ordered: float, inDraft: float, perDay: float, coverage: float, surplus: float}> $listed
     *
     * @return list<OverstockRow>
     */
    private function rows(array $candidates, array $listed, ?string $locale): array
    {
        $ids = array_keys($listed);
        $costs = [];
        $orders = [];

        foreach (array_chunk($ids, self::BATCH) as $batch) {
            $costs += $this->costs->forSaleElements($batch);
            $orders += $this->openOrders->forSaleElements($batch);
        }

        $titles = $this->titles(array_values(array_unique(array_map(static fn (int $id): int => $candidates[$id]['productId'], $ids))), $locale);
        $rows = [];

        foreach ($listed as $id => $figures) {
            $candidate = $candidates[$id];
            $cost = $costs[$id] ?? null;

            $rows[] = new OverstockRow(
                $id,
                $candidate['productId'],
                $candidate['reference'],
                $titles[$candidate['productId']] ?? null,
                $candidate['stock'],
                $figures['ordered'],
                $figures['inDraft'],
                $figures['perDay'],
                $figures['coverage'],
                $figures['surplus'],
                $cost,
                null === $cost ? null : MarginDecimal::fromMicro((int) round(MarginDecimal::toMicro($cost) * $figures['surplus'])),
                $orders[$id] ?? [],
            );
        }

        usort($rows, static function (OverstockRow $a, OverstockRow $b): int {
            if (null === $a->surplusValue || null === $b->surplusValue) {
                return (null === $a->surplusValue) <=> (null === $b->surplusValue) ?: $b->coverageDays <=> $a->coverageDays ?: $a->productSaleElementsId <=> $b->productSaleElementsId;
            }

            return MarginDecimal::toMicro($b->surplusValue) <=> MarginDecimal::toMicro($a->surplusValue) ?: $a->productSaleElementsId <=> $b->productSaleElementsId;
        });

        return $rows;
    }

    /**
     * @param list<int> $productIds
     *
     * @return array<int, string> the title of each product in the language, else in the default language of the shop
     */
    private function titles(array $productIds, ?string $locale): array
    {
        $locales = array_values(array_unique(array_filter([$locale, LangQuery::create()->findOneByByDefault(1)?->getLocale()])));

        if ([] === $productIds || [] === $locales) {
            return [];
        }

        $titles = [];
        $connection = Propel::getServiceContainer()->getReadConnection(ProductI18nTableMap::DATABASE_NAME);

        foreach (array_chunk($productIds, self::BATCH) as $batch) {
            $statement = $connection->prepare(\sprintf(
                "SELECT `id`, `locale`, `title` FROM `product_i18n` WHERE `id` IN (%s) AND `locale` IN (%s) AND `title` IS NOT NULL AND `title` <> ''",
                implode(', ', array_map(intval(...), $batch)),
                implode(', ', array_map(static fn (string $one): string => "'".addslashes($one)."'", $locales)),
            ));
            $statement->execute();
            $found = [];

            /** @var array{0: int|string, 1: string, 2: string} $row */
            foreach ($statement->fetchAll(\PDO::FETCH_NUM) as $row) {
                $found[(int) $row[0]][$row[1]] = $row[2];
            }

            foreach ($found as $productId => $byLocale) {
                foreach ($locales as $one) {
                    if (isset($byLocale[$one])) {
                        $titles[$productId] = $byLocale[$one];

                        break;
                    }
                }
            }
        }

        return $titles;
    }
}
