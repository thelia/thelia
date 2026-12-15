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

/**
 * An item that covers more days of forecast sales than the overstock report allows.
 */
final readonly class OverstockRow
{
    /**
     * @param float                    $stock        the general stock of the item
     * @param float                    $expected     what the sent supplier orders still expect, drafts left out
     * @param float                    $inDraft      what the supplier order drafts hold, not counted in the expected quantity
     * @param float                    $perDay       the sales forecast per day, always above zero
     * @param float                    $coverageDays the days of forecast sales the stock plus what is expected covers
     * @param float                    $surplus      the quantity beyond the days allowed, always above zero
     * @param string|null              $cost         the reference cost of one unit, excluding taxes, scale 6; null when unknown
     * @param string|null              $surplusValue the surplus at that cost, scale 6; null when the cost is unknown, never zero then
     * @param list<OverstockOpenOrder> $openOrders
     */
    public function __construct(
        public int $productSaleElementsId,
        public int $productId,
        public string $reference,
        public ?string $title,
        public float $stock,
        public float $expected,
        public float $inDraft,
        public float $perDay,
        public float $coverageDays,
        public float $surplus,
        public ?string $cost,
        public ?string $surplusValue,
        public array $openOrders,
    ) {
    }
}
