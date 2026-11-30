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

namespace Thelia\Domain\TradeTerms;

use Propel\Runtime\Exception\PropelException;
use Thelia\Domain\Credit\Service\CreditAmount;
use Thelia\Model\Cart;
use Thelia\Model\Country;
use Thelia\Model\State;

/**
 * The free delivery of the trade terms of a customer: from a threshold, their delivery costs nothing.
 *
 * The threshold (`trade_terms.free_shipping_from`) is in the default currency of the shop and is
 * read against the goods of the cart, taxed and net of the discount, without the postage nor the
 * gift wrapping, as a delivery module reads a free shipping threshold. Terms with no threshold
 * leave the delivery as it is. The core has no free delivery threshold of its own for the shop:
 * the delivery modules and the coupons are what waive a postage, and they come first, since the
 * waiver is applied to what the carrier quoted.
 */
final readonly class TradeTermsFreeShipping
{
    public function __construct(
        private TradeTermsResolver $resolver,
    ) {
    }

    /**
     * @throws PropelException
     */
    public function appliesTo(Cart $cart, Country $country, ?State $state): bool
    {
        $threshold = $this->resolver->for($cart->getCustomer())?->terms->getFreeShippingFrom();

        if (null === $threshold) {
            return false;
        }

        $rate = $cart->getCurrency()?->getRate() ?? 1.0;
        $goods = number_format($cart->getTaxedAmount($country, true, $state) / ($rate > 0 ? $rate : 1.0), 6, '.', '');

        return CreditAmount::compare($goods, CreditAmount::normalize((string) $threshold)) >= 0;
    }
}
