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

use Thelia\Domain\Purchasing\Enum\PriceMode;
use Thelia\Domain\Purchasing\Exception\InvalidPriceTargetException;

/**
 * What a merchant aims at: a coefficient, or a markup rate in percent, as typed. Reading it
 * refuses a value that cannot give a price, so a bad target never reaches a combination.
 */
final readonly class PriceTarget
{
    /**
     * @throws InvalidPriceTargetException
     */
    public function __construct(
        public PriceMode $mode,
        public string $value,
    ) {
        // The value is checked on a cost of one: only the target itself can be wrong.
        $this->priceFor('1');
    }

    /**
     * The price excluding taxes, a decimal of scale 6, that this target gives to a cost.
     *
     * @throws InvalidPriceTargetException
     */
    public function priceFor(string $cost): string
    {
        return match ($this->mode) {
            PriceMode::Coefficient => PriceFromCost::fromCoefficient($cost, $this->value),
            PriceMode::MarkupRate => PriceFromCost::fromMarkupRate($cost, $this->value),
        };
    }
}
