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

namespace Thelia\Domain\Taxation\TaxEngine;

use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Collection\ObjectCollection;
use Propel\Runtime\Exception\PropelException;
use Thelia\Domain\Pricing\CurrencyConverter;
use Thelia\Domain\Pricing\MoneyRounding;
use Thelia\Domain\Taxation\Service\TaxationCountryResolver;
use Thelia\Domain\Taxation\Service\TaxationPlace;
use Thelia\Domain\Taxation\TaxEngine\Exception\TaxEngineException;
use Thelia\Domain\Taxation\TaxEngine\TaxType\FixAmountTaxType;
use Thelia\Domain\Taxation\TaxEngine\TaxType\PricePercentTaxType;
use Thelia\Model\Cart;
use Thelia\Model\CartItem;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Country;
use Thelia\Model\Currency;
use Thelia\Model\Lang;
use Thelia\Model\Order;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderProductTax;
use Thelia\Model\Product;
use Thelia\Model\State;
use Thelia\Model\Tax;
use Thelia\Model\TaxI18n;
use Thelia\Model\TaxI18nQuery;
use Thelia\Model\TaxRule;
use Thelia\Model\TaxRuleQuery;

/**
 * Class Calculator.
 *
 * @author Etienne Roudeix <eroudeix@openstudio.fr>
 * @author Franck Allimant <fallimant@openstudio.fr>
 * @author Vincent Lopes <vlopes@openstudio.fr>
 */
class Calculator implements TaxCalculatorInterface
{
    /**
     * The tax types that compute an amount without reading the product they tax: a rule made only
     * of these can be loaded once with loadTaxRuleWithoutProduct() and price every product.
     */
    public const PRODUCT_INDEPENDENT_TAX_TYPES = [PricePercentTaxType::class, FixAmountTaxType::class];

    protected TaxRuleQuery $taxRuleQuery;
    protected ?ObjectCollection $taxRulesCollection = null;
    protected $product;
    protected $country;
    protected $state;

    /**
     * Tax factors already computed in this process, indexed on the order or the
     * cart they were computed for. A single request handles several of them —
     * the back-office order list, for one — and each has its own tax rates.
     *
     * @var \WeakMap<Order, float>|null
     */
    private static ?\WeakMap $orderTaxFactors = null;

    /**
     * @var \WeakMap<Cart, array<string, float>>|null
     */
    private static ?\WeakMap $cartTaxFactors = null;

    private ?TaxationCountryResolver $taxationCountryResolver;

    /** What a tax of a fixed amount, typed in the default currency, is multiplied by. */
    private float $fixedAmountFactor = 1.0;

    public function __construct(?TaxationCountryResolver $taxationCountryResolver = null)
    {
        $this->taxRuleQuery = new TaxRuleQuery();
        $this->taxationCountryResolver = $taxationCountryResolver;
    }

    /**
     * The currency of the amounts to tax: a tax of a fixed amount is typed in the default currency, and
     * applies at the rate the prices follow. Kept from one load to the next; null is the default currency.
     *
     * @return $this
     */
    public function inCurrency(?Currency $currency): static
    {
        $this->fixedAmountFactor = null === $currency || 1 === (int) $currency->getByDefault()
            ? 1.0
            : (new CurrencyConverter())->factor($currency) ?? 1.0;

        return $this;
    }

    /**
     * {@see inCurrency()} for a calculator known by its contract: one that a module supplies settles
     * its own amounts, and is handed back as it is.
     */
    public static function forCurrency(TaxCalculatorInterface $calculator, ?Currency $currency): TaxCalculatorInterface
    {
        return $calculator instanceof self ? $calculator->inCurrency($currency) : $calculator;
    }

    /**
     * @deprecated since 3.0, use {@see computeUntaxedCartDiscount()} on the calculator
     *             handed out by TaxCalculatorFactoryInterface. A static cannot be replaced,
     *             so a custom tax engine never gets a say in this result.
     *
     * @throws PropelException
     */
    public static function getUntaxedCartDiscount(Cart $cart, Country $country, ?State $state = null): int|float
    {
        trigger_deprecation('thelia/core', '3.0', 'Calculator::getUntaxedCartDiscount() is deprecated, ask a TaxCalculatorFactoryInterface for a calculator and call computeUntaxedCartDiscount() on it.');

        return (new self())->computeUntaxedCartDiscount($cart, $country, $state);
    }

