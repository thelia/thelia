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

/**
 * The margin of an order, excluding taxes, in the default currency, postage left out.
 *
 * revenue and cost cover the lines whose cost is known only; a line without cost is left
 * out of them and counted apart, in revenueWithoutCost and linesWithoutCost. margin is null
 * when no line has a known cost: an unknown margin is never a margin of zero.
 */
final readonly class OrderMargin
{
    public function __construct(
        public string $revenue,
        public string $cost,
        public ?Margin $margin,
        public string $revenueWithoutCost,
        public int $linesWithoutCost,
    ) {
    }

    /**
     * @return array{revenue: string, cost: string, amount: string|null, markupRate: string|null, coefficient: string|null, revenueWithoutCost: string, linesWithoutCost: int}
     */
    public function toArray(): array
    {
        return [
            'revenue' => $this->revenue,
            'cost' => $this->cost,
            'amount' => $this->margin?->amount,
            'markupRate' => $this->margin?->markupRate,
            'coefficient' => $this->margin?->coefficient,
            'revenueWithoutCost' => $this->revenueWithoutCost,
            'linesWithoutCost' => $this->linesWithoutCost,
        ];
    }
}
