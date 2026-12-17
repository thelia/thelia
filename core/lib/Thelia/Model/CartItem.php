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

namespace Thelia\Model;

use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Exception\PropelException;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\Cart\CartEvent;
use Thelia\Core\Event\Cart\CartItemEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Translation\Translator;
use Thelia\Domain\Cart\Exception\NotEnoughStockException;
use Thelia\Domain\Catalog\Bundle\BundleCatalogState;
use Thelia\Domain\Catalog\Bundle\BundleComposition;
use Thelia\Domain\Catalog\Bundle\Exception\InvalidBundleCompositionException;
use Thelia\Domain\Catalog\Stock\SellableStock;
use Thelia\Domain\Pricing\MoneyRounding;
use Thelia\Domain\Taxation\Service\TaxationCountryResolver;
use Thelia\Domain\Taxation\Service\TaxationPlace;
use Thelia\Domain\Taxation\TaxEngine\TaxCalculatorInterface;
use Thelia\Domain\Taxation\TaxEngine\TaxCalculatorResolverTrait;
use Thelia\Model\Base\CartItem as BaseCartItem;
use Thelia\Model\Map\CartItemTableMap;

class CartItem extends BaseCartItem
{
    use TaxCalculatorResolverTrait;

    protected ?EventDispatcherInterface $dispatcher = null;

    /**
     * The components a customer chose for a bundle line; null on a line that is not a bundle.
     *
     * @throws InvalidBundleCompositionException when the stored JSON is not a composition
     */
    public function getBundleCompositionValue(): ?BundleComposition
    {
        $json = $this->getBundleComposition();

        return null === $json || '' === $json ? null : BundleComposition::fromJson($json);
    }

    /**
     * The composition as a list the API reads and writes: `[{"bundleItemId": 12, "quantity": "2"}]`,
     * null on a line that is not a bundle.
     *
     * @return list<array{bundleItemId: int, quantity: string}>|null
     */
    public function getBundleCompositionLines(): ?array
    {
        return $this->getBundleCompositionValue()?->toArray();
    }

    /**
     * @param list<array{bundleItemId: int|string, quantity: int|float|string}>|null $lines
     *
     * @throws InvalidBundleCompositionException when the lines are not a composition
     */
    public function setBundleCompositionLines(?array $lines): static
    {
        $this->setBundleComposition(null === $lines ? null : BundleComposition::fromArray($lines)->toCanonicalJson());

        return $this;
    }

    public function setDispatcher(EventDispatcherInterface $dispatcher): void
    {
        $this->dispatcher = $dispatcher;
    }

    /**
     * A line is a bundle line when it holds a composition, and a product that is a bundle is only
     * sold with one: a line that says otherwise, whoever writes it (the cart, the API, a module),
     * would be priced, stocked and ordered as something it is not. A line a promotion offers is
     * placed by the promotion, which has no composition to choose.
     *
     * @throws InvalidBundleCompositionException
     */
    protected function assertCompositionMatchesTheProduct(): void
    {
        if (1 === (int) $this->getIsOffered() || null === $this->getProductId()) {
            return;
        }

        $hasComposition = null !== $this->getBundleComposition();

        // A shop without a bundle needs no read of the product: none can be one. A line that
        // carries a composition is read anyway, the flag may lag behind the product it describes.
        $isBundle = ($hasComposition || (new BundleCatalogState())->hasBundles())
            && 1 === (int) ProductQuery::create()->findPk($this->getProductId())?->getIsBundle();

        if ($isBundle && !$hasComposition) {
            throw InvalidBundleCompositionException::malformed(\sprintf('product %d is a bundle and a cart line for it needs a composition', $this->getProductId()));
        }

        if (!$isBundle && $hasComposition) {
            throw InvalidBundleCompositionException::notABundle((int) $this->getProductId());
        }
    }