    /**
     * @deprecated since 3.0, use {@see computeUntaxedOrderDiscount()} on the calculator
     *             handed out by TaxCalculatorFactoryInterface
     *
     * @throws PropelException
     */
    public static function getUntaxedOrderDiscount(Order $order): int|float
    {
        trigger_deprecation('thelia/core', '3.0', 'Calculator::getUntaxedOrderDiscount() is deprecated, ask a TaxCalculatorFactoryInterface for a calculator and call computeUntaxedOrderDiscount() on it.');

        return (new self())->computeUntaxedOrderDiscount($order);
    }

    /**
     * @deprecated since 3.0, use {@see computeOrderTaxFactor()} on the calculator
     *             handed out by TaxCalculatorFactoryInterface
     *
     * @throws PropelException
     */
    public static function getOrderTaxFactor(Order $order): float
    {
        trigger_deprecation('thelia/core', '3.0', 'Calculator::getOrderTaxFactor() is deprecated, ask a TaxCalculatorFactoryInterface for a calculator and call computeOrderTaxFactor() on it.');

        return (new self())->computeOrderTaxFactor($order);
    }

    /**
     * @deprecated since 3.0, use {@see computeCartTaxFactor()} on the calculator
     *             handed out by TaxCalculatorFactoryInterface
     *
     * @throws PropelException
     */
    public static function getCartTaxFactor(Cart $cart, Country $country, ?State $state = null): float
    {
        trigger_deprecation('thelia/core', '3.0', 'Calculator::getCartTaxFactor() is deprecated, ask a TaxCalculatorFactoryInterface for a calculator and call computeCartTaxFactor() on it.');

        return (new self())->computeCartTaxFactor($cart, $country, $state);
    }

    /**
     * @throws PropelException
     */
    public function computeUntaxedCartDiscount(Cart $cart, Country $country, ?State $state = null): int|float
    {
        return $cart->getDiscount() / $this->computeCartTaxFactor($cart, $country, $state);
    }

    /**
     * @throws PropelException
     */
    public function computeUntaxedOrderDiscount(Order $order): int|float
    {
        return $order->getDiscount() / $this->computeOrderTaxFactor($order);
    }

    /**
     * The factor is kept for the life of the order object: an order whose lines changed under it
     * (an edit, or its simulation) must ask for it again.
     */
    public static function forgetOrderTaxFactor(Order $order): void
    {
        if (null !== self::$orderTaxFactors) {
            unset(self::$orderTaxFactors[$order]);
        }
    }

    /**
     * @throws PropelException
     */
    public function computeOrderTaxFactor(Order $order): float
    {
        if (0.0 === (float) $order->getDiscount()) {
            return 1;
        }

        self::$orderTaxFactors ??= new \WeakMap();

        if (isset(self::$orderTaxFactors[$order])) {
            return self::$orderTaxFactors[$order];
        }

        $factor = ConfigQuery::isOrderWithUnweightedDiscountTax((int) $order->getId())
            ? self::unweightedOrderTaxFactor($order)
            : self::weightedOrderTaxFactor($order);

        return self::$orderTaxFactors[$order] = $factor;
    }

    /**
     * What the goods of the order come to with taxes over what they come to without: a discount
     * that covers them all takes off all of their tax and none of the rest. The gift wrapping is
     * left out, as in the factor of the cart, whose discount bears on the goods.
     *
     * @throws PropelException
     */
    private static function weightedOrderTaxFactor(Order $order): float
    {
        $untaxed = 0.0;
        $tax = 0.0;

        /** @var OrderProduct $orderProduct */
        foreach ($order->getOrderProducts() as $orderProduct) {
            if ($orderProduct->isServiceLine()) {
                continue;
            }

            $promo = 1 === (int) $orderProduct->getWasInPromo();
            $unitTaxes = [];

            foreach ($orderProduct->getOrderProductTaxes() as $orderProductTax) {
                $unitTaxes[] = (float) ($promo ? $orderProductTax->getPromoAmount() : $orderProductTax->getAmount());
            }

            [$lineAmount, $lineTax] = $order->getLineAmounts(
                (float) $orderProduct->getQuantity(),
                (float) ($promo ? $orderProduct->getPromoPrice() : $orderProduct->getPrice()),
                $unitTaxes,
            );
            $untaxed += $lineAmount;
            $tax += $lineTax;
        }

        return self::taxFactorOf($untaxed, $untaxed + $tax);
    }

