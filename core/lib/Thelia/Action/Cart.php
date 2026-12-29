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

namespace Thelia\Action;

use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Exception\PropelException;
use Propel\Runtime\Propel;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Thelia\Core\Event\Cart\CartCheckoutEvent;
use Thelia\Core\Event\Cart\CartCreateEvent;
use Thelia\Core\Event\Cart\CartDuplicationEvent;
use Thelia\Core\Event\Cart\CartEvent;
use Thelia\Core\Event\Cart\CartItemQuantityAdjustedEvent;
use Thelia\Core\Event\Cart\CartPersistEvent;
use Thelia\Core\Event\Cart\CartRestoreEvent;
use Thelia\Core\Event\Cart\CartSaleUnitSwitchedEvent;
use Thelia\Core\Event\Currency\CurrencyChangeEvent;
use Thelia\Core\Event\Delivery\DeliveryPostageEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\HttpFoundation\Request as TheliaRequest;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Core\Security\SecurityContext;
use Thelia\Domain\Addressing\Service\AddressAccess;
use Thelia\Domain\Cart\Bundle\CartLineAvailability;
use Thelia\Domain\Cart\Exception\CartQuantityRefusedException;
use Thelia\Domain\Cart\Exception\NotEnoughStockException;
use Thelia\Domain\Cart\Exception\ProductNotAvailableException;
use Thelia\Domain\Cart\Exception\ProductWithoutPriceException;
use Thelia\Domain\Cart\Service\CartAddressService;
use Thelia\Domain\Cart\Service\CartLinePricer;
use Thelia\Domain\Cart\Service\CartLineVisibility;
use Thelia\Domain\Cart\Service\CartQuantityReconciler;
use Thelia\Domain\Catalog\Bundle\BundleComposition;
use Thelia\Domain\Catalog\Bundle\BundlePriceMode;
use Thelia\Domain\Catalog\Bundle\Exception\InvalidBundleCompositionException;
use Thelia\Domain\Catalog\Quantity\InvalidQuantityRuleException;
use Thelia\Domain\Catalog\Quantity\NotPositiveQuantityException;
use Thelia\Domain\Catalog\Quantity\QuantityPolicy;
use Thelia\Domain\Catalog\Quantity\QuantityRefusedException;
use Thelia\Domain\Catalog\Quantity\QuantityScale;
use Thelia\Domain\Catalog\Quantity\UnreadableQuantityException;
use Thelia\Domain\Catalog\Stock\SellableStock;
use Thelia\Domain\Catalog\Stock\StockReservationService;
use Thelia\Domain\Pricing\BundleEffectivePriceSource;
use Thelia\Domain\Pricing\PriceList\ApplicablePriceLists;
use Thelia\Domain\Pricing\PricingActivityChecker;
use Thelia\Domain\Quote\Cart\QuoteCartGuard;
use Thelia\Domain\Quote\Cart\QuoteCartLockedException;
use Thelia\Domain\Quote\Cart\QuoteCartSwitcher;
use Thelia\Domain\SaleUnit\Cart\CartLineChange;
use Thelia\Domain\SaleUnit\Pricing\SaleUnitPricingActivityChecker;
use Thelia\Domain\SaleUnit\SaleUnitContext;
use Thelia\Domain\SaleUnit\Stock\SaleUnitAvailableStock;
use Thelia\Domain\SaleUnit\Stock\SaleUnitStockResolver;
use Thelia\Domain\Shipping\ProductRule\CartShippingRules;
use Thelia\Domain\Shipping\ProductRule\ProductShippingRuleQuoter;
use Thelia\Domain\Shipping\Service\PostageTaxBreakdownCalculator;
use Thelia\Domain\TradeTerms\TradeTermsModuleFilter;
use Thelia\Log\Tlog;
use Thelia\Model\Address;
use Thelia\Model\AddressQuery;
use Thelia\Model\Base\CustomerQuery;
use Thelia\Model\Base\ProductSaleElementsQuery;
use Thelia\Model\Cart as CartModel;
use Thelia\Model\CartAddressQuery;
use Thelia\Model\CartItem;
use Thelia\Model\CartItemQuery;
use Thelia\Model\CartQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Currency as CurrencyModel;
use Thelia\Model\Customer as CustomerModel;
use Thelia\Model\Map\CartTableMap;
use Thelia\Model\ModuleQuery;
use Thelia\Model\OrderPostage;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\Tools\ProductPriceTools;
use Thelia\Module\Exception\DeliveryException;
use Thelia\Tools\TokenProvider;

/**
 * Class Cart where all actions are manage like adding, modifying or delete items.
 *
 * Class Cart
 *
 * @author Manuel Raynaud <manu@raynaud.io>
 */
class Cart extends BaseAction implements EventSubscriberInterface
{
    public function __construct(
        protected RequestStack $requestStack,
        protected TokenProvider $tokenProvider,
        protected SecurityContext $securityContext,
        protected ContainerInterface $container,
        protected CartAddressService $cartAddressService,
        protected PostageTaxBreakdownCalculator $postageTaxBreakdownCalculator,
        protected CartLinePricer $cartLinePricer,
        protected PricingActivityChecker $pricingActivityChecker,
        protected ?SaleUnitPricingActivityChecker $saleUnitPricingActivityChecker = null,
        protected ?SaleUnitAvailableStock $saleUnitAvailableStock = null,
        protected ?SaleUnitContext $saleUnitContext = null,
        protected ?SaleUnitStockResolver $saleUnitStockResolver = null,
        protected ?ProductShippingRuleQuoter $productShippingRuleQuoter = null,
        protected ?CartShippingRules $cartShippingRules = null,
        protected ?CartLineVisibility $cartLineVisibility = null,
        protected ?CartLineAvailability $cartLineAvailability = null,
        protected ?BundleEffectivePriceSource $bundleEffectivePriceSource = null,
        protected ?SellableStock $sellableStock = null,
        protected ?StockReservationService $stockReservation = null,
        protected ?QuantityPolicy $quantityPolicy = null,
        protected ?CartQuantityReconciler $cartQuantityReconciler = null,
        protected ?ApplicablePriceLists $applicablePriceLists = null,
        protected ?AddressAccess $addressAccess = null,
        protected ?TradeTermsModuleFilter $tradeTermsModuleFilter = null,
        protected ?QuoteCartGuard $quoteCartGuard = null,
        protected ?QuoteCartSwitcher $quoteCartSwitcher = null,
    ) {
    }

    /**
     * @throws PropelException
     */
    public function setDeliveryAddress(CartCheckoutEvent $event): void
    {
        $cart = $event->getCart();
        $addressId = $event->getDeliveryAddressId();
        if (!$addressId) {
            $cart->setAddressDeliveryId(null)
                ->save();

            return;
        }
        $address = $this->addressTheCustomerMayUse($cart, $addressId);

        if (!$address) {
            return;
        }
        $cartAddress = $this->cartAddressService->getOrCreateCartAddressFromAddress(
            $address,
            $cart->getCartAddressRelatedByAddressDeliveryId()
        );

        $cart
            ->setAddressDeliveryId($cartAddress->getId())
            ->save();
    }

    public function setDeliveryAddressManual(CartCheckoutEvent $event): void
    {
        $cart = $event->getCart();
        $cartAddress = $event->getCartAddress();
        if (null === $cartAddress) {
            $cart->setAddressDeliveryId(null)
                ->save();

            return;
        }
        if ($cartAddress->getId() === null) {
            $cartAddress->save();
        }
        $cart
            ->setAddressDeliveryId($cartAddress->getId())
            ->save();
    }

    public function setPaymentModule(CartCheckoutEvent $event): void
    {
        $cart = $event->getCart();
        $cart->setPaymentModuleId((int) $event->getPaymentModuleId());
        // Chosen with the module, so reset with it: a method stored through another
        // module cannot pay through this one.
        $cart->setCustomerPaymentMethodId($event->getCustomerPaymentMethodId());
        $cart->save();
    }

