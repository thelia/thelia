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

namespace Thelia\Domain\Purchasing\Forecast;

/**
 * What SoldQuantityReader read: the quantities sold by product sale element, over each period
 * asked and day by day over the period asked so.
 */
final readonly class SoldQuantities
{
    /**
     * @param array<int, array<string, float>> $byPeriod by product sale element, then by period name
     * @param array<int, array<int, float>>    $byDay    by product sale element, then by day from the first of the period read day by day (0)
     */
    public function __construct(
        private array $byPeriod,
        private array $byDay,
    ) {
    }

    public function in(int $productSaleElementsId, string $period): float
    {
        return $this->byPeriod[$productSaleElementsId][$period] ?? 0.0;
    }

    /** The quantity sold over the first $days days of the period read day by day. */
    public function overFirstDays(int $productSaleElementsId, int $days): float
    {
        $sold = 0.0;

        foreach ($this->byDay[$productSaleElementsId] ?? [] as $day => $quantity) {
            if ($day < $days) {
                $sold += $quantity;
            }
        }

        return $sold;
    }
}