    /**
     * The plain average of the rates of the lines, one per tax: how the discount of an order was
     * untaxed before 3.5, kept for the orders placed then.
     *
     * @throws PropelException
     */
    private static function unweightedOrderTaxFactor(Order $order): float
    {
        $orderTaxFactors = [];

        /** @var OrderProduct $orderProduct */
        foreach ($order->getOrderProducts() as $orderProduct) {
            $linePrice = (float) $orderProduct->getPrice();

            // A line charged nothing — a gift wrapping the shop offers — has no rate to
            // read and dividing by it would end the request. It is left out of the
            // average rather than counted as untaxed, which would drag the factor down
            // and under-tax the discount spread over the rest of the order.
            if (0.0 === $linePrice) {
                continue;
            }

            /** @var \Thelia\Core\Template\Loop\OrderProductTax $orderProductTax */
            foreach ($orderProduct->getOrderProductTaxes() as $orderProductTax) {
                $orderTaxFactors[] = 1 + $orderProductTax->getAmount() / $linePrice;
            }
        }

        if ([] === $orderTaxFactors) {
            return 1;
        }

        return array_sum($orderTaxFactors) / \count($orderTaxFactors);
    }

    private static function taxFactorOf(float $untaxed, float $taxed): float
    {
        $untaxed = MoneyRounding::toTheCent($untaxed);

        // Nothing taxable to spread the discount over: a cart still carrying the
        // discount of a coupon after its last item was removed, or goods charged
        // nothing. Leave the discount as it is.
        return $untaxed > 0.0 ? MoneyRounding::toTheCent($taxed) / $untaxed : 1.0;
    }

    /**
     * @throws PropelException
     */
    public function computeCartTaxFactor(Cart $cart, Country $country, ?State $state = null): float
    {
        if (0.0 === (float) $cart->getDiscount()) {
            return 1;
        }

        $cartItems = $cart->getCartItems();

        // Each line is untaxed where it is taxed: the place the regime of the shop
        // gives its delivery country, or its invoice country for a line that is not
        // shipped. The places make the key of the factor with the products, their
        // prices and their quantities, all of which change while a request is
        // being served.
        $key = implode(':', [$country->getId(), $state?->getId()]);

        /** @var CartItem $cartItem */
        foreach ($cartItems as $cartItem) {
            $linePlace = $cartItem->taxationPlace($country, $state);
            $place = $this->taxationPlace($linePlace->country, $linePlace->state);
            $key .= ':'.$cartItem->getProductId().'x'.$cartItem->getQuantity().'x'.$cartItem->getRealPrice().'@'.$place->country->getId().'/'.$place->state?->getId();
        }

        self::$cartTaxFactors ??= new \WeakMap();

        $cartFactors = self::$cartTaxFactors[$cart] ?? [];

        if (isset($cartFactors[$key])) {
            return $cartFactors[$key];
        }

        // A copy, since pricing the lines loads the rules of each one of them.
        $calculator = (clone $this)->inCurrency($cart->getCurrency());
        $untaxed = 0.0;
        $taxed = 0.0;

        foreach ($cartItems as $cartItem) {
            $untaxed += $cartItem->getSummedTotalRealPrice();
            $taxed += $cartItem->getSummedTotalRealTaxedPrice($country, $state, $calculator);
        }

        $cartFactor = self::taxFactorOf($untaxed, $taxed);

        $cartFactors[$key] = $cartFactor;
        self::$cartTaxFactors[$cart] = $cartFactors;

        return $cartFactor;
    }