    public function setDeliveryModule(CartCheckoutEvent $event): void
    {
        $cart = $event->getCart();
        $cart->setDeliveryModuleId((int) $event->getDeliveryModuleId());
        $cart->save();
    }

    public function calculatePostage(CartCheckoutEvent $event, $eventName, EventDispatcherInterface $dispatcher): void
    {
        $cart = $event->getCart();
        $moduleId = $event->getDeliveryModuleId();
        // Postage is quoted on the address the cart ships to, which is the cart's
        // own copy in `cart_address`. Reading it off the cart also covers an
        // address typed in at checkout and never saved to the customer account.
        $deliveryAddressId = $cart->getAddressDeliveryId();

        if (null === $moduleId || null === $deliveryAddressId) {
            return;
        }

        try {
            $postage = $this->getPostageByDeliveryModuleId($cart, $dispatcher, $moduleId, $deliveryAddressId);
            $cart
                ->setPostage((string) $postage->getAmount())
                ->setPostageTax((string) ($postage->getAmountTax() ?? 0.0))
                ->setPostageTaxRuleTitle($postage->getTaxRuleTitle())
                ->save();
        } catch (\Exception) {
            // The module cannot ship this cart (no postage for its address, module
            // gone, virtual cart): CART_SET_DELIVERY_MODULE has already written it
            // on the cart, so it is taken off again with its postage. Left there,
            // the cart would go on to the payment with a carrier that never quoted.
            $cart
                ->setDeliveryModuleId(null)
                ->setPostage(null)
                ->setPostageTax('0')
                ->setPostageTaxRuleTitle(null)
                ->save();
        }
    }

    public function setInvoiceAddress(CartCheckoutEvent $event): void
    {
        $cart = $event->getCart();
        $addressId = $event->getInvoiceAddressId();
        if (!$addressId) {
            $cart->setAddressInvoiceId(null)
                ->save();

            return;
        }
        // A buyer of a company that has a billing address is invoiced there, whatever they chose.
        $address = $this->addressAccess?->billingAddressImposedOn($cart->getCustomerId())
            ?? $this->addressTheCustomerMayUse($cart, $addressId);
        if (!$address) {
            return;
        }

        $cartAddress = $this->cartAddressService->getOrCreateCartAddressFromAddress(
            $address,
            $cart->getCartAddressRelatedByAddressInvoiceId()
        );

        $cart
            ->setAddressInvoiceId($cartAddress->getId())
            ->save();
    }

    public function setInvoiceAddressManual(CartCheckoutEvent $event): void
    {
        $cart = $event->getCart();
        $cartAddress = $event->getCartAddress();
        if (null === $cartAddress) {
            $cart->setAddressInvoiceId(null)
                ->save();

            return;
        }
        if ($cartAddress->getId() === null) {
            $cartAddress->save();
        }
        $cart
            ->setAddressInvoiceId($cartAddress->getId())
            ->save();
    }

    public function persistCart(CartPersistEvent $event): void
    {
        $cart = $event->getCart();

        if ($cart->isNew()) {
            $cart
                ->setToken($this->generateCartCookieIdentifier())
                ->save();
            $this->getSession()->setSessionCart($cart);
        }
    }

    /**
     * add an article in the current cart.
     *
     * @throws PropelException
     * @throws ProductWithoutPriceException when nothing prices the sale element, so no line can be written
     * @throws QuoteCartLockedException     when the cart is the cart of a quote
     */
    public function addItem(CartEvent $event, $eventName, EventDispatcherInterface $dispatcher): void
    {
        $cart = $event->getCart();
        $this->quoteCartGuard?->refuseLineChange($cart);
        $append = $event->getAppend();
        $quantity = $event->getQuantity();

        if ($cart->isNew()) {
            $persistEvent = new CartPersistEvent($cart);
            $dispatcher->dispatch($persistEvent, TheliaEvents::CART_PERSIST);
        }

        if (null === $quantity || $quantity <= 0) {
            throw new \InvalidArgumentException('The quantity to add to the cart must be positive');
        }

        $productSaleElements = ProductSaleElementsQuery::create()->findPk($event->getProductSaleElementsId());

        if (null === $productSaleElements) {
            $event->setCartItem(null);

            return;
        }

        // The line describes one sale element; the product it belongs to follows from it,
        // whatever the request said, so the line, its price and its tax rule agree.
        $productId = $productSaleElements->getProductId();
        $event->setProductId($productId);

        // Search for an identical item in the cart
        $findItemEvent = clone $event;
        $dispatcher->dispatch($findItemEvent, TheliaEvents::CART_FINDITEM);

        $cartItem = $findItemEvent->getCartItem();
        $appends = $cartItem instanceof CartItem && $append;
        $bundleComposition = $event->getBundleComposition();

        // Whoever adds the line (the cart form, the API, a theme, a quick order through
        // CartFacade), what the line will hold is judged by the rules of its combination
        // here: refused with the valid quantities, never brought to them silently. A gift
        // a promotion adds is not sold, and is held to none of them.
        if (!$event->isOfferedByAPromotion()) {
            $this->assertTheRulesAccept(($appends ? (float) $cartItem->getQuantity() : 0.0) + $quantity, $productSaleElements);
        }

        // The stock of the sale unit the visitor buys from, when it keeps one: the
        // national counter may well cover a quantity the unit itself cannot sell.
        $ownStockQuantity = $this->saleUnitAvailableStock?->ownQuantity((int) $productSaleElements->getId());
        $saleUnitQuantity = $ownStockQuantity;
        $askedQuantity = ($appends ? (float) $cartItem->getQuantity() : 0.0) + $quantity;

        // The line of a bundle is supplied by its components, whose stock the guard of
        // CART_ADDITEM has already judged out loud (BundleCartAdditionGuard): the stock of the
        // sale element that stands for the bundle is never read.
        if (null !== $bundleComposition) {
            // Taken from the event when the guard asked; the line checks nothing when the shop does not.
            $saleUnitQuantity = ConfigQuery::checkAvailableStock()
                ? ($event->getBundleAvailability() ?? $this->cartLineAvailability?->forLineAskedBy($cart, $productSaleElements, $askedQuantity, $bundleComposition, $appends ? (int) $cartItem->getId() : null))
                : null;
        } else {
            // A new line is checked here, whoever adds it (the cart form, the API, a
            // module through CartFacade): nothing else stands between it and the cart.
            // An addition to a line on the national counter keeps the cap of
            // CartItem::addQuantity(), at the sellable quantity.
            $checkedHere = null !== $ownStockQuantity || !$appends;

            if ($checkedHere) {
                $askedQuantity += $this->quantityInOtherLines($cart, $productSaleElements, $appends ? $cartItem : null);
            }

            // What the cart may hold of the sale element, from the one place that decides it:
            // its stock, what its sale mode allows below zero, less what other carts reserve.
            // Null when nothing limits it.
            $sellableQuantity = $this->sellableQuantityFrom($productSaleElements, $cart, $ownStockQuantity ?? (float) $productSaleElements->getQuantity(), $askedQuantity, $checkedHere ? null : (int) $cartItem->getId());
            $saleUnitQuantity = $sellableQuantity ?? \INF;

            if ($checkedHere) {
                $this->assertStock($productSaleElements, $askedQuantity, $sellableQuantity);
            }
        }

        if ($appends) {
            $cartItem->addQuantity($quantity, $saleUnitQuantity);
        }

        // A gift a promotion adds is not a change of the customer, nor is an addition the stock caps
        // to nothing. Written before the line: the insertion of a line shares the lock of the row of
        // its cart, and two additions at once would each wait for the other to write that row.
        if (!$event->isOfferedByAPromotion() && (!$appends || $cartItem->isModified())) {
            $this->markAsChangedByTheCustomer($cart);
        }

        if ($appends) {
            $cartItem->save();
        } else {
            // The signature of doAddItem() is the one the classes extending this one override: a
            // line bought on a plan is written beside it.
            $cartItem = null === $event->getSubscriptionPlanId()
                ? $this->doAddItem($dispatcher, $cart, $productId, $productSaleElements, $quantity, $this->catalogPricesOf($productSaleElements, $cart), $bundleComposition)
                : $this->doAddPlanItem($dispatcher, $cart, $productId, $productSaleElements, $quantity, $event->getSubscriptionPlanId());
        }

        $this->settlePrices($cart);

        $event->setCartItem($cartItem);
    }

