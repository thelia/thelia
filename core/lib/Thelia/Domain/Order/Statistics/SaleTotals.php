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

namespace Thelia\Domain\Order\Statistics;

/**
 * What the paid orders of a period add up to, part by part, as the orders store them: the goods
 * at the price they were sold, their taxes, the discounts, and the postage with its tax.
 * Amounts in every currency are summed as they are, without conversion.
 */
final readonly class SaleTotals
{
    public function __construct(
        public float $goods = 0.0,
        public float $goodsTaxes = 0.0,
        public float $discounts = 0.0,
        public float $postage = 0.0,
        public float $postageTax = 0.0,
    ) {
    }

    /**
     * @param array{goods?: float, goodsTaxes?: float, discounts?: float, postage?: float, postageTax?: float} $parts
     */
    public static function fromArray(array $parts): self
    {
        return new self(
            (float) ($parts['goods'] ?? 0.0),
            (float) ($parts['goodsTaxes'] ?? 0.0),
            (float) ($parts['discounts'] ?? 0.0),
            (float) ($parts['postage'] ?? 0.0),
            (float) ($parts['postageTax'] ?? 0.0),
        );
    }

    /**
     * @return array{goods: float, goodsTaxes: float, discounts: float, postage: float, postageTax: float}
     */
    public function toArray(): array
    {
        return [
            'goods' => $this->goods,
            'goodsTaxes' => $this->goodsTaxes,
            'discounts' => $this->discounts,
            'postage' => $this->postage,
            'postageTax' => $this->postageTax,
        ];
    }

    public function plus(self $other): self
    {
        return new self(
            $this->goods + $other->goods,
            $this->goodsTaxes + $other->goodsTaxes,
            $this->discounts + $other->discounts,
            $this->postage + $other->postage,
            $this->postageTax + $other->postageTax,
        );
    }

    /**
     * The turnover of the period: the goods, with their taxes or without, less the discounts, and the
     * postage when it is included. The postage is stored tax included, so a turnover without taxes
     * drops the tax of the postage as well.
     */
    public function turnover(bool $includeShipping, bool $withTaxes): float
    {
        $amount = $this->goods;

        if ($withTaxes) {
            $amount += $this->goodsTaxes;
        }

        $amount -= $this->discounts;

        if ($includeShipping) {
            $amount += $withTaxes ? $this->postage : $this->postage - $this->postageTax;
        }

        return $amount;
    }
}