    /**
     * @return $this
     *
     * @throws PropelException
     */
    public function load(Product $product, Country $country, ?State $state = null): static
    {
        if (null === $product->getId()) {
            throw new TaxEngineException('Product id is empty in Calculator::load', TaxEngineException::UNDEFINED_PRODUCT);
        }

        if (null === $country->getId()) {
            throw new TaxEngineException('Country id is empty in Calculator::load', TaxEngineException::UNDEFINED_COUNTRY);
        }

        $place = $this->taxationPlace($country, $state);

        $this->product = $product;
        $this->country = $place->country;
        $this->state = $place->state;

        $this->taxRulesCollection = $this->taxRuleQuery->getTaxCalculatorCollection($product->getTaxRule(), $place->country, $place->state);

        return $this;
    }

    /**
     * @return $this
     *
     * @throws PropelException
     */
    public function loadTaxRule(TaxRule $taxRule, Country $country, Product $product, ?State $state = null): static
    {
        if (null === $taxRule->getId()) {
            throw new TaxEngineException('TaxRule id is empty in Calculator::loadTaxRule', TaxEngineException::UNDEFINED_TAX_RULE);
        }

        if (null === $country->getId()) {
            throw new TaxEngineException('Country id is empty in Calculator::loadTaxRule', TaxEngineException::UNDEFINED_COUNTRY);
        }

        if (null === $product->getId()) {
            throw new TaxEngineException('Product id is empty in Calculator::load', TaxEngineException::UNDEFINED_PRODUCT);
        }

        $place = $this->taxationPlace($country, $state);

        $this->country = $place->country;
        $this->product = $product;
        $this->state = $place->state;

        $this->taxRulesCollection = $this->taxRuleQuery->getTaxCalculatorCollection($taxRule, $place->country, $place->state);

        return $this;
    }

    /**
     * @return $this
     *
     * @throws PropelException
     */
    public function loadTaxRuleWithoutCountry(TaxRule $taxRule, Product $product): static
    {
        $this->product = null;
        $this->taxRulesCollection = null;

        if (null === $taxRule->getId()) {
            throw new TaxEngineException('TaxRule id is empty in Calculator::loadTaxRule', TaxEngineException::UNDEFINED_TAX_RULE);
        }

        if (null === $product->getId()) {
            throw new TaxEngineException('Product id is empty in Calculator::load', TaxEngineException::UNDEFINED_PRODUCT);
        }

        $this->product = $product;

        $this->taxRulesCollection = $this->taxRuleQuery->getTaxCalculatorCollection($taxRule);

        return $this;
    }

    /**
     * @return $this
     *
     * @throws PropelException
     */
    public function loadTaxRuleWithoutProduct(TaxRule $taxRule, Country $country, ?State $state = null): static
    {
        if (null === $taxRule->getId()) {
            throw new TaxEngineException('TaxRule id is empty in Calculator::loadTaxRule', TaxEngineException::UNDEFINED_TAX_RULE);
        }

        if (null === $country->getId()) {
            throw new TaxEngineException('Country id is empty in Calculator::loadTaxRule', TaxEngineException::UNDEFINED_COUNTRY);
        }

        $place = $this->taxationPlace($country, $state);

        $this->country = $place->country;
        $this->product = new Product();
        $this->state = $place->state;

        $this->taxRulesCollection = $this->taxRuleQuery->getTaxCalculatorCollection($taxRule, $place->country, $place->state);

        return $this;
    }

    /**
     * @return float
     *
     * @throws PropelException
     */
    public function getTaxAmountFromUntaxedPrice(float $untaxedPrice, ?OrderProductTaxCollection &$taxCollection = null): int|float
    {
        return $this->getTaxedPrice($untaxedPrice, $taxCollection) - $untaxedPrice;
    }

    /**
     * @return float
     */
    public function getTaxAmountFromTaxedPrice($taxedPrice): int|float
    {
        return $taxedPrice - $this->getUntaxedPrice($taxedPrice);
    }