    /**
     * Delete specify article present into cart.
     *
     * @throws QuoteCartLockedException when the cart is the cart of a quote
     */
    public function deleteItem(CartEvent $event): void
    {
        if (null !== $cartItemId = $event->getCartItemId()) {
            $cart = $event->getCart();
            $this->quoteCartGuard?->refuseLineChange($cart);

            $cartItem = CartItemQuery::create()
                ->filterByCartId($cart->getId())
                ->filterById($cartItemId)
                ->findOne();

            if (null === $cartItem) {
                return;
            }

            if (1 === (int) $cartItem->getIsOffered()) {
                // An offered line belongs to the promotion that placed it: only the
                // reconciliation removes it, through its own direct writes.
                Tlog::getInstance()->warning(
                    \sprintf('Refused to delete cart item %d: it is an offered line', $cartItem->getId()),
                );

                return;
            }

            $held = $this->stockReservation?->heldLinesOf((int) $cart->getId(), (int) $cartItem->getId()) ?? [];

            // Before the line, as an addition does: see lockTheRowOf().
            $this->markAsChangedByTheCustomer($cart);
            $cartItem->delete();

            $this->stockReservation?->announceReleased((int) $cart->getId(), $held);

            // Force an update of the Cart object to provide
            // to other listeners an updated CartItem collection.
            $cart->clearCartItems();
        }
    }

    /**
     * Clear the cart.
     */
    public function clear(CartEvent $event): void
    {
        $cart = $event->getCart();
        $cartId = (int) $cart->getId();

        // The buyer who gives the cart of a quote up gets back the cart that was set aside for it.
        if ($this->quoteCartGuard?->isQuoteCart($cart) && $this->sessionHolds($cart)) {
            $this->quoteCartSwitcher?->restoreSetAside(null, $cart);
        }
        $held = $this->stockReservation?->heldLinesOf($cartId) ?? [];

        $cart->delete();

        $this->stockReservation?->announceReleased($cartId, $held);
    }

    /**
     * Modify article's quantity.
     *
     * don't use Form here just test the Request.
     *
     * @throws PropelException
     * @throws NotEnoughStockException
     * @throws ProductNotAvailableException when the quantity of a line the visitor no longer sees would grow
     * @throws QuoteCartLockedException     when the cart is the cart of a quote
     */
    public function changeItem(CartEvent $event, $eventName, EventDispatcherInterface $dispatcher): void
    {
        if ((null !== $cartItemId = $event->getCartItemId()) && (null !== $quantity = $event->getQuantity())) {
            $cart = $event->getCart();
            $this->quoteCartGuard?->refuseLineChange($cart);

            $cartItem = CartItemQuery::create()
                ->filterByCartId($cart->getId())
                ->filterById($cartItemId)
                ->findOne();

            if ($cartItem) {
                if (1 === (int) $cartItem->getIsOffered()) {
                    // An offered line belongs to the promotion that placed it: only the
                    // reconciliation changes its quantity, through its own direct writes.
                    Tlog::getInstance()->warning(
                        \sprintf('Refused to update cart item %d: it is an offered line', $cartItem->getId()),
                    );

                    return;
                }

                // A line the visitor no longer sees (a restriction written since, a sign-in
                // as somebody who sees less) may be reduced or removed, never increased.
                if ($quantity > (float) $cartItem->getQuantity() && $this->cartLineVisibility?->isLineHidden($cartItem)) {
                    throw new ProductNotAvailableException();
                }

                // Zero or less leaves the line as it was (CartItem::updateQuantity()).
                $productSaleElements = $cartItem->getProductSaleElements();

                if ($quantity > 0 && null !== $productSaleElements) {
                    $this->assertTheRulesAccept($quantity, $productSaleElements);
                }

                $quantityBefore = (float) $cartItem->getQuantity();
                $this->lockTheRowOf($cart);

                $event->setCartItem(
                    $this->updateQuantity($dispatcher, $cartItem, $quantity),
                );

                if ((float) $event->getCartItem()?->getQuantity() !== $quantityBefore) {
                    $this->markAsChangedByTheCustomer($cart);
                }

                $cart->clearCartItems();
                $this->settlePrices($cart);
            }
        }
    }

    /**
     * Takes the row of the cart before the row of its line, in the order of an addition and of the
     * order placement: in a transaction (the front API), a change and an addition at once would
     * otherwise hold one row each and wait for the other.
     */
    private function lockTheRowOf(CartModel $cart): void
    {
        CartQuery::create()->filterById($cart->getId())->select('Id')->lockForUpdate()->findOne();
    }

    /**
     * Moves the date of the cart: whoever looks for abandoned carts reads it, and writing a line
     * does not touch the row of its cart. The prices the shop refreshes and the gifts it reconciles
     * do not come through here.
     *
     * Only the date is written: saving the cart would write whatever else the request holds of it.
     */
    private function markAsChangedByTheCustomer(CartModel $cart): void
    {
        $now = new \DateTime();

        CartQuery::create()->filterById($cart->getId())->update(['UpdatedAt' => $now]);

        $cart->setUpdatedAt($now);
        $cart->resetModified(CartTableMap::COL_UPDATED_AT);
    }

    public function updateCart(CurrencyChangeEvent $event, $eventName, EventDispatcherInterface $dispatcher): void
    {
        $cart = $event->getRequest()->getSession()->getSessionCart($dispatcher);

        if ($cart instanceof CartModel) {
            $this->updateCartPrices($cart, $event->getCurrency());
        }
    }

    /**
     * The postage was quoted in the currency the visitor left: the carrier is asked again. The cart of
     * a quote, or of an approved order, keeps its currency and what was agreed with it.
     */
    public function quotePostageInTheNewCurrency(CurrencyChangeEvent $event, $eventName, EventDispatcherInterface $dispatcher): void
    {
        $cart = $event->getRequest()->getSession()->getSessionCart($dispatcher);

        if (!$cart instanceof CartModel
            || null === $cart->getDeliveryModuleId()
            || null !== $cart->getOrderApprovalRequestId()
            || $this->quoteCartGuard?->isQuoteCart($cart)) {
            return;
        }

        $dispatcher->dispatch(new CartCheckoutEvent($cart), TheliaEvents::CART_SET_POSTAGE);
    }

    /**
     * Refresh article's price.
     */
    public function updateCartPrices(CartModel $cart, CurrencyModel $currency): void
    {
        // The prices of a quote are in the currency it was written in: the cart stays there.
        // So are the prices an approver accepted, until the payment finds the cart changed since.
        if ($this->quoteCartGuard?->isQuoteCart($cart) || null !== $cart->getOrderApprovalRequestId()) {
            return;
        }

        $this->refreshCartItemPrices($cart, $currency);

        // update the currency cart
        $cart->setCurrencyId($currency->getId());
        $cart->save();
    }

    /**
     * Update the price, the promo price and the special offer status of the items of a cart, so that
     * they always reflect the current catalog prices, in the given currency.
     *
     * The catalog price rules and the reserved operations of the cart's customer are
     * settled here too, in one batch for the whole cart: a rule that has ended, a
     * customer taken out of a selection, an operation that is over, all fall back to
     * the catalog price on the next refresh, which is what makes a line written weeks
     * ago a price the shop still stands behind.
     *
     * With $bundleLinesOnly, only the lines priced by the components of a bundle are settled:
     * the other lines of the cart keep the price they hold, as they did before bundles existed.
     */
    protected function refreshCartItemPrices(CartModel $cart, CurrencyModel $currency, bool $bundleLinesOnly = false): void
    {
        $this->cartLinePricer->reprice($cart, $currency, $cart->getCustomer(), $bundleLinesOnly);
    }