    public function preInsert(?ConnectionInterface $con = null): bool
    {
        parent::preInsert($con);

        $this->assertCompositionMatchesTheProduct();

        if ($this->dispatcher) {
            $cartItemEvent = new CartItemEvent($this);
            $this->dispatcher->dispatch($cartItemEvent, TheliaEvents::CART_ITEM_CREATE_BEFORE);
        }

        return true;
    }

    public function preUpdate(?ConnectionInterface $con = null): bool
    {
        parent::preUpdate($con);

        // A line moved to another product or sale element, or given another composition (or none),
        // must fit its product as a new line does.
        if ($this->isColumnModified(CartItemTableMap::COL_PRODUCT_ID)
            || $this->isColumnModified(CartItemTableMap::COL_PRODUCT_SALE_ELEMENTS_ID)
            || $this->isColumnModified(CartItemTableMap::COL_BUNDLE_COMPOSITION)) {
            $this->assertCompositionMatchesTheProduct();
        }

        if ($this->dispatcher) {
            $cartItemEvent = new CartItemEvent($this);
            $this->dispatcher->dispatch($cartItemEvent, TheliaEvents::CART_ITEM_UPDATE_BEFORE);
        }

        return true;
    }

    /**
     * @throws PropelException
     */
    public function postInsert(?ConnectionInterface $con = null): void
    {
        parent::postInsert($con);

        if ($this->dispatcher) {
            $cartEvent = new CartEvent($this->getCart());

            $this->dispatcher->dispatch($cartEvent, TheliaEvents::AFTER_CARTADDITEM);
        }
    }

    /**
     * @throws PropelException
     */
    public function postUpdate(?ConnectionInterface $con = null): void
    {
        parent::postUpdate($con);

        if ($this->dispatcher) {
            $cartEvent = new CartEvent($this->getCart());

            $this->dispatcher->dispatch($cartEvent, TheliaEvents::AFTER_CARTUPDATEITEM);
        }
    }

    /**
     * @param float|null $availableQuantity the stock to check against when it is not what the sale
     *                                      element may sell on its own, its stock and what its sale
     *                                      mode allows below zero, reservations aside (the caller
     *                                      says, from SellableStock, what this cart may hold). A bundle line
     *                                      is supplied by its components, so the caller says how
     *                                      many it can supply (CartLineAvailability): the stock of
     *                                      the sale element standing for the bundle is never read,
     *                                      and without an answer nothing is checked
     *
     * @return $this
     *
     * @throws PropelException
     * @throws NotEnoughStockException
     */
    public function updateQuantity($value, ?float $availableQuantity = null)
    {
        $currentQuantity = $this->getQuantity();

        if ($value <= 0) {
            $value = $currentQuantity;
        }

        if (ConfigQuery::checkAvailableStock()) {
            $productSaleElements = $this->getProductSaleElements();
            $product = $productSaleElements->getProduct();
            $available = null === $this->getBundleComposition()
                ? ($availableQuantity ?? SellableStock::ceilingOfPse($productSaleElements) ?? \INF)
                : ($availableQuantity ?? \INF);

            if (0 === $product->getVirtual() && round($available, 6) < round((float) $value, 6)) {
                $this->setQuantity($currentQuantity);
                throw new NotEnoughStockException(Translator::getInstance()->trans('Not enough stock for product '.$product->getRef()));
            }
        }

        $this->setQuantity($value);

        return $this;
    }

