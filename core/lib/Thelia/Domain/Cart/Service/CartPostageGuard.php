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

use Thelia\Domain\Cart\Exception\CartPostageChangedException;
use Thelia\Domain\OrderApproval\Service\OrderApprovalPlacement;
use Thelia\Domain\Promotion\Coupon\Service\CouponManager;
use Thelia\Domain\Quote\Cart\QuoteCartGuard;
use Thelia\Domain\Shipping\Service\PostageHandler;
use Thelia\Model\Cart;

/**
 * Keeps an order from being written with a delivery nobody offered.
 *
 * A coupon that offers the delivery takes the postage off the cart (it becomes null) when the
 * carrier is chosen. If the coupon expires before the payment, it is dropped without a word
 * and nothing gives the postage back: the order would be written free of delivery with no
 * coupon to explain it. So a cart that carries a carrier, an address and no postage is checked
 * at the start of the payment: when no coupon offers the delivery any more, the postage is
 * quoted again and the placement stops, and what the buyer confirms next is what the
 * delivery costs.
 *
 * The same goes for a cart that carries the surcharges of its products alone, which is what a free-delivery
 * coupon leaves on a cart whose products have some: the delivery is quoted again, and owed once the postage
 * moves.
 *
 * Everything else is left as it is: a cart that has another postage, a cart a coupon still covers,
 * the cart of a quote (its postage is the one that was agreed), a cart that still holds what an
 * approver accepted (it is ordered at the postage of the request), a cart with no carrier or no
 * address yet, and a carrier that quotes a free delivery.
 */
final readonly class CartPostageGuard
{
    public function __construct(
        private CouponManager $couponManager,
        private PostageHandler $postageHandler,
        private QuoteCartGuard $quoteCartGuard,
        private FreeDeliverySurcharge $freeDeliverySurcharge,
        private ?OrderApprovalPlacement $orderApprovalPlacement = null,
    ) {
    }

    /**
     * @throws CartPostageChangedException when the delivery was free and is not any more, or cannot be quoted now
     */
    public function settleOrRefuse(Cart $cart): void
    {
        if (!$this->mayHaveLostItsFreeDelivery($cart)) {
            return;
        }

        $postageBefore = $cart->getPostage();
        $taxBefore = $cart->getPostageTax();

        try {
            $this->postageHandler->handlePostageOnCart($cart);
        } catch (\Throwable $carrierFailure) {
            // The carrier cannot say what the delivery costs now: no order is written on a delivery for free.
            throw new CartPostageChangedException($carrierFailure);
        }

        $postage = $cart->getPostage();

        // A carrier that quotes writes an amount, a free one included ("0"): no amount at all is a carrier
        // that could not quote (the cart lost it).
        if (null === $postage) {
            throw new CartPostageChangedException();
        }

        // The cart carried the surcharges alone: the delivery is owed once the postage differs from them
        // (a carrier whose own price is nothing gives the surcharges back, and nothing changed).
        if (null !== $postageBefore) {
            if (!$this->sameAmount($postageBefore, $postage) || !$this->sameAmount((string) $taxBefore, (string) $cart->getPostageTax())) {
                throw new CartPostageChangedException();
            }

            return;
        }

        // A carrier that quoted nothing to pay is let through, the order owes what the cart says.
        if ((float) $postage > 0.0) {
            throw new CartPostageChangedException();
        }
    }

    private function mayHaveLostItsFreeDelivery(Cart $cart): bool
    {
        if (null === $cart->getDeliveryModuleId()
            || null === $cart->getAddressDeliveryId()
            || $this->quoteCartGuard->isQuoteCart($cart)
            || true === $this->orderApprovalPlacement?->isStillApproved($cart)
            || $this->couponManager->isCouponRemovingPostage($cart)) {
            return false;
        }

        return null === $cart->getPostage() || $this->carriesTheSurchargesAlone($cart);
    }

    /**
     * Whether the postage of the cart is exactly what a free-delivery coupon would leave on it.
     */
    private function carriesTheSurchargesAlone(Cart $cart): bool
    {
        $surcharge = $this->freeDeliverySurcharge->of($cart);

        return null !== $surcharge
            && $this->sameAmount((string) $cart->getPostage(), $surcharge->getAmount())
            && $this->sameAmount((string) $cart->getPostageTax(), $surcharge->getAmountTax());
    }

    private function sameAmount(string|float|int|null $left, string|float|int|null $right): bool
    {
        return 0 === bccomp($this->decimal($left), $this->decimal($right), 6);
    }

    private function decimal(string|float|int|null $amount): string
    {
        return \sprintf('%.6f', (float) $amount);
    }
}