    /**
     * Settle the rule and reserved prices of a cart that the visitor just changed.
     *
     * Signing in is not the only moment a price moves: a rule that opens or closes, a
     * customer taken out of a selection, an operation that ends, while the cart sits
     * open must not leave a stale price on the next line the visitor touches — and a
     * customer who has just become entitled should get theirs there. Guarded by
     * indexed, per-request memoised checks, so a shop with no rule and no reserved
     * operation running keeps the behaviour, and the queries, it had.
     */
    private function settlePrices(CartModel $cart): void
    {
        $customer = null === $cart->getCustomerId() ? null : $cart->getCustomer();

        // A quantity that moves a line to another tier of a price list moves its price: the lines
        // are read again, for the quantity the line holds now and not the one the cart loaded.
        $pricedByTiers = true === $this->applicablePriceLists?->anyFor($customer, $this->currencyOf($cart));

        if ($pricedByTiers
            || $this->pricingActivityChecker->mayPriceBeyondCatalogAsideFromBundles($customer)
            || $this->holdsSpecialOffer($cart)) {
            if ($pricedByTiers) {
                $cart->clearCartItems();
            }

            $this->refreshCartItemPrices($cart, $this->currencyOf($cart));

            return;
        }

        // The components of a bundle priced by them may have changed price since the line was
        // written; the other lines of the cart are none of their business, and a cart without a
        // bundle line is not touched, whatever the catalog sells.
        if ($this->pricingActivityChecker->hasComputedBundles() && $this->holdsBundleLine($cart)) {
            $this->refreshCartItemPrices($cart, $this->currencyOf($cart), true);
        }
    }

    /**
     * Whether the cart holds a line with a composition, asked of the database for the reason
     * holdsSpecialOffer() is.
     */
    private function holdsBundleLine(CartModel $cart): bool
    {
        if (null === $cartId = $cart->getId()) {
            return false;
        }

        return CartItemQuery::create()
            ->filterByCartId($cartId)
            ->filterByBundleComposition(null, Criteria::ISNOTNULL)
            ->exists();
    }

    /**
     * Whether a line of the cart still carries a special offer.
     *
     * The last rule of a shop being turned off, or deleted, leaves no rule to detect
     * and the line keeps the price that rule gave it. Reading what the cart already
     * holds is what tells the shop apart from one that never had a rule at all: the
     * refresh below then gives the line its catalog price back.
     */
    private function holdsSpecialOffer(CartModel $cart): bool
    {
        if (null === $cartId = $cart->getId()) {
            return false;
        }

        // Asked of the database, not of getCartItems(): loading the collection here
        // would freeze it in memory before the promotions have placed their lines.
        $query = CartItemQuery::create()
            ->filterByCartId($cartId)
            ->filterByPromo(1)
            ->filterByIsOffered(0);

        // A line of a bundle priced by its components is on offer by the discount of its bundle,
        // which settlePrices() follows on its own: it is not the trace of a rule. A fixed bundle is
        // priced as a product, by its sale element, and its offer ends the way the offer of a product
        // does. A shop without such a bundle has no line to leave out, and no join to pay for.
        if ($this->pricingActivityChecker->hasComputedBundles()) {
            $query
                ->useProductQuery()
                    ->filterByIsBundle(0)
                    ->_or()
                    ->filterByBundlePriceMode(BundlePriceMode::Computed->value, Criteria::NOT_EQUAL)
                ->endUse();
        }

        return $query->exists();
    }

    /**
     * The currency a cart is priced in, from the one place that decides it.
     *
     * The catalog prices of a line and the reserved price it is compared against are
     * read through this, so the two can never come from different currencies.
     */
    private function currencyOf(CartModel $cart): CurrencyModel
    {
        return $cart->getCurrency() ?? CurrencyModel::getDefaultCurrency();
    }

    /**
     * increase the quantity for an existing cartItem.
     *
     * @throws \Exception
     * @throws PropelException
     * @throws NotEnoughStockException
     */
    protected function updateQuantity(EventDispatcherInterface $dispatcher, CartItem $cartItem, float $quantity): CartItem
    {
        $cartItem->setDispatcher($dispatcher);
        // Zero or less leaves the line at its quantity, which is then the one checked (CartItem::updateQuantity()).
        $askedQuantity = $quantity > 0 ? $quantity : (float) $cartItem->getQuantity();
        $cartItem->updateQuantity($quantity, $this->availableQuantityOfLine($cartItem, $askedQuantity))->save();

        return $cartItem;
    }

    /**
     * The ceiling a line is checked against, when it is not the national counter of its sale
     * element: the stock of the sale unit the visitor buys from, or what the components of a
     * bundle can supply (the stock of the sale element standing for the bundle is never read).
     */
    private function availableQuantityOfLine(CartItem $cartItem, float $askedQuantity): ?float
    {
        $composition = $cartItem->getBundleCompositionValue();

        if (null !== $composition) {
            return $this->cartLineAvailability?->forLineAskedBy($cartItem->getCart(), $cartItem->getProductSaleElements(), $askedQuantity, $composition, (int) $cartItem->getId());
        }

        // The ceiling of a line is the sellable quantity of its sale element; a sale element that
        // sells without limit has none (INF), and a virtual product is never checked.
        $productSaleElements = $cartItem->getProductSaleElements();

        return $this->sellableQuantityOf($productSaleElements, $cartItem->getCart(), $askedQuantity, (int) $cartItem->getId()) ?? \INF;
    }

    /**
     * What a cart may hold of a sale element: the stock it sells from (the own stock of the
     * sale unit when it keeps one, the national counter otherwise), what the sale mode of the
     * sale element allows below zero, less what other carts keep reserved, and, when that does
     * not cover the quantity asked, what the unpaid order of the cart took. Null when nothing
     * limits it. Whether the shop checks the stock, and whether the product is virtual, is
     * the caller's to judge.
     */
    private function sellableQuantityOf(ProductSaleElements $productSaleElements, CartModel $cart, float $askedQuantity, int $lineId): ?float
    {
        return $this->sellableQuantityFrom(
            $productSaleElements,
            $cart,
            $this->saleUnitAvailableStock?->availableQuantity($productSaleElements) ?? (float) $productSaleElements->getQuantity(),
            $askedQuantity,
            $lineId,
        );
    }

    /** {@see sellableQuantityOf()}, the stock the cart sells from read already. */
    private function sellableQuantityFrom(ProductSaleElements $productSaleElements, CartModel $cart, float $physicalQuantity, float $askedQuantity, ?int $lineId): ?float
    {
        return ($this->sellableStock ?? SellableStock::withoutReservations())->forPseAskedBy($cart, $productSaleElements, $askedQuantity, $physicalQuantity, $lineId);
    }

    /**
     * @throws CartQuantityRefusedException when the rules of the combination do not sell this quantity
     */
    private function assertTheRulesAccept(float $quantity, ProductSaleElements $productSaleElements): void
    {
        try {
            ($this->quantityPolicy ?? new QuantityPolicy())->assertAcceptable($quantity, $productSaleElements);
        } catch (QuantityRefusedException $refusal) {
            throw CartQuantityRefusedException::byTheRules($refusal);
        } catch (NotPositiveQuantityException|UnreadableQuantityException|InvalidQuantityRuleException $refusal) {
            throw new CartQuantityRefusedException($refusal->getMessage(), previous: $refusal);
        }
    }

    private function quantityReconciler(): CartQuantityReconciler
    {
        return $this->cartQuantityReconciler ?? new CartQuantityReconciler($this->quantityPolicy ?? new QuantityPolicy(), $this->requestStack, $this->stockReservation);
    }

