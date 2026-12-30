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

namespace Thelia\Domain\Cart\DTO;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Thelia\Model\CartItem;

/**
 * A cart line and the untaxed price of one unit of its product, without what the modules add.
 */
#[Exclude]
final readonly class PricedCartLine
{
    public function __construct(
        public CartItem $line,
        public float $untaxedPrice,
        public float $untaxedPromoPrice,
        public bool $isPromo,
    ) {
    }

    /** The price a supplement worked out as a share of the price applies to. */
    public function chargedPrice(): float
    {
        return $this->isPromo ? $this->untaxedPromoPrice : $this->untaxedPrice;
    }
}