    /**
     * @param float|null $availableQuantity the stock to check against when it is not what the sale
     *                                      element may sell on its own, its stock and what its sale
     *                                      mode allows below zero, reservations aside (the caller
     *                                      says, from SellableStock, what this cart may hold)
     *
     * @return $this
     *
     * @throws PropelException
     */
    public function addQuantity($value, ?float $availableQuantity = null)
    {
        if ($value <= 0) {
            return $this;
        }

        $currentQuantity = $this->getQuantity();
        // On the millionth a quantity is stored to: 0.1 kg and 0.2 kg make 0.3 kg, not 0.30000000000000004.
        // Compared on it too, an unlimited availability (INF) included.
        $newQuantity = round($currentQuantity + $value, 6);

        if (ConfigQuery::checkAvailableStock()) {
            $productSaleElements = $this->getProductSaleElements();
            $product = $productSaleElements->getProduct();
            $available = null === $this->getBundleComposition()
                ? ($availableQuantity ?? SellableStock::ceilingOfPse($productSaleElements) ?? \INF)
                : ($availableQuantity ?? \INF);

            if (0 === $product->getVirtual() && round($available, 6) < $newQuantity) {
                $newQuantity = $currentQuantity;
            }
        }

        $this->setQuantity($newQuantity);

        return $this;
    }

    public function getRealPrice(): float
    {
        return (float) (1 === (int) $this->getPromo() ? $this->getPromoPrice() : $this->getPrice());
    }

    /**
     * @throws PropelException
     */
    public function getProduct(?ConnectionInterface $con = null, $locale = null): Product
    {
        $product = parent::getProduct($con);
        if (null === $locale) {
            /** @var string $locale */
            $locale = Lang::getDefaultLanguage()->getLocale();
        }

        $translation = $product->getTranslation($locale);

        if ($translation->isNew() && Lang::REPLACE_BY_DEFAULT_LANGUAGE === ConfigQuery::getDefaultLangWhenNoTranslationAvailable()) {
            $locale = Lang::getDefaultLanguage()->getLocale();
        }

        $product->setLocale($locale);

        return $product;
    }

    /**
     * @throws PropelException
     */
    public function getRealTaxedPrice(Country $country, ?State $state = null, ?TaxCalculatorInterface $cartTaxCalculator = null): float
    {
        return 1 === (int) $this->getPromo() ? $this->getTaxedPromoPrice($country, $state, $cartTaxCalculator) : $this->getTaxedPrice($country, $state, $cartTaxCalculator);
    }

    /**
     * The calculator for this line, which is the calculator for its cart: the
     * VAT a line carries depends on who is buying, not only on what is bought.
     *
     * A line with no cart yet - one being built - falls back to the plain
     * calculator rather than guessing.
     *
     * @throws PropelException
     */
    private function createLineCartTaxCalculator(?TaxCalculatorInterface $cartTaxCalculator): TaxCalculatorInterface
    {
        if ($cartTaxCalculator instanceof TaxCalculatorInterface) {
            return $cartTaxCalculator;
        }

        $cart = $this->getCart();

        if (!$cart instanceof Cart) {
            return $this->createTaxCalculator();
        }

        return $this->createCartTaxCalculator($cart);
    }

    /**
     * @throws PropelException
     */
    public function getTaxedPrice(Country $country, ?State $state = null, ?TaxCalculatorInterface $cartTaxCalculator = null): float
    {
        $place = $this->taxationPlace($country, $state);

        return $this->createLineCartTaxCalculator($cartTaxCalculator)->load($this->getProduct(), $place->country, $place->state)->getTaxedPrice((float) $this->getPrice());
    }

    /**
     * @throws PropelException
     */
    public function getTaxedPromoPrice(Country $country, ?State $state = null, ?TaxCalculatorInterface $cartTaxCalculator = null): float
    {
        $place = $this->taxationPlace($country, $state);

        return $this->createLineCartTaxCalculator($cartTaxCalculator)->load($this->getProduct(), $place->country, $place->state)->getTaxedPrice((float) $this->getPromoPrice());
    }