    /**
     * @param OrderProductTaxCollection|null $taxCollection returns OrderProductTaxCollection
     *
     * @return float
     *
     * @throws PropelException
     */
    public function getTaxedPrice(float $untaxedPrice, ?OrderProductTaxCollection &$taxCollection = null, ?string $askedLocale = null): int|float
    {
        if (!$this->taxRulesCollection instanceof ObjectCollection) {
            throw new TaxEngineException('Tax rules collection is empty in Calculator::getTaxedPrice', TaxEngineException::UNDEFINED_TAX_RULES_COLLECTION);
        }

        if (null === $this->product) {
            throw new TaxEngineException('Product is empty in Calculator::getTaxedPrice', TaxEngineException::UNDEFINED_PRODUCT);
        }

        if (false === $untaxedPrice) {
            throw new TaxEngineException('BAD AMOUNT FORMAT', TaxEngineException::BAD_AMOUNT_FORMAT);
        }

        if ($taxCollection instanceof OrderProductTaxCollection) {
            $taxCollection = new OrderProductTaxCollection();
        }

        return $this->taxedPriceWith(
            $untaxedPrice,
            static fn (Tax $tax): TaxTypeInterface => $tax->getTypeInstance(),
            $taxCollection,
            $askedLocale,
        );
    }

    /**
     * The taxed price of each amount, as getTaxedPrice() gives it one by one, with the type of
     * each tax resolved once for the whole batch instead of once per amount (an event and the
     * reading of its requirements every time): a listing prices thousands of amounts on the
     * same rule. The type service is shared by every tax of its type, so each tax works on a
     * copy that keeps its own requirements.
     *
     * @param array<array-key, float> $untaxedPrices
     *
     * @return array<array-key, int|float> keyed as the amounts were
     *
     * @throws PropelException
     */
    public function getTaxedPrices(array $untaxedPrices): array
    {
        if (!$this->taxRulesCollection instanceof ObjectCollection) {
            throw new TaxEngineException('Tax rules collection is empty in Calculator::getTaxedPrices', TaxEngineException::UNDEFINED_TAX_RULES_COLLECTION);
        }

        if (null === $this->product) {
            throw new TaxEngineException('Product is empty in Calculator::getTaxedPrices', TaxEngineException::UNDEFINED_PRODUCT);
        }

        /** @var array<int, TaxTypeInterface> $typeByTaxId */
        $typeByTaxId = [];
        $typeOf = static function (Tax $tax) use (&$typeByTaxId): TaxTypeInterface {
            return $typeByTaxId[(int) $tax->getId()] ??= clone $tax->getTypeInstance();
        };

        $taxedPrices = [];

        foreach ($untaxedPrices as $key => $untaxedPrice) {
            $taxedPrices[$key] = $this->taxedPriceWith((float) $untaxedPrice, $typeOf, null, null);
        }

        return $taxedPrices;
    }

    /**
     * @param callable(Tax): TaxTypeInterface $typeOf
     */
    private function taxedPriceWith(float $untaxedPrice, callable $typeOf, ?OrderProductTaxCollection $taxCollection, ?string $askedLocale): float
    {
        $taxedPrice = $untaxedPrice;
        $currentPosition = 1;
        $currentTax = 0;

        /** @var Tax $taxRule */
        foreach ($this->taxRulesCollection as $taxRule) {
            $position = (int) $taxRule->getTaxRuleCountryPosition();
            $taxType = $typeOf($taxRule);

            if ($currentPosition !== $position) {
                $taxedPrice += $currentTax;
                $currentTax = 0;
                $currentPosition = $position;
            }

            $taxAmount = $taxType->calculate($this->product, $taxedPrice);

            if (1.0 !== $this->fixedAmountFactor) {
                $taxAmount += $taxType->fixAmountRetriever($this->product) * ($this->fixedAmountFactor - 1.0);
            }

            $currentTax += $taxAmount;

            if ($taxCollection instanceof OrderProductTaxCollection) {
                $taxI18n = $this->taxTranslation($askedLocale, (int) $taxRule->getId());

                $orderProductTax = (new OrderProductTax())
                    ->setTitle($taxI18n->getTitle())
                    ->setDescription($taxI18n->getDescription())
                    ->setAmount((string) $taxAmount)
                    ->setTaxRate(self::rateOf($taxType))
                    ->setTaxCountry($this->country instanceof Country ? $this->country->getIsoalpha2() : null);

                $taxCollection->addTax($orderProductTax);
            }
        }

        return $taxedPrice + $currentTax;
    }

