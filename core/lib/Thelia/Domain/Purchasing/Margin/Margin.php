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
 * A margin, excluding taxes, in the default currency.
 *
 * - amount: the price less the cost, a decimal of scale 6, negative when sold below cost;
 * - markupRate: the margin over the price, in percent with two decimals; null on a price of zero;
 * - coefficient: the price over the cost, with two decimals; null on a cost of zero.
 */
final readonly class Margin
{
    public function __construct(
        public string $amount,
        public ?string $markupRate,
        public ?string $coefficient,
    ) {
    }

    /**
     * @return array{amount: string, markupRate: string|null, coefficient: string|null}
     */
    public function toArray(): array
    {
        return ['amount' => $this->amount, 'markupRate' => $this->markupRate, 'coefficient' => $this->coefficient];
    }
}