    /**
     * Where this line is taxed when the cart is delivered to the given country.
     *
     * Under the rules of the Union, a line that is not shipped (a download, a
     * service) is taxed where the cart is invoiced. The invoice address is read
     * only for such a line and such a regime, so pricing a cart costs no query
     * more than it did. The place of the regime itself (the shop country under the
     * national regime) is applied by the calculator.
     *
     * @throws PropelException
     */
    public function taxationPlace(Country $deliveryCountry, ?State $deliveryState): TaxationPlace
    {
        $resolver = TaxationCountryResolver::fromShopConfiguration();

        if (!$resolver->regime()->followsTheUnionRules() || !$this->isVirtual()) {
            return new TaxationPlace($deliveryCountry, $deliveryState);
        }

        $invoiceAddress = $this->getCart()?->getCartAddressRelatedByAddressInvoiceId();

        return $resolver->placeForLine(false, $deliveryCountry, $deliveryState, $invoiceAddress?->getCountry(), $invoiceAddress?->getState());
    }

    private function isVirtual(): bool
    {
        return 1 === (int) $this->getProduct()?->getVirtual();
    }

    /**
     * @throws PropelException
     */
    public function getTotalRealTaxedPrice(Country $country, ?State $state = null, ?TaxCalculatorInterface $cartTaxCalculator = null): float
    {
        return 1 === (int) $this->getPromo() ? $this->getTotalTaxedPromoPrice($country, $state, $cartTaxCalculator) : $this->getTotalTaxedPrice($country, $state, $cartTaxCalculator);
    }

    /**
     * @throws PropelException
     */
    public function getTotalTaxedPrice(Country $country, ?State $state = null, ?TaxCalculatorInterface $cartTaxCalculator = null): float
    {
        return $this->lineTotal($this->getTaxedPrice($country, $state, $cartTaxCalculator));
    }

    /**
     * @throws PropelException
     */
    public function getTotalTaxedPromoPrice(Country $country, ?State $state = null, ?TaxCalculatorInterface $cartTaxCalculator = null)
    {
        return $this->lineTotal($this->getTaxedPromoPrice($country, $state, $cartTaxCalculator));
    }

    public function getTotalPrice(): float
    {
        return $this->lineTotal((float) $this->getPrice());
    }

    public function getTotalPromoPrice(): float
    {
        return $this->lineTotal((float) $this->getPromoPrice());
    }

    public function getTotalRealPrice(): float
    {
        return $this->lineTotal($this->getRealPrice());
    }

    /**
     * The line total as the cart and the order add it up, which is not always a
     * whole number of cents: under the sum of roundings the order rounds the sum
     * of its lines (Order::getTotalAmount()), not each line, so 1.25 kg at 14.82
     * counts for 18.525. A total of several lines is made of these.
     *
     * @throws PropelException
     */
    public function getSummedTotalRealTaxedPrice(Country $country, ?State $state = null, ?TaxCalculatorInterface $cartTaxCalculator = null): float
    {
        $unitPrice = 1 === (int) $this->getPromo()
            ? $this->getTaxedPromoPrice($country, $state, $cartTaxCalculator)
            : $this->getTaxedPrice($country, $state, $cartTaxCalculator);

        return $this->summedLineTotal($unitPrice);
    }

    /**
     * @see getSummedTotalRealTaxedPrice() the same, before taxes
     */
    public function getSummedTotalRealPrice(): float
    {
        return $this->summedLineTotal($this->getRealPrice());
    }

    /**
     * Turns a unit price into the line total shown and charged for the line,
     * rounded half up to the cent: the order charges 18.53 for a line of 18.525,
     * where a currency formatter rounding half to even would print 18.52.
     */
    private function lineTotal(float $unitPrice): float
    {
        return MoneyRounding::toTheCent($this->summedLineTotal($unitPrice));
    }

    /**
     * Turns a unit price into a line total, rounding where the shop's
     * order_rounding_mode says to round.
     *
     * Order::getTotalAmount() has to reach the same figure from the persisted
     * order lines, so any change here belongs there too.
     */
    private function summedLineTotal(float $unitPrice): float
    {
        if (ConfigQuery::isRoundingModeRoundingOfSums()) {
            return MoneyRounding::toTheCent($unitPrice * $this->getQuantity());
        }

        return MoneyRounding::toTheCent($unitPrice) * $this->getQuantity();
    }
}