    /**
     * The country whose rules price what is loaded, from the VAT regime of the shop.
     * Read at each load rather than once, so a calculator kept by a long-lived
     * service follows a regime changed in the back office.
     */
    private function taxationPlace(Country $destination, ?State $state): TaxationPlace
    {
        return ($this->taxationCountryResolver ?? TaxationCountryResolver::fromShopConfiguration())
            ->placeFor($destination, $state);
    }

    /**
     * The percentage a tax applies, kept on the order so that a declaration made
     * months later does not depend on the rates in force that day. A tax of a fixed
     * amount has no rate.
     */
    private static function rateOf(BaseTaxType $taxType): ?string
    {
        if (!$taxType instanceof PricePercentTaxType) {
            return null;
        }

        return (string) $taxType->getRequirement('percent');
    }

    /**
     * The title and description of a tax, in the asked language or else the default one, or else
     * any language it has a title in: a translation may exist without a title, which an order
     * line cannot be written with.
     *
     * Read by primary key, so that Propel's instance pool answers every call after the first of a
     * request: a cart of several lines prices each of them once or twice, each pricing lists the
     * same few taxes, and a lookup by criteria went to the database every time.
     */
    private function taxTranslation(?string $askedLocale, int $taxId): TaxI18n
    {
        foreach ([$askedLocale, Lang::getDefaultLanguage()->getLocale()] as $locale) {
            $translation = null === $locale ? null : TaxI18nQuery::create()->findPk([$taxId, $locale]);

            if ($translation instanceof TaxI18n && '' !== (string) $translation->getTitle()) {
                return $translation;
            }
        }

        $translation = TaxI18nQuery::create()
            ->filterById($taxId)
            ->filterByTitle('', Criteria::GREATER_THAN)
            ->orderByLocale()
            ->findOne();

        return $translation ?? (new TaxI18n())->setId($taxId)->setTitle('DEFAULT TITLE');
    }

    /**
     * @return float|int|number
     */
    public function getUntaxedPrice($taxedPrice): int|float
    {
        if (!$this->taxRulesCollection instanceof ObjectCollection) {
            throw new TaxEngineException('Tax rules collection is empty in Calculator::getTaxAmount', TaxEngineException::UNDEFINED_TAX_RULES_COLLECTION);
        }

        if (null === $this->product) {
            throw new TaxEngineException('Product is empty in Calculator::getTaxedPrice', TaxEngineException::UNDEFINED_PRODUCT);
        }

        if (false === filter_var($taxedPrice, \FILTER_VALIDATE_FLOAT)) {
            throw new TaxEngineException('BAD AMOUNT FORMAT', TaxEngineException::BAD_AMOUNT_FORMAT);
        }

        $taxRule = $this->taxRulesCollection->getLast();

        if (null === $taxRule) {
            throw new TaxEngineException('Tax rules collection got no tax ', TaxEngineException::NO_TAX_IN_TAX_RULES_COLLECTION);
        }

        $untaxedPrice = $taxedPrice;
        $currentPosition = (int) $taxRule->getTaxRuleCountryPosition();
        $currentFixTax = 0;
        $currentTaxFactor = 0;

        do {
            $position = (int) $taxRule->getTaxRuleCountryPosition();

            /** @var BaseTaxType $taxType */
            $taxType = $taxRule->getTypeInstance();

            if ($currentPosition !== $position) {
                $untaxedPrice -= $currentFixTax;
                $untaxedPrice /= (1 + $currentTaxFactor);
                $currentFixTax = 0;
                $currentTaxFactor = 0;
                $currentPosition = $position;
            }

            $currentFixTax += $taxType->fixAmountRetriever($this->product) * $this->fixedAmountFactor;
            $currentTaxFactor += $taxType->pricePercentRetriever();
        } while ($taxRule = $this->taxRulesCollection->getPrevious());

        $untaxedPrice -= $currentFixTax;

        return $untaxedPrice / (1 + $currentTaxFactor);
    }
}
