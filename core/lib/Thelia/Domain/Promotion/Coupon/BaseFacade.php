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

namespace Thelia\Domain\Promotion\Coupon;

use Propel\Runtime\Exception\PropelException;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Condition\ConditionEvaluator;
use Thelia\Core\HttpFoundation\Request;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Core\Security\SecurityContext;
use Thelia\Core\Template\Parser\ParserResolver;
use Thelia\Core\Template\ParserInterface;
use Thelia\Domain\Promotion\Coupon\Service\CartDiscountScope;
use Thelia\Domain\Promotion\Coupon\Service\CouponSaleUnitScope;
use Thelia\Domain\Taxation\TaxEngine\TaxEngine;
use Thelia\Model\Address;
use Thelia\Model\AddressQuery;
use Thelia\Model\Cart;
use Thelia\Model\Country;
use Thelia\Model\Coupon;
use Thelia\Model\CouponQuery;
use Thelia\Model\Currency;
use Thelia\Model\CurrencyQuery;
use Thelia\Model\Customer;
use Thelia\Model\State;

/**
 * Allow to assist in getting relevant data on the current application state.
 *
 * @author  Guillaume MOREL <gmorel@openstudio.fr>
 */
class BaseFacade implements FacadeInterface
{
    protected CouponFactory $couponFactory;
    protected ?Request $request;

    /**
     * Constructor.
     */
    public function __construct(
        protected SecurityContext $securityContext,
        protected TaxEngine $taxEngine,
        protected TranslatorInterface $translator,
        protected ParserResolver $parserResolver,
        protected RequestStack $requestStack,
        protected ConditionEvaluator $conditionEvaluator,
        protected EventDispatcherInterface $eventDispatcher,
    ) {
        $this->request = $requestStack->getMainRequest();
    }

    /**
     * Return a Cart a CouponManager can process.
     */
    public function getCart(): ?Cart
    {
        $scopedCart = CartDiscountScope::cart();

        if (null !== $scopedCart) {
            return $scopedCart;
        }

        /** @var Session $session */
        $session = $this->getRequest()->getSession();

        return $session->getSessionCart($this->getDispatcher());
    }

    /**
     * Return an Address a CouponManager can process.
     */
    public function getDeliveryAddress(): ?Address
    {
        try {
            return AddressQuery::create()->findPk(
                $this->getCart()
                    ?->getCartAddressRelatedByAddressDeliveryId()
                    ?->getAddressId()
            );
        } catch (\Exception $exception) {
            throw new \LogicException('Failed to get delivery address ('.$exception->getMessage().')', $exception->getCode(), $exception);
        }
    }

    /**
     * Return a Customer a CouponManager can process.
     */
    public function getCustomer(): ?Customer
    {
        if (null !== CartDiscountScope::cart()) {
            return CartDiscountScope::buyer();
        }

        return $this->securityContext->getCustomerUser();
    }

    /**
     * Return Checkout total price.
     */
    public function getCheckoutTotalPrice(): float
    {
        if (null !== $scopedCart = CartDiscountScope::cart()) {
            return $this->getCartTotalPrice() + (float) $scopedCart->getPostage();
        }

        return $this->getRequest()->getSession()->getOrder()->getTotalAmount();
    }

    /**
     * Return Checkout total postage (only) price.
     */
    public function getCheckoutPostagePrice(): float
    {
        if (null !== $scopedCart = CartDiscountScope::cart()) {
            return (float) $scopedCart->getPostage();
        }

        return (float) $this->getRequest()->getSession()->getOrder()->getPostage();
    }

    /**
     * Return Products total price.
     *
     * The lines a promotion offered are left out: what these totals feed are the
     * coupon conditions and effects, and a gift must never sustain the very
     * condition that grants it.
     *
     * @param bool $withItemsInPromo if true, the discounted items are included in the total
     */
    public function getCartTotalPrice(bool $withItemsInPromo = true): float
    {
        $total = 0;

        $cartItems = $this->getCart()?->getCartItems() ?? [];

        foreach ($cartItems as $cartItem) {
            if (1 === (int) $cartItem->getIsOffered()) {
                continue;
            }

            if ($withItemsInPromo || !$cartItem->getPromo()) {
                $total += $cartItem->getSummedTotalRealPrice();
            }
        }

        return (float) $total;
    }

    /**
     * The offered lines are left out, for the same reason as getCartTotalPrice().
     *
     * @throws PropelException
     */
    public function getCartTotalTaxPrice(bool $withItemsInPromo = true): float
    {
        $taxCountry = $this->getDeliveryCountry();
        $taxState = $this->getDeliveryState();
        $cartItems = $this->getCart()?->getCartItems() ?? [];

        $total = 0;

        foreach ($cartItems as $cartItem) {
            if (1 === (int) $cartItem->getIsOffered()) {
                continue;
            }

            if ($withItemsInPromo || !$cartItem->getPromo()) {
                $total += $cartItem->getSummedTotalRealTaxedPrice($taxCountry, $taxState);
            }
        }

        return $total;
    }

