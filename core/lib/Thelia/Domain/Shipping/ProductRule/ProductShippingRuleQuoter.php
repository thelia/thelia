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

namespace Thelia\Domain\Shipping\ProductRule;

use Symfony\Component\DependencyInjection\ContainerInterface;
use Thelia\Api\Resource\DeliveryModuleOption;
use Thelia\Domain\Pricing\CurrencyConverter;
use Thelia\Domain\Pricing\MoneyRounding;
use Thelia\Domain\Shipping\PostageStateScope;
use Thelia\Domain\TradeTerms\TradeTermsFreeShipping;
use Thelia\Model\Cart;
use Thelia\Model\CartAddressQuery;
use Thelia\Model\Country;
use Thelia\Model\Currency;
use Thelia\Model\Lang;
use Thelia\Model\Module;
use Thelia\Model\ModuleQuery;
use Thelia\Model\OrderPostage;
use Thelia\Model\State;

/**
 * Applies the shipping rules of the products to what a carrier quotes.
 *
 * The carrier prices the cart without the offered lines, then the surcharges are added
 * on top, taxed at the rate of the quote the carrier gave, under its tax rule title.
 * With no quote to read a rate from (the carrier offers its postage, every line is
 * offered, a coupon offers the carrier), the surcharge is taxed the way the carrier
 * builds a postage of its own. A cart whose products carry no rule goes through
 * untouched, so its postage does not move.
 */
