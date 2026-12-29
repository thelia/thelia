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

namespace Thelia\Domain\Accounting;

/**
 * A line of a credit note: unit amounts and a quantity. For a product of the order, the module
 * copies the unit price and tax frozen on that order: its amounts give the rate of the order.
 */
final readonly class CreditNoteLine
{
    public const string SHIPPING = 'shipping';

    /**
     * @param float|null                                                                       $rate          the percentage the order kept on the line given back, null when it kept none
     * @param float                                                                            $fixedTaxShare the taxes of a fixed amount that percentage applied to, for one unit of price excluding tax
     * @param int|null                                                                         $id            the line of the credit note
     * @param array{unitPrice: float, unitTaxes: list<float>, unitTaxRates: list<?float>}|null $soldLine      what the order froze of the line given back, null for an amount that is no line of the order or whose price is not the one it was sold at
     * @param bool                                                                             $ofOrder       whether it gives back a line of the order
     */
    public function __construct(
        public string $type,
        public float $unitPrice,
        public float $unitPriceWithTax,
        public float $quantity,
        public ?float $rate = null,
        public float $fixedTaxShare = 0.0,
        public ?int $id = null,
        public ?array $soldLine = null,
        public bool $ofOrder = false,
    ) {
    }

    public function isShipping(): bool
    {
        return self::SHIPPING === $this->type;
    }
}