    /**
     * @return Country the delivery country
     */
    public function getDeliveryCountry(): Country
    {
        if (null !== $scopedCart = CartDiscountScope::cart()) {
            // The country the cart ships to, else the one of the buyer, else the shop's: the order
            // the tax engine follows for a session.
            return $scopedCart->getCartAddressRelatedByAddressDeliveryId()?->getCountry()
                ?? CartDiscountScope::buyer()?->getDefaultAddress()?->getCountry()
                ?? Country::getDefaultCountry();
        }

        return $this->taxEngine->getDeliveryCountry();
    }

    /**
     * The state of the delivery country above, for the taxes that depend on it.
     */
    public function getDeliveryState(): ?State
    {
        if (null !== $scopedCart = CartDiscountScope::cart()) {
            $cartAddress = $scopedCart->getCartAddressRelatedByAddressDeliveryId();

            return null !== $cartAddress?->getCountry()
                ? $cartAddress->getState()
                : CartDiscountScope::buyer()?->getDefaultAddress()?->getState();
        }

        return $this->taxEngine->getDeliveryState();
    }

    /**
     * FacadeInterface names the delivery country only: another implementation of it has no state to give.
     */
    public static function deliveryStateOf(FacadeInterface $facade): ?State
    {
        return $facade instanceof self ? $facade->getDeliveryState() : null;
    }

    /**
     * Return the Checkout currency EUR|USD.
     */
    public function getCheckoutCurrency(): string
    {
        return $this->getMainCurrency()->getCode();
    }

    /**
     * Return the number of Products in the Cart.
     *
     * The offered lines are left out, for the same reason as getCartTotalPrice():
     * a gift line counting as an article would sustain the very condition
     * (MatchForXArticles) that grants it.
     */
    public function getNbArticlesInCart(): int
    {
        $count = 0;

        foreach ($this->getCart()?->getCartItems() ?? [] as $cartItem) {
            if (1 !== (int) $cartItem->getIsOffered()) {
                ++$count;
            }
        }

        return $count;
    }

    public function getNbArticlesInCartIncludeQuantity(): int|float
    {
        $cartItems = $this->getCart()?->getCartItems() ?? [];
        $quantity = 0;

        foreach ($cartItems as $cartItem) {
            if (1 === (int) $cartItem->getIsOffered()) {
                continue;
            }

            $quantity += $cartItem->getQuantity();
        }

        return $quantity;
    }

    /**
     * @param string $code Coupon code
     */
    public function findOneCouponByCode(string $code): ?Coupon
    {
        // The promotion of that code on the sale unit the cart is priced for when the
        // unit has one, the national one otherwise.
        return CouponQuery::create()->findOneByCodeForSaleUnit($code, CouponSaleUnitScope::current());
    }

    /**
     * Return platform TranslatorInterface.
     */
    public function getTranslator(): TranslatorInterface
    {
        return $this->translator;
    }

    /**
     * Return platform Parser.
     */
    public function getParser(): ParserInterface
    {
        return $this->parserResolver->getParserByCurrentRequest();
    }

    /**
     * Return the main currency
     * THe one used to set prices in BackOffice.
     */
    public function getMainCurrency(): Currency
    {
        if (null !== $scopedCart = CartDiscountScope::cart()) {
            return $scopedCart->getCurrency() ?? Currency::getDefaultCurrency();
        }

        return $this->getRequest()->getSession()->getCurrency();
    }

    /**
     * Return request.
     */
    public function getRequest(): Request
    {
        if (!$this->request instanceof \Symfony\Component\HttpFoundation\Request) {
            // If the request is not set, we try to get it from the RequestStack again.
            $this->request = $this->requestStack->getMainRequest();
            if (!$this->request instanceof \Symfony\Component\HttpFoundation\Request) {
                throw new \LogicException('Request is not set. Please ensure that the RequestStack is properly configured.');
            }
        }

        return $this->request;
    }

    /**
     * Return Constraint Validator.
     */
    public function getConditionEvaluator(): ConditionEvaluator
    {
        return $this->conditionEvaluator;
    }

    /**
     * Return all available currencies.
     *
     * @return array of Currency
     */
    public function getAvailableCurrencies(): array
    {
        return CurrencyQuery::create()->find()->getData();
    }

    /**
     * Return the event dispatcher,.
     */
    public function getDispatcher(): EventDispatcherInterface
    {
        return $this->eventDispatcher;
    }

    /**
     * Add a coupon in session.
     */
    public function pushCouponInSession($couponCode): mixed
    {
        $consumedCoupons = $this->getRequest()->getSession()->getConsumedCoupons();

        if (!\in_array($couponCode, $consumedCoupons, true)) {
            // Prevent accumulation of the same Coupon on a Checkout
            $consumedCoupons[$couponCode] = $couponCode;

            return $this->getRequest()->getSession()->setConsumedCoupons($consumedCoupons);
        }

        return null;
    }
}
