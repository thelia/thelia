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

namespace Thelia\Domain\Cart\Service;

use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\Cart\CartItemQuantityAdjustedEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Catalog\Quantity\InvalidQuantityRuleException;
use Thelia\Domain\Catalog\Quantity\NotPositiveQuantityException;
use Thelia\Domain\Catalog\Quantity\QuantityDecision;
use Thelia\Domain\Catalog\Quantity\QuantityPolicy;
use Thelia\Domain\Catalog\Quantity\QuantityRule;
use Thelia\Domain\Catalog\Quantity\QuantityRuleResolver;
use Thelia\Domain\Catalog\Quantity\UnreadableQuantityException;
use Thelia\Domain\Catalog\Stock\StockReservationService;
use Thelia\Domain\Promotion\Coupon\Type\FreeProduct;
use Thelia\Model\Cart;
use Thelia\Model\CartItem;
use Thelia\Model\CartItemQuery;
use Thelia\Model\Customer;
use Thelia\Model\ProductSaleElements;

/**
 * Brings the lines of a cart read back to the rules of their combination: a cart
 * restored from its cookie or duplicated at sign-in, a cart whose combinations were
 * given other rules since it was filled. Nobody is asking for a quantity here, so
 * nothing is refused: a line off the rules is brought down to the valid quantity below
 * it, or removed when even that is below the smallest quantity sold, and
 * CART_ITEM_QUANTITY_ADJUSTED tells which and why.
 *
 * A line a promotion offers is not sold: it is left to the promotion. So is the gift of
 * a free product coupon, an ordinary line priced at zero by the discount, which only the
 * session of the buyer knows to be the gift.
 */
final readonly class CartQuantityReconciler
{
    public function __construct(
        private QuantityPolicy $quantityPolicy = new QuantityPolicy(),
        private ?RequestStack $requestStack = null,
        private ?StockReservationService $stockReservation = null,
        private ?QuantityRuleResolver $quantityRuleResolver = null,
    ) {
    }

    /**
     * One query for the lines and their combinations, and a write only for a line
     * that changes.
     *
     * @return list<CartItemQuantityAdjustedEvent> the lines adjusted or removed, as dispatched
     */
    public function reconcile(Cart $cart, EventDispatcherInterface $dispatcher): array
    {
        if (null === $cart->getId()) {
            return [];
        }

        $adjusted = [];
        $gifts = $this->freeProductGifts();
        $lines = CartItemQuery::create()
            ->filterByCartId($cart->getId())
            ->joinWithProductSaleElements()
            ->find();
        $customer = null === $cart->getCustomerId() ? null : $cart->getCustomer();
        $this->warm($lines, $customer);

        foreach ($lines as $line) {
            if (1 === (int) $line->getIsOffered() || \in_array((int) $line->getId(), $gifts, true)) {
                continue;
            }

            $decision = $this->decide($line->getProductSaleElements(), (float) $line->getQuantity(), $customer);

            if (null === $decision) {
                continue;
            }

            $this->apply($line, $decision);
            $event = new CartItemQuantityAdjustedEvent($line, $decision);
            $dispatcher->dispatch($event, TheliaEvents::CART_ITEM_QUANTITY_ADJUSTED);
            $adjusted[] = $event;
        }

        if ([] !== $adjusted) {
            $cart->clearCartItems();
        }

        return $adjusted;
    }

    /**
     * @return list<int> the lines the free product coupons of the session hold as their gift
     */
    private function freeProductGifts(): array
    {
        $request = $this->requestStack?->getMainRequest();

        return null !== $request && $request->hasSession() ? FreeProduct::giftCartItemIds($request->getSession()) : [];
    }

    /**
     * What the rules make of a quantity read back, null when they keep it as it is. A
     * quantity of zero or less, or rules that cannot decide (written around the
     * validation of the combination), are no business of the rules: the line is left.
     */
    public function decide(?ProductSaleElements $productSaleElements, float $quantity, ?Customer $customer = null): ?QuantityDecision
    {
        if (null === $productSaleElements) {
            return null;
        }

        try {
            $rule = $this->quantityRuleResolver?->ruleFor($productSaleElements, $customer) ?? QuantityRule::ofCatalog($productSaleElements);
            $decision = $this->quantityPolicy->normalize($quantity, $rule);
        } catch (NotPositiveQuantityException|UnreadableQuantityException|InvalidQuantityRuleException) {
            return null;
        }

        return $decision->isAdjusted() || $decision->removesTheLine() ? $decision : null;
    }

    /**
     * @param iterable<CartItem> $lines
     */
    private function warm(iterable $lines, ?Customer $customer): void
    {
        if (null === $this->quantityRuleResolver) {
            return;
        }

        $saleElements = [];

        foreach ($lines as $line) {
            if (null !== $productSaleElements = $line->getProductSaleElements()) {
                $saleElements[] = $productSaleElements;
            }
        }

        try {
            $this->quantityRuleResolver->rulesFor($saleElements, $customer);
        } catch (InvalidQuantityRuleException) {
        }
    }

    /**
     * Saves the quantity the decision keeps, or deletes the line it removes.
     */
    public function apply(CartItem $line, QuantityDecision $decision): void
    {
        if (null === $decision->quantity) {
            // A line that held stock goes with its release told to the listeners of the reservations.
            $cartId = (int) $line->getCartId();
            $held = $this->stockReservation?->heldLinesOf($cartId, (int) $line->getId()) ?? [];
            $line->delete();
            $this->stockReservation?->announceReleased($cartId, $held);

            return;
        }

        $line->setQuantity($decision->quantity)->save();
    }
}
