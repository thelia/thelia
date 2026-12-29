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

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Thelia\Core\Event\Cart\CartCheckoutEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Model\Cart;

/**
 * The invoice address decides whether the buyer pays the VAT, and so what the discount of a quote is
 * worth on its cart: it is written again each time that address changes.
 */
final readonly class QuoteCartDiscountSettler implements EventSubscriberInterface
{
    /**
     * After the address is written on the cart (128), before the totals are read again (10).
     */
    public const int PRIORITY = 64;

    public function __construct(
        private QuoteCartInspector $inspector = new QuoteCartInspector(),
        private QuoteCartDiscount $discount = new QuoteCartDiscount(),
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            TheliaEvents::CART_SET_INVOICE_ADDRESS => ['settleAfterTheInvoiceAddress', self::PRIORITY],
            TheliaEvents::CART_SET_INVOICE_ADDRESS_MANUAL => ['settleAfterTheInvoiceAddress', self::PRIORITY],
        ];
    }

    public function settleAfterTheInvoiceAddress(CartCheckoutEvent $event): void
    {
        $this->settle($event->getCart());
    }

    /**
     * An ordinary cart, or one whose revision is gone, is left as it is.
     */
    public function settle(Cart $cart): void
    {
        $revision = $this->inspector->acceptedRevisionOf($cart);

        if (null !== $revision) {
            $cart->setDiscount($this->discount->of($cart, $revision))->save();
        }
    }
}
