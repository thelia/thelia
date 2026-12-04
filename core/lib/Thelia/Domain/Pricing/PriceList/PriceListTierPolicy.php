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

namespace Thelia\Domain\Pricing\PriceList;

use Thelia\Model\ConfigQuery;

/**
 * How the tier of a price list combines with the promotion and the discount of the customer.
 *
 * The shop sets it (configuration variable price_list_tier_policy). A shop that never set it,
 * or holds a value this version does not know, keeps Tier: the tier is final, which is what a
 * price list always was.
 */
enum PriceListTierPolicy: string
{
    /**
     * The tier is the reference price. It yields only to a promotion or a discount (of the group, of the
     * customer) that bring what the customer would pay without it under the catalog price, and then the
     * cheaper of the two is retained, the chain on a tie. Never to the bare catalog price: a tier above
     * the catalog price is charged as it stands.
     */
    case Lowest = 'lowest';

    /** The tier is the price: no promotion and no discount applies to it. */
    case Tier = 'tier';

    /**
     * The tier replaces the catalog price and the discount of the customer applies to it. A tier in %
     * is taken off the price the customer would pay before their discount, promotion included; a tier
     * in price replaces the catalog price, and no promotion applies to it.
     */
    case Compose = 'compose';

    public const CONFIG_KEY = 'price_list_tier_policy';

    /**
     * The policy the shop configured, Tier when the variable is unset or holds a value this version
     * does not know.
     */
    public static function fromShopConfiguration(): self
    {
        return self::tryFrom((string) ConfigQuery::read(self::CONFIG_KEY, self::Tier->value)) ?? self::Tier;
    }
}