    /**
     * The units of a sale element the cart already holds in lines other than the one
     * being extended: they draw on the same stock as the line being checked.
     */
    private function quantityInOtherLines(CartModel $cart, ProductSaleElements $productSaleElements, ?CartItem $extendedLine): float
    {
        $lines = CartItemQuery::create()
            ->filterByCartId($cart->getId())
            ->filterByProductSaleElementsId($productSaleElements->getId());

        if (null !== $extendedLine) {
            $lines->filterById($extendedLine->getId(), Criteria::NOT_EQUAL);
        }

        $quantity = 0.0;

        foreach ($lines->find() as $line) {
            $quantity += (float) $line->getQuantity();
        }

        return $quantity;
    }

    /**
     * A line is refused beyond what the sale element may sell (its stock, the sale unit's
     * own stock when it keeps one, and what its sale mode allows below zero; null when it
     * sells without limit), unless the shop does not check the stock or the product is
     * virtual: the rule of the CartAdd form.
     *
     * @throws NotEnoughStockException
     */
    private function assertStock(ProductSaleElements $productSaleElements, float $requestedQuantity, ?float $availableQuantity): void
    {
        if (!ConfigQuery::checkAvailableStock()) {
            return;
        }

        $product = $productSaleElements->getProduct();

        if (0 !== (int) $product->getVirtual() || null === $availableQuantity || round($requestedQuantity, 6) <= round($availableQuantity, 6)) {
            return;
        }

        throw new NotEnoughStockException(\sprintf('Not enough stock for product %s', $product->getRef()));
    }

    /**
     * The catalog prices of a sale element in the currency of the cart, less the discount of the
     * customer: what {@see doAddItem()} has received since 3.3. Zero for a sale element the
     * catalog does not price, which doAddItem() refuses unless the line pricer prices it.
     */
    private function catalogPricesOf(ProductSaleElements $productSaleElements, CartModel $cart): ProductPriceTools
    {
        $customer = $cart->getCustomer();
        // getDiscount() maps a DECIMAL column and returns a string.
        $discount = null !== $customer && $customer->getDiscount() > 0 ? (float) $customer->getDiscount() : 0.0;

        try {
            return $productSaleElements->getPricesByCurrency($this->currencyOf($cart), $discount);
        } catch (\RuntimeException) {
            return new ProductPriceTools(0.0, 0.0);
        }
    }

    /**
     * try to attach a new item to an existing cart.
     *
     * @param ProductPriceTools $productPrices not read since 3.4, the line is priced by the CartLinePricer
     *                                         (price of the group, rules, operations, discounts); kept so
     *                                         that the classes extending this one keep their signature
     *
     * @throws ProductWithoutPriceException when nothing prices the sale element: no line is written
     */
    protected function doAddItem(
        EventDispatcherInterface $dispatcher,
        CartModel $cart,
        int $productId,
        ProductSaleElements $productSaleElements,
        float $quantity,
        ProductPriceTools $productPrices,
        ?BundleComposition $bundleComposition = null,
    ): CartItem {
        $cartItem = new CartItem();
        $cartItem->setDispatcher($dispatcher);
        $cartItem
            ->setCart($cart)
            ->setProductId($productId)
            ->setProductSaleElementsId($productSaleElements->getId())
            ->setQuantity($quantity)
            ->setBundleComposition($bundleComposition?->toCanonicalJson())
            ->setPriceEndOfLife(time() + ConfigQuery::read('cart.priceEOF', 60 * 60 * 24 * 30));

        // The line is the proof of the price the shop agreed to: an order is built
        // from it, so the price of the group, a rule or a reserved price has to be
        // written down here and not worked out again later, when it may well be over.
        if ([] === $this->cartLinePricer->price([$cartItem], $this->currencyOf($cart), $cart->getCustomer())) {
            // The guard of the addition judged the composition a moment ago: a bundle line that
            // cannot be priced now is refused, not written at the price of a catalog it is not sold by.
            if (null !== $bundleComposition) {
                throw InvalidBundleCompositionException::malformed(\sprintf('the composition proposed for product %d cannot be priced', $productId));
            }

            // Nothing prices this sale element (no price in the default currency): there is no
            // price to write on a line, so there is no line. Refused, not answered with an event
            // that holds no line: a module dispatching CART_ADDITEM reads the line it asked for.
            throw new ProductWithoutPriceException();
        }

        $cartItem->save();

        return $cartItem;
    }

    /**
     * Writes the line of a subscription: priced by its plan (the cart line pricer reads the plan
     * off the line), never by the catalog.
     *
     * @throws ProductWithoutPriceException when the plan has no price in the currency of the cart nor in the default one
     */
    private function doAddPlanItem(
        EventDispatcherInterface $dispatcher,
        CartModel $cart,
        int $productId,
        ProductSaleElements $productSaleElements,
        float $quantity,
        int $subscriptionPlanId,
    ): CartItem {
        $cartItem = new CartItem();
        $cartItem->setDispatcher($dispatcher);
        $cartItem
            ->setCart($cart)
            ->setProductId($productId)
            ->setProductSaleElementsId($productSaleElements->getId())
            ->setQuantity($quantity)
            ->setSubscriptionPlanId($subscriptionPlanId)
            ->setPriceEndOfLife(time() + ConfigQuery::read('cart.priceEOF', 60 * 60 * 24 * 30));

        if ([] === $this->cartLinePricer->price([$cartItem], $this->currencyOf($cart), $cart->getCustomer())) {
            throw new ProductWithoutPriceException();
        }

        $cartItem->save();

        return $cartItem;
    }

    /**
     * find a specific record in CartItem table using the Cart id, the product id
     * and the product_sale_elements id.
     *
     * @deprecated this method is deprecated. Dispatch a TheliaEvents::CART_FINDITEM instead
     */
    protected function findItem(int $cartId, int $productId, int $productSaleElementsId): ?CartItem
    {
        return CartItemQuery::create()
            ->filterByCartId($cartId)
            ->filterByProductId($productId)
            ->filterByProductSaleElementsId($productSaleElementsId)
            // A line a promotion offered is never the one a customer adds to: adding
            // the same product by hand must open a regular, paid line of its own.
            ->filterByIsOffered(0)
            ->findOne();
    }

    /**
     * Find a specific record in CartItem table using the current CartEvent.
     *
     * @param CartEvent $event the cart event
     */
    public function findCartItem(CartEvent $event): void
    {
        // Do not try to find a cartItem if one exists in the event, as previous event handlers
        // mays have put it in th event.
        if (
            !$event->getCartItem() instanceof CartItem && null !== $foundItem = CartItemQuery::create()
            ->filterByCartId($event->getCart()->getId())
            ->filterByProductId($event->getProductId())
            ->filterByProductSaleElementsId($event->getProductSaleElementsId())
            // A line a promotion offered is never the one a customer adds to: adding
            // the same product by hand must open a regular, paid line of its own.
            ->filterByIsOffered(0)
            // Two compositions of the same bundle are two lines.
            ->filterByBundleComposition(
                $event->getBundleComposition()?->toCanonicalJson(),
                null === $event->getBundleComposition() ? Criteria::ISNULL : Criteria::EQUAL,
            )
            ->findOne()
        ) {
            $event->setCartItem($foundItem);
        }
    }

