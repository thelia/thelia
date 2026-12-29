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

namespace Thelia\Domain\Quote\Cart;

use Thelia\Domain\Pricing\MoneyRounding;
use Thelia\Model\Cart;
use Thelia\Model\QuoteRevision;

/**
 * The discount the cart of a quote carries. The revision states it with taxes, which is what a cart
 * with taxes is lowered by; the total of a buyer exempted from VAT holds no tax, so their cart is
 * lowered by the share of the discount that is not tax, as the untaxed total of the quote is.
 */
final readonly class QuoteCartDiscount
{
    public function of(Cart $cart, QuoteRevision $revision): string
    {
        return $cart->isVatExempted() ? $this->withoutTaxes($revision) : $this->withTaxes($revision);
    }

    /**
     * Whether the discount the cart carries is one this revision gives, to a buyer exempted from VAT or not.
     */
    public function isTheOneOf(Cart $cart, QuoteRevision $revision): bool
    {
        return \in_array($this->written((float) $cart->getDiscount()), [$this->withTaxes($revision), $this->withoutTaxes($revision)], true);
    }

    private function withTaxes(QuoteRevision $revision): string
    {
        return $this->written((float) $revision->getDiscount());
    }

    private function withoutTaxes(QuoteRevision $revision): string
    {
        $discount = (float) $revision->getDiscount();
        $itemsUntaxed = (float) $revision->getItemsUntaxed();
        $itemsTaxed = $itemsUntaxed + (float) $revision->getItemsTax();

        return $this->written($discount > 0.0 && $itemsTaxed > 0.0 ? MoneyRounding::toTheCent($discount * $itemsUntaxed / $itemsTaxed) : $discount);
    }

    private function written(float $discount): string
    {
        return number_format($discount, 6, '.', '');
    }
}
