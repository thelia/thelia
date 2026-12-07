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

namespace Thelia\Domain\Checkout\Enum;

/**
 * What a client branches on when the checkout refuses a cart.
 *
 * The message of a refusal is written for the buyer: it is translated, it gets reworded,
 * and a shop may replace it altogether. None of that may break a client that has to tell
 * "no address yet" from "this payment module will not take this cart", so every refusal
 * carries one of these next to its sentence. The values are part of the published
 * contract of the front API: they are kebab-case, they never change, and a new family
 * gets a new case rather than a new meaning for an old one.
 *
 * A module raising its own refusal answers its own string — prefer prefixing it with the
 * module code — and CheckoutRefused is what a refusal that says nothing more comes back
 * as.
 */
enum CheckoutViolationCode: string
{
    case CartEmpty = 'cart-empty';

    case AddressMissing = 'address-missing';

    case DeliveryInvalid = 'delivery-invalid';

    /**
     * A product of the cart cannot travel with the chosen carrier, or with any carrier.
     */
    case DeliveryExcludedByProduct = 'delivery-excluded-by-product';

    /**
     * A product of the cart cannot be shipped to the chosen address.
     */
    case DeliveryDestinationRestricted = 'delivery-destination-restricted';

    /**
     * The delivery address was moved to another country, state, postal code or city after
     * the carrier was chosen: the address has to be chosen again on the delivery step.
     */
    case DeliveryAddressMoved = 'delivery-address-moved';

    /**
     * The carrier offers delivery dates and none, or no slot, was picked.
     */
    case DeliveryDateMissing = 'delivery-date-missing';

    /**
     * The day or the slot picked is not one the carrier offers, or no longer is.
     */
    case DeliveryDateUnavailable = 'delivery-date-unavailable';

    /**
     * The slot picked has no place left that day. Told apart from the day being impossible
     * because the answer differs: another slot of the same day may still be open.
     */
    case DeliverySlotFull = 'delivery-slot-full';

    case InvoiceAddressIncomplete = 'invoice-address-incomplete';

    case PaymentInvalid = 'payment-invalid';

    case ConsentMissing = 'consent-missing';

    /**
     * An answer was given to a consent this shop is not asking for. It is a fault of the
     * client rather than something the buyer can settle, and it is reported in the same
     * shape as the rest so that one payload answers every refused placement.
     */
    case ConsentUnknown = 'consent-unknown';

    /**
     * A gift wrapping was asked for that this shop does not offer — turned off, deleted,
     * or never its own. Refused rather than ignored, for the reason ConsentUnknown is: a
     * caller working from a stale list would otherwise get an order without the service
     * it thinks it bought.
     */
    case GiftWrappingUnknown = 'gift-wrapping-unknown';

    /**
     * The note for the recipient is longer than the shop accepts. Refused whole: cutting
     * it would print half a sentence on the parcel.
     */
    case GiftMessageTooLong = 'gift-message-too-long';

    case GuestCheckoutNotAllowed = 'guest-checkout-not-allowed';

    /**
     * A pack of the cart whose composition the catalogue no longer holds (a component gone
     * or offline, an item removed or made required since). Details: `productReference` of
     * the pack and `cartItemId` of its line, which the buyer has to remove and add again.
     */
    case BundleLineNotOrderable = 'bundle-line-not-orderable';

    /**
     * The price of a line is no longer the one the buyer was shown: a group, a rule or an
     * operation moved it between the cart and the payment. The lines were priced again and
     * the placement stopped, so that the coupon, the postage and the total the buyer pays
     * are all read on the final prices; the same request, posted again, goes through.
     */
    case CartPricesChanged = 'cart-prices-changed';

    /**
     * The delivery of the cart was free and no longer is: the coupon that offered it expired
     * before the payment. The postage was quoted again and the placement stopped, so that the
     * buyer reads what the delivery costs; the same request, posted again, goes through.
     */
    case CartPostageChanged = 'cart-postage-changed';

    /**
     * A line of the cart holds a product the buyer may no longer see (a customer group
     * restricted to some categories, a rule of a module). The line has to come out of the
     * cart before the order can be placed.
     */
    case CartLineUnavailable = 'cart-line-unavailable';

    /**
     * Lines of the cart no longer met the quantity rules of their combination and were
     * just brought down or removed: the buyer checks the cart again before ordering.
     */
    case CartQuantitiesAdjusted = 'cart-quantities-adjusted';

    /**
     * The shop only sells through quotes, and this cart is no quote: a quote has to be asked
     * for, and accepted, before anything is ordered.
     */
    case QuoteRequired = 'quote-required';

    /**
     * The quote of this cart already gave its order, to this cart or to another one: a quote
     * gives one order at most.
     */
    case QuoteAlreadyOrdered = 'quote-already-ordered';

    /**
     * The quote of this cart can no longer be ordered as it was accepted: a line of it is no longer
     * sold, its currency is gone, the cart is not what was accepted any more, or the quote is no
     * longer in a state that gives an order. The quote stays as it was and nothing is ordered.
     */
    case QuoteNoLongerOrderable = 'quote-no-longer-orderable';

    /**
     * The cart of a quote ships with the carrier and to the address the quote was agreed with:
     * the choice that was made is another one. Details: `field` is `deliveryModule` or
     * `deliveryAddress`.
     */
    case QuoteDeliveryImposed = 'quote-delivery-imposed';

    /**
     * A refusal of the checkout that names no family of its own — a module's step, or a
     * core exception a later version has not given a code to yet.
     */
    case CheckoutRefused = 'checkout-refused';
}