    /**
     * Keeps the cart in step with the sale unit the visitor buys from.
     *
     * A cart remembers the unit it was last priced and stocked for. When the visitor
     * reaches another one (another domain, a store picker, a unit turned off), the
     * lines that unit cannot sell are removed, the quantities beyond its stock are
     * reduced, and every line takes the unit's price, before anything else reads the
     * cart. What changed is told by CART_SALE_UNIT_SWITCHED.
     *
     * A single shop, and a cart already on the current unit, compare two ids in
     * memory and stop there: no query.
     */
    public function followSaleUnit(CartEvent $event, $eventName, EventDispatcherInterface $dispatcher): void
    {
        if (null === $this->saleUnitContext || true === TheliaRequest::$isAdminEnv) {
            return;
        }

        $cart = $event->getCart();
        $saleUnitId = $this->currentSaleUnitId();
        $previousSaleUnitId = null === $cart->getSaleUnitId() ? null : (int) $cart->getSaleUnitId();

        if ($previousSaleUnitId === $saleUnitId) {
            return;
        }

        if ($cart->isNew()) {
            // Nothing priced or stocked yet: it is saved with the unit it is filled on.
            $cart->setSaleUnitId($saleUnitId);

            return;
        }

        $con = Propel::getWriteConnection(CartTableMap::DATABASE_NAME);
        $con->beginTransaction();

        try {
            // Settled first, and only if the cart is still where this request read it:
            // two requests of the same visitor may both find it on the old unit, and
            // the move belongs to the one that makes it. A listener reading the session
            // cart while the lines move then finds it on its unit and does not start over.
            $moved = CartQuery::create()
                ->filterById($cart->getId())
                ->filterBySaleUnitId($previousSaleUnitId, null === $previousSaleUnitId ? Criteria::ISNULL : Criteria::EQUAL)
                ->update(['SaleUnitId' => $saleUnitId], $con);

            if (1 !== $moved) {
                $con->commit();
                $cart->reload(false, $con);

                return;
            }

            $cart->setSaleUnitId($saleUnitId);
            $cart->resetModified(CartTableMap::COL_SALE_UNIT_ID);
            [$changes, $adjustments] = $this->switchLinesTo($cart, $saleUnitId);
            $con->commit();
        } catch (\Throwable $exception) {
            $con->rollBack();

            throw $exception;
        }

        $switched = new CartSaleUnitSwitchedEvent($cart, $previousSaleUnitId, $saleUnitId, $changes);
        $typedCouponCodes = $this->typedCouponCodes();

        if (null !== $typedCouponCodes) {
            // Read before the adjustments: each one prices the discount on the new unit,
            // and a code that names nothing there has left the session once they are told.
            $switched->setCouponCodesBeforeTheSwitch($typedCouponCodes);
        }

        foreach ($adjustments as $adjustment) {
            $dispatcher->dispatch($adjustment, TheliaEvents::CART_ITEM_QUANTITY_ADJUSTED);
        }

        $dispatcher->dispatch($switched, TheliaEvents::CART_SALE_UNIT_SWITCHED);
    }

    /**
     * @return list<string>|null null without a session: a command, a worker
     */
    private function typedCouponCodes(): ?array
    {
        $request = $this->requestStack->getMainRequest();

        if (null === $request || !$request->hasSession()) {
            return null;
        }

        $session = $request->getSession();

        return $session instanceof Session ? array_values((array) $session->getConsumedCoupons()) : null;
    }

    /**
     * A quantity cut down to the stock of the unit is then brought to the rules of its
     * combination, so that the cut never leaves a line off its step: the line is
     * removed when the valid quantity below the stock is below the smallest one sold.
     *
     * The lines that were removed, reduced or repriced, and the adjustments to tell once
     * the switch is saved.
     *
     * @return array{0: list<CartLineChange>, 1: list<CartItemQuantityAdjustedEvent>}
     */
    private function switchLinesTo(CartModel $cart, ?int $saleUnitId): array
    {
        $checkStock = ConfigQuery::checkAvailableStock();
        $reconciler = $this->quantityReconciler();
        $adjustments = [];
        /** @var array<int, array{0: CartItem, 1: float, 2: float}> $before line, quantity and price before, by line id */
        $before = [];
        $changes = [];

        foreach ($cart->getCartItems() as $cartItem) {
            // An offered line belongs to the promotion that placed it: the discount
            // reconciliation that follows the switch settles it.
            if (1 === (int) $cartItem->getIsOffered()) {
                continue;
            }

            // The line of a quote is what the shop and the buyer agreed on: the unit does not touch it.
            if (null !== $cartItem->getQuoteItemId()) {
                continue;
            }

            $productSaleElements = $cartItem->getProductSaleElements();

            if (null === $productSaleElements) {
                continue;
            }

            $quantity = (float) $cartItem->getQuantity();
            $price = $cartItem->getRealPrice();

            $composition = $cartItem->getBundleCompositionValue();

            if ($checkStock && (null !== $composition || 0 === (int) $productSaleElements->getProduct()->getVirtual())) {
                $available = null !== $composition && null !== $this->cartLineAvailability
                    ? $this->cartLineAvailability->forLineAskedBy($cart, $productSaleElements, $quantity, $composition, (int) $cartItem->getId())
                    : (($this->sellableStock ?? SellableStock::withoutReservations())->forPseAskedBy(
                        $cart,
                        $productSaleElements,
                        $quantity,
                        $this->saleUnitStockResolver?->availableQuantity(
                            $saleUnitId,
                            (int) $productSaleElements->getId(),
                            (float) $productSaleElements->getQuantity(),
                        ),
                        (int) $cartItem->getId(),
                    ) ?? \INF);

                if ($available <= 0) {
                    $changes[] = $this->lineChange($cartItem, $quantity, 0.0, $price, $price);
                    $held = $this->stockReservation?->heldLinesOf((int) $cart->getId(), (int) $cartItem->getId()) ?? [];
                    $cartItem->delete();
                    $this->stockReservation?->announceReleased((int) $cart->getId(), $held);

                    continue;
                }

                $kept = min($quantity, $available);
            } else {
                $kept = $quantity;
            }

            $decision = $reconciler->decide($productSaleElements, $kept);

            if (null !== $decision) {
                $adjustments[] = new CartItemQuantityAdjustedEvent($cartItem, $decision);

                if ($decision->removesTheLine()) {
                    $changes[] = $this->lineChange($cartItem, $quantity, 0.0, $price, $price);
                    $held = $this->stockReservation?->heldLinesOf((int) $cart->getId(), (int) $cartItem->getId()) ?? [];
                    $cartItem->delete();
                    $this->stockReservation?->announceReleased((int) $cart->getId(), $held);

                    continue;
                }

                $kept = (float) $decision->quantity;
            }

            if (QuantityScale::micro($kept) !== QuantityScale::micro($quantity)) {
                $cartItem->setQuantity($kept)->save();
            }

            $before[(int) $cartItem->getId()] = [$cartItem, $quantity, $price];
        }

        $cart->clearCartItems();
        $this->refreshCartItemPrices($cart, $this->currencyOf($cart));

        foreach ($cart->getCartItems() as $cartItem) {
            if (!isset($before[(int) $cartItem->getId()])) {
                continue;
            }

            [, $previousQuantity, $previousPrice] = $before[(int) $cartItem->getId()];
            $change = $this->lineChange(
                $cartItem,
                $previousQuantity,
                (float) $cartItem->getQuantity(),
                $previousPrice,
                $cartItem->getRealPrice(),
            );

            if ($change->hasChanged()) {
                $changes[] = $change;
            }
        }

        return [$changes, $adjustments];
    }

    private function lineChange(CartItem $cartItem, float $previousQuantity, float $quantity, float $previousPrice, float $price): CartLineChange
    {
        return new CartLineChange(
            (int) $cartItem->getProductSaleElementsId(),
            (int) $cartItem->getProductId(),
            (string) $cartItem->getProduct()->getRef(),
            $previousQuantity,
            $quantity,
            $previousPrice,
            $price,
        );
    }

    private function isOnTheCurrentSaleUnit(CartModel $cart): bool
    {
        if (null === $this->saleUnitContext || true === TheliaRequest::$isAdminEnv) {
            return true;
        }

        $saleUnitId = $cart->getSaleUnitId();

        return (null === $saleUnitId ? null : (int) $saleUnitId) === $this->currentSaleUnitId();
    }

    private function currentSaleUnitId(): ?int
    {
        $saleUnitId = $this->saleUnitContext?->getSaleUnit()?->getId();

        return null === $saleUnitId ? null : (int) $saleUnitId;
    }