final readonly class ProductShippingRuleQuoter
{
    public function __construct(
        private CartShippingRules $cartShippingRules,
        private ContainerInterface $container,
        private CurrencyConverter $currencyConverter,
        private ?TradeTermsFreeShipping $tradeTermsFreeShipping = null,
    ) {
    }

    /**
     * @param callable(Cart): ?OrderPostage $askCarrier the carrier quote for the cart it is given
     */
    public function quote(Module $module, Cart $cart, Country $country, ?State $state, callable $askCarrier): ?OrderPostage
    {
        $postage = PostageStateScope::within($state, fn (): ?OrderPostage => $this->quoteWithProductRules($module, $cart, $country, $state, $askCarrier), $cart->getCurrency());

        // The free delivery of the trade terms of the customer: the carrier was asked, whether it
        // takes the cart or not, and what it quoted is waived, the surcharges of the products too.
        if ($postage instanceof OrderPostage && true === $this->tradeTermsFreeShipping?->appliesTo($cart, $country, $state)) {
            $postage->setAmount(0.0);
            $postage->setAmountTax(0.0);
            $postage->setUntaxedAmount(0.0);
        }

        return $postage;
    }

    /**
     * @param callable(Cart): ?OrderPostage $askCarrier
     */
    private function quoteWithProductRules(Module $module, Cart $cart, Country $country, ?State $state, callable $askCarrier): ?OrderPostage
    {
        $rules = $this->cartShippingRules->for($cart);

        if (!$rules->changesPostage()) {
            return $askCarrier($cart);
        }

        $postage = $this->askOnTheShippedLines($rules, $cart, $askCarrier);

        if (!$postage instanceof OrderPostage) {
            return $postage;
        }

        // Read before the quote is dropped: an offered cart leaves no rate to follow.
        $surcharge = $this->surchargeFor($rules, $module, $cart, $country, $rules->isEntirelyFree() ? null : $postage);

        if ($rules->isEntirelyFree()) {
            $postage->setAmount(0.0);
            $postage->setAmountTax(0.0);
            $postage->setUntaxedAmount(0.0);
        }

        $this->addSurcharge($postage, $surcharge);

        return $postage;
    }

    /**
     * The same rules on the options a carrier lists, which it prices on its own.
     *
     * @param callable(Cart): list<DeliveryModuleOption> $askCarrier
     *
     * @return list<DeliveryModuleOption>
     */
    public function quoteOptions(Module $module, Cart $cart, Country $country, callable $askCarrier, ?State $state = null): array
    {
        $options = PostageStateScope::within($state, fn (): array => $this->quoteOptionsWithProductRules($module, $cart, $country, $askCarrier), $cart->getCurrency());

        if (true === $this->tradeTermsFreeShipping?->appliesTo($cart, $country, $state)) {
            foreach ($options as $option) {
                if ($option instanceof DeliveryModuleOption && null !== $option->getPostage()) {
                    $option->setPostage(0.0)->setPostageTax(0.0)->setPostageUntaxed(0.0);
                }
            }
        }

        return $options;
    }

    /**
     * @param callable(Cart): list<DeliveryModuleOption> $askCarrier
     *
     * @return list<DeliveryModuleOption>
     */
    private function quoteOptionsWithProductRules(Module $module, Cart $cart, Country $country, callable $askCarrier): array
    {
        $rules = $this->cartShippingRules->for($cart);

        if (!$rules->changesPostage()) {
            return $askCarrier($cart);
        }

        $options = $this->askOnTheShippedLines($rules, $cart, $askCarrier);

        foreach ($options as $option) {
            if (!$option instanceof DeliveryModuleOption || null === $option->getPostage()) {
                continue;
            }

            $postage = $rules->isEntirelyFree()
                ? new OrderPostage(0.0, 0.0)
                : new OrderPostage($option->getPostage(), $option->getPostageTax() ?? 0.0);

            if (!$rules->isEntirelyFree() && null !== $option->getPostageUntaxed()) {
                $postage->setUntaxedAmount($option->getPostageUntaxed());
            }

            // Each option is taxed at the rate of its own quote.
            $this->addSurcharge($postage, $this->surchargeFor($rules, $module, $cart, $country, $rules->isEntirelyFree() ? null : $postage));

            $option
                ->setPostage($postage->getAmount())
                ->setPostageTax($postage->getAmountTax())
                ->setPostageUntaxed($postage->getUntaxedAmount());
        }

        return $options;
    }

    /**
     * What the buyer still pays for shipping when a coupon offers the postage: the
     * surcharges, which a free-shipping coupon does not waive. Null when there are none, or when
     * the trade terms of the customer offer them a free delivery, surcharges included ({@see quote()}).
     */
    public function surchargeLeftByAFreeShippingCoupon(Module $module, Cart $cart, Country $country, ?State $state = null): ?OrderPostage
    {
        $surcharge = PostageStateScope::within($state, fn (): ?OrderPostage => $this->surchargeFor($this->cartShippingRules->for($cart), $module, $cart, $country), $cart->getCurrency());

        if (!$surcharge instanceof OrderPostage || true === $this->tradeTermsFreeShipping?->appliesTo($cart, $country, $state)) {
            return null;
        }

        $postage = new OrderPostage(0.0, 0.0, $surcharge->getTaxRuleTitle());
        $postage->setUntaxedAmount(0.0);
        $this->addSurcharge($postage, $surcharge);

        return $postage;
    }

    /**
     * The surcharges a free-shipping coupon leaves due on the cart, for the carrier and the delivery
     * country the cart carries. Null when there are none, or when the cart has no carrier or no
     * delivery address to read them for.
     */
    public function surchargeLeftOnTheCart(Cart $cart): ?OrderPostage
    {
        if (!$cart->getDeliveryModuleId() || !$cart->getAddressDeliveryId()) {
            return null;
        }

        $module = ModuleQuery::create()->findPk($cart->getDeliveryModuleId());
        $address = CartAddressQuery::create()->findPk($cart->getAddressDeliveryId());
        $country = $address?->getCountry();

        if (null === $module || null === $country) {
            return null;
        }

        return $this->surchargeLeftByAFreeShippingCoupon($module, $cart, $country, $address->getState());
    }

    /**
     * @template T
     *
     * @param callable(Cart): T $askCarrier
     *
     * @return T
     */
    private function askOnTheShippedLines(CartShippingRuleSet $rules, Cart $cart, callable $askCarrier): mixed
    {
        // Every line offered: the carrier is still asked whether it takes the cart,
        // on the whole of it, and its price is then dropped.
        if (!$rules->hasFreeLines() || $rules->isEntirelyFree()) {
            return $askCarrier($cart);
        }

        $shippedCart = $this->withoutLines($cart, $rules->freeCartItemIds());

        return ShippingCartScope::within($shippedCart, static fn (): mixed => $askCarrier($shippedCart));
    }

    /**
     * An unsaved copy of the cart holding only the lines the carrier is paid for.
     *
     * @param list<int> $cartItemIds
     */
    private function withoutLines(Cart $cart, array $cartItemIds): Cart
    {
        $shippedCart = $cart->copy();

        foreach ($cart->getCartItems() as $cartItem) {
            if (\in_array((int) $cartItem->getId(), $cartItemIds, true)) {
                continue;
            }

            $shippedCart->addCartItem($cartItem->copy());
        }

        return $shippedCart;
    }

    /**
     * @param ?OrderPostage $quote what the carrier quoted for the cart, whose rate the surcharge follows
     */
    private function surchargeFor(CartShippingRuleSet $rules, Module $module, Cart $cart, Country $country, ?OrderPostage $quote = null): ?OrderPostage
    {
        if ($rules->untaxedSurcharge() <= 0) {
            return null;
        }

        $untaxedSurcharge = MoneyRounding::toTheCent($this->toCartCurrency($rules->untaxedSurcharge(), $cart));

        // Taxed at the rate the carrier charged on its quote, under the same title: a
        // carrier taxing its postage under a rule of its own taxes the surcharge with it.
        $untaxedQuote = null !== $quote ? MoneyRounding::toTheCent((float) $quote->getUntaxedAmount()) : 0.0;

        if (null !== $quote && $untaxedQuote > 0) {
            $tax = MoneyRounding::toTheCent($untaxedSurcharge * (float) $quote->getAmountTax() / $untaxedQuote);
            $surcharge = new OrderPostage(MoneyRounding::toTheCent($untaxedSurcharge + $tax), $tax, $quote->getTaxRuleTitle());
            $surcharge->setUntaxedAmount($untaxedSurcharge);

            return $surcharge;
        }

        $carrier = $module->getDeliveryModuleInstance($this->container);

        // No quote to follow: taxed the way the carrier taxes its postage, when it says how.
        if (method_exists($carrier, 'buildOrderPostage')) {
            $surcharge = $carrier->buildOrderPostage($untaxedSurcharge, $country, Lang::getDefaultLanguage()->getLocale());

            if ($surcharge instanceof OrderPostage) {
                $surcharge->setUntaxedAmount($untaxedSurcharge);

                return $surcharge;
            }
        }

        $surcharge = new OrderPostage($untaxedSurcharge, 0.0);
        $surcharge->setUntaxedAmount($untaxedSurcharge);

        return $surcharge;
    }

    private function addSurcharge(OrderPostage $postage, ?OrderPostage $surcharge): void
    {
        if (!$surcharge instanceof OrderPostage) {
            return;
        }

        $untaxedPostage = MoneyRounding::toTheCent((float) $postage->getUntaxedAmount());

        $postage->setAmount(MoneyRounding::toTheCent((float) $postage->getAmount() + (float) $surcharge->getAmount()));
        $postage->setAmountTax((float) $postage->getAmountTax() + (float) $surcharge->getAmountTax());
        $postage->setUntaxedAmount(MoneyRounding::toTheCent($untaxedPostage + (float) $surcharge->getUntaxedAmount()));

        if (null === $postage->getTaxRuleTitle()) {
            $postage->setTaxRuleTitle($surcharge->getTaxRuleTitle());
        }
    }

    private function toCartCurrency(float $amount, Cart $cart): float
    {
        $currency = $cart->getCurrency();

        if (null === $currency || $currency->getId() === Currency::getDefaultCurrency()->getId()) {
            return $amount;
        }

        // Without a usable default rate nothing converts: the amount stays as typed.
        return $this->currencyConverter->fromDefaultCurrency($amount, $currency) ?? $amount;
    }
}