    /**
     * Search if cart already exists in session. If not try to restore it from the cart cookie,
     * or duplicate an old one.
     */
    public function restoreCurrentCart(CartRestoreEvent $cartRestoreEvent, $eventName, EventDispatcherInterface $dispatcher): void
    {
        $cookieName = ConfigQuery::read('cart.cookie_name', 'thelia_cart');
        $persistentCookie = (int) ConfigQuery::read('cart.use_persistent_cookie', 1);
        $request = $this->requestStack->getMainRequest();

        $cart = null;

        if ($request?->cookies->has($cookieName) && $persistentCookie === 1) {
            $cart = $this->managePersistentCart($cartRestoreEvent, $cookieName, $dispatcher);
        } elseif (1 !== $persistentCookie) {
            $cart = $this->manageNonPersistentCookie($cartRestoreEvent, $dispatcher);
        }

        // Still no cart ? Create a new one.
        if (!$cart instanceof CartModel) {
            $cart = $this->dispatchNewCart($dispatcher);
        }

        if ($cart->getCurrency()) {
            $this->getSession()->setCurrency($cart->getCurrency());
        }

        // A cart found again by its cookie may hold lines the visitor who owns it now does not see
        // (a restriction written since, a customer group signed in through the remember-me).
        // The discount, the lines a promotion offered and the postage follow them once the
        // session holds the cart (Session::getSessionCart), not here: the listeners read it.
        if (!$cart->isNew() && [] !== ($this->cartLineVisibility?->removeHiddenLines($cart) ?? [])) {
            $cartRestoreEvent->markLinesRemoved();
        }

        // A restored cart may have been filled under other rules: its lines are brought
        // to the rules of today, and CART_ITEM_QUANTITY_ADJUSTED tells which.
        if (!$cart->isNew()) {
            $this->quantityReconciler()->reconcile($cart, $dispatcher);
        }

        // A restored cart may have been created a long time ago: bring the price and the special offer
        // status of its items back in line with the current catalog. A cart of another sale unit is
        // left to followSaleUnit(), which reprices it and tells what changed.
        if (!$cart->isNew() && $this->isOnTheCurrentSaleUnit($cart)) {
            $this->refreshCartItemPrices($cart, $cart->getCurrency() ?: $this->getSession()->getCurrency(true));
        }

        $cartRestoreEvent->setCart($cart);
    }

    /**
     * The cart token is not saved in a cookie, if the cart is present in session, we just change the customer id
     * if needed or create duplicate the current cart if the customer is not the same as customer already present in
     * the cart.
     *
     * @throws \Exception
     * @throws PropelException
     */
    protected function manageNonPersistentCookie(CartRestoreEvent $cartRestoreEvent, EventDispatcherInterface $dispatcher): CartModel
    {
        $cart = $cartRestoreEvent->getCart();

        if (!$cart instanceof CartModel) {
            $cart = $this->dispatchNewCart($dispatcher);
        } else {
            $cart = $this->manageCartDuplicationAtCustomerLogin($cart, $dispatcher);
        }

        return $cart;
    }

    protected function validateAddressOwnership(CartModel $cart, int $addressId): bool
    {
        if (!$cart->getCustomerId()) {
            return false;
        }

        return null !== $this->addressTheCustomerMayUse($cart, $addressId);
    }

    /**
     * The address of the address book the customer of the cart may choose: one of theirs or, for
     * the buyer of a company, one shared with it.
     */
    private function addressTheCustomerMayUse(CartModel $cart, int $addressId): ?Address
    {
        if (null !== $this->addressAccess) {
            return $this->addressAccess->find($cart->getCustomerId(), $addressId);
        }

        return AddressQuery::create()
            ->filterByCustomerId($cart->getCustomerId())
            ->filterById($addressId)
            ->findOne();
    }

    /**
     * The cart token is saved in a cookie so we try to retrieve it. Then the customer is checked.
     *
     * @throws \Exception
     * @throws PropelException
     */
    protected function managePersistentCart(CartRestoreEvent $cartRestoreEvent, string $cookieName, EventDispatcherInterface $dispatcher): ?CartModel
    {
        $request = $this->requestStack->getMainRequest();

        // The cart cookie exists -> get the cart token
        $token = $request?->cookies->get($cookieName);
        $cart = null;
        // Check if a cart exists for this token
        if ($token && null !== $cart = CartQuery::create()->findOneByToken($token)) {
            $cart = $this->manageCartDuplicationAtCustomerLogin($cart, $dispatcher);
        }

        return $cart;
    }

    protected function manageCartDuplicationAtCustomerLogin(CartModel $cart, EventDispatcherInterface $dispatcher): CartModel
    {
        // The cart of a quote is never copied (the copy would be an ordinary cart, priced from the
        // catalog) and never handed back to a session that did not ask for it: a buyer who left it,
        // or never ordered it, signs in on their own cart, the one that was set aside for the quote
        // or else an empty one. The quote stays accepted, and its cart is built again when the buyer
        // goes back to pay it. Nor is the cart rebuilt from an approved request, whose link gives it again.
        if (null !== $cart->getOrderApprovalRequestId() || $this->quoteCartGuard?->isQuoteCart($cart)) {
            $buyer = $this->getSession()->getCustomerUser();
            $setAside = $buyer instanceof CustomerModel && $cart->getCustomerId() === $buyer->getId()
                ? $this->quoteCartSwitcher?->restoreSetAside(null, $cart)
                : null;

            return $setAside ?? $this->dispatchNewCart($dispatcher);
        }

        /** @var CustomerModel $customer */
        if (null !== $customer = $this->getSession()->getCustomerUser()) {
            // Check if we have to duplicate the existing cart.

            $duplicateCart = true;

            // A customer is logged in.
            // If the customer has a discount, whe have to duplicate the cart,
            // so that the discount will be applied to the products in cart.
            //
            // A shop running a reserved operation or a rule for named customers has
            // to reprice the cart at sign-in for the same reason: what the visitor
            // filled it with is the public price, and the customer they turned out to
            // be may be entitled to better. So does a shop where a customer group has a
            // discount or prices of its own: the customer signing in may belong to it,
            // which the visitor's cart does not know. The checks are indexed queries,
            // memoised for the request, so a shop with none keeps the behaviour it had.
            $needsRepricing = $this->pricingActivityChecker->pricesDependOnWhoIsAsking($customer);

            if (null === $cart->getCustomerId() && (!$needsRepricing || 0 === $cart->countCartItems())) {
                // Nothing to reprice, or an empty cart: there's no need to duplicate.
                $duplicateCart = false;
            }

            if ($duplicateCart) {
                // Duplicate the cart
                $cart = $this->duplicateCart($dispatcher, $cart, $customer);
            } else {
                // No duplication required, just assign the cart to the customer
                $cart->setCustomerId($customer->getId())->save();
            }
        } elseif (null !== $cart->getCustomerId()) {
            // The cart belongs to another user
            if (0 === $cart->countCartItems()) {
                // No items in cart, assign it to nobody.
                $cart->setCustomerId(null)->save();
            } else {
                // Some itemls in cart, duplicate it without assigning a customer ID.
                $cart = $this->duplicateCart($dispatcher, $cart);
            }
        }

        return $cart;
    }

    /**
     * @param int $deliveryAddressId id of the cart's delivery address, in `cart_address`
     *
     * @throws PropelException
     */
    protected function getPostageByDeliveryModuleId(
        CartModel $cart,
        EventDispatcherInterface $dispatcher,
        int $moduleId,
        int $deliveryAddressId,
    ): OrderPostage {
        $deliveryModule = ModuleQuery::create()->filterById($moduleId)->findOne();

        if (null === $deliveryModule) {
            throw new DeliveryException(\sprintf('Delivery module #%d not found', $moduleId));
        }

        // A carrier a product of the cart refuses does not quote for it, so a product
        // added after the carrier was chosen takes that carrier off the cart.
        if ($this->cartShippingRules?->for($cart)->excludes((int) $deliveryModule->getId())) {
            throw new DeliveryException(\sprintf('Delivery module %s is excluded by a product of the cart', $deliveryModule->getCode()));
        }

        // Same for a carrier the trade terms of the customer close: it is taken off the cart.
        if (false === $this->tradeTermsModuleFilter?->isDeliveryModuleAllowed((int) $deliveryModule->getId(), $cart->getCustomer())) {
            throw new DeliveryException(\sprintf('Delivery module %s is closed by the trade terms of the customer', $deliveryModule->getCode()));
        }

        $moduleInstance = $deliveryModule->getDeliveryModuleInstance($this->container);

        $cartAddress = CartAddressQuery::create()->findPk($deliveryAddressId);

        if (!$cartAddress) {
            throw new \Exception('Delivery address not found !');
        }

        if (true === $cart->isVirtual() && false === $moduleInstance->handleVirtualProductDelivery()) {
            throw new \Exception('Virtual product delivery failed ! ');
        }

        $country = $cartAddress->getCountry();
        $state = $cartAddress->getState();

        // Delivery modules receive the customer address when the cart address was
        // copied from one; country and state come from the cart address either way.
        $deliveryAddress = $cartAddress->getAddress();

        $askCarrier = static function (CartModel $quotedCart) use ($moduleInstance, $deliveryAddress, $country, $state, $dispatcher, $deliveryModule): OrderPostage {
            $deliveryPostageEvent = new DeliveryPostageEvent($moduleInstance, $quotedCart, $deliveryAddress, $country, $state);

            $dispatcher->dispatch(
                $deliveryPostageEvent,
                TheliaEvents::MODULE_DELIVERY_GET_POSTAGE
            );

            // A module that does not serve this cart quotes nothing, which is not the
            // same as quoting a free delivery.
            if (!$deliveryPostageEvent->isValidModule()) {
                throw new DeliveryException(\sprintf('Delivery module %s is not available for this cart', $deliveryModule->getCode()));
            }

            $postage = $deliveryPostageEvent->getPostage();

            return $postage instanceof OrderPostage ? $postage : new OrderPostage();
        };

        // The shipping rules of the products: the carrier prices what it carries, the
        // surcharges come on top.
        $postage = null !== $this->productShippingRuleQuoter
            ? $this->productShippingRuleQuoter->quote($deliveryModule, $cart, $country, $state, $askCarrier)
            : $askCarrier($cart);

        if (!$postage instanceof OrderPostage) {
            return new OrderPostage();
        }

        // The delivery module quotes a postage under a single tax rule; whether
        // that tax follows the goods instead is a shop decision, and the cart is
        // only known here. Doing it on the way out keeps buildOrderPostage()'s
        // signature intact, so no delivery module has to change.
        $this->postageTaxBreakdownCalculator->applyToPostage($postage, $cart, $country, $state);

        return $postage;
    }

    protected function dispatchNewCart(EventDispatcherInterface $dispatcher): CartModel
    {
        $cartCreateEvent = new CartCreateEvent();

        $dispatcher->dispatch($cartCreateEvent, TheliaEvents::CART_CREATE_NEW);

        return $cartCreateEvent->getCart();
    }

    /**
     * Create a new, empty cart object, and assign it to the current customer, if any.
     */
    public function createEmptyCart(CartCreateEvent $cartCreateEvent): void
    {
        // A buyer who leaves the cart of a quote (ordered, or paid) finds the cart that was set aside
        // for it, not an empty one.
        $setAside = $this->quoteCartSwitcher?->restoreSetAside();

        if (null !== $setAside) {
            $cartCreateEvent->setCart($setAside);

            return;
        }

        $cart = new CartModel();

        $cart->setCurrency($this->getSession()->getCurrency(true));
        $cart->setSaleUnitId($this->currentSaleUnitId());

        /** @var CustomerModel $customer */
        if (null !== $customer = $this->getSession()->getCustomerUser()) {
            $cart->setCustomer(CustomerQuery::create()->findPk($customer->getId()));
        }

        $this->getSession()->setSessionCart($cart);

        if (1 === (int) ConfigQuery::read('cart.use_persistent_cookie', 1) && $this->hasCartCookieToDrop()) {
            // set cart_use_cookie to "" to remove the cart cookie
            // see Thelia\Core\EventListener\ResponseListener
            $this->getSession()->set('cart_use_cookie', '');
        }

        $cartCreateEvent->setCart($cart);
    }

    /**
     * A cart cookie the browser sent, or one this request is about to set: there is nothing to
     * drop for a visitor who has neither.
     */
    private function hasCartCookieToDrop(): bool
    {
        $cookieName = ConfigQuery::read('cart.cookie_name', 'thelia_cart');

        return true === $this->requestStack->getMainRequest()?->cookies->has($cookieName)
            || null !== $this->getSession()->get('cart_use_cookie');
    }

    /**
     * Duplicate an existing Cart. If a customer ID is provided the created cart will be attached to this customer.
     */
    protected function duplicateCart(EventDispatcherInterface $dispatcher, CartModel $cart, ?CustomerModel $customer = null): CartModel
    {
        $newCart = $cart->duplicate(
            $this->generateCartCookieIdentifier(),
            $customer,
            $this->getSession()->getCurrency(),
            $dispatcher,
            $this->saleUnitStockResolver,
            $this->cartLineAvailability,
            $this->cartLinePricer,
            $this->stockReservation,
        );

        $cartEvent = new CartDuplicationEvent($newCart, $cart);
        $dispatcher->dispatch($cartEvent, TheliaEvents::CART_DUPLICATE);

        return $cartEvent->getDuplicatedCart();
    }

    /**
     * Generate the cart cookie identifier, or return null if the cart is only managed in the session object,
     * not in a client cookie.
     */
    protected function generateCartCookieIdentifier(): ?string
    {
        $id = null;

        if (1 === (int) ConfigQuery::read('cart.use_persistent_cookie', 1)) {
            $id = $this->tokenProvider->getToken();
            $this->getSession()->set('cart_use_cookie', $id);
        }

        return $id;
    }

    public static function getSubscribedEvents(): array
    {
        return [
            TheliaEvents::CART_SET_DELIVERY_ADDRESS => ['setDeliveryAddress', 128],
            TheliaEvents::CART_SET_DELIVERY_ADDRESS_MANUAL => ['setDeliveryAddressManual', 128],
            TheliaEvents::CART_SET_DELIVERY_MODULE => ['setDeliveryModule', 128],
            TheliaEvents::CART_SET_POSTAGE => ['calculatePostage', 128],
            TheliaEvents::CART_SET_INVOICE_ADDRESS => ['setInvoiceAddress', 128],
            TheliaEvents::CART_SET_INVOICE_ADDRESS_MANUAL => ['setInvoiceAddressManual', 128],
            TheliaEvents::CART_SET_PAYMENT_MODULE => ['setPaymentModule', 128],
            TheliaEvents::CART_PERSIST => ['persistCart', 128],
            TheliaEvents::CART_RESTORE_CURRENT => ['restoreCurrentCart', 128],
            TheliaEvents::CART_FOLLOW_SALE_UNIT => ['followSaleUnit', 128],
            TheliaEvents::CART_CREATE_NEW => ['createEmptyCart', 128],
            TheliaEvents::CART_ADDITEM => ['addItem', 128],
            TheliaEvents::CART_FINDITEM => ['findCartItem', 128],
            TheliaEvents::CART_DELETEITEM => ['deleteItem', 128],
            TheliaEvents::CART_UPDATEITEM => ['changeItem', 128],
            TheliaEvents::CART_CLEAR => ['clear', 128],
            // The postage is asked again once the lines (128) and the discount (Action\Coupon, 10)
            // are in the new currency.
            TheliaEvents::CHANGE_DEFAULT_CURRENCY => [['updateCart', 128], ['quotePostageInTheNewCurrency', 5]],
        ];
    }

    private function sessionHolds(CartModel $cart): bool
    {
        $request = $this->requestStack->getMainRequest();

        return null !== $request && $request->hasSession() && (int) $request->getSession()->get(Session::SESSION_CART_ID_NAME) === (int) $cart->getId();
    }

    protected function getSession(): Session
    {
        /** @var Session $session */
        $session = $this->requestStack->getMainRequest()?->getSession();

        if (null === $session) {
            throw new \RuntimeException('No session available');
        }

        return $session;
    }
}
