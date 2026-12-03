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

namespace Thelia\Domain\Checkout\Service;

use Propel\Runtime\Exception\PropelException;
use Thelia\Domain\Addressing\Service\AddressAccess;
use Thelia\Domain\Pricing\MoneyRounding;
use Thelia\Model\Address;
use Thelia\Model\Cart;
use Thelia\Model\CartAddress;

/**
 * The one number a wallet's sheet shows and the shop accepts.
 *
 * The sheet asks for it before it opens, and the placement checks the wallet's
 * confirmation against it: both read it here, so the amount a buyer agrees to is the one
 * the order is placed at.
 */
final readonly class ExpressCheckoutTotal
{
    public function __construct(private AddressAccess $addressAccess)
    {
    }

    /**
     * The grand total of the order this cart becomes: the goods taxed for the address the
     * cart is taxed for, the postage of the chosen carrier (untaxed for a tax-exempt cart)
     * and the gift wrapping. Null until a carrier and that address are on the cart.
     *
     * @throws PropelException
     */
    public function of(Cart $cart): ?float
    {
        $taxedFor = $this->addressTheCartIsTaxedFor($cart);
        $country = $taxedFor?->getCountry();

        if (null === $cart->getDeliveryModuleId() || null === $country) {
            return null;
        }

        return MoneyRounding::toTheCent($cart->getTaxedAmount($country, true, $taxedFor->getState(), true, true));
    }

    /**
     * The delivery address the checkout chose. A cart with nothing to ship is never asked
     * for one: it is taxed at the address the checkout gives it
     * ({@see \Thelia\Domain\Shipping\Service\DeliverySetupService::setupVirtualDelivery()}),
     * so a wallet and any other payment method tax the same cart in the same place: the
     * default address of a buyer with an account, the invoice address of the cart for a
     * guest or for a buyer with no address of their own.
     *
     * @throws PropelException
     */
    public function addressTheCartIsTaxedFor(Cart $cart): Address|CartAddress|null
    {
        $delivery = $cart->getCartAddressRelatedByAddressDeliveryId();

        if (null !== $delivery || !$cart->isVirtual()) {
            return $delivery;
        }

        return $this->addressOfTheBuyer($cart) ?? $cart->getCartAddressRelatedByAddressInvoiceId();
    }

    /**
     * Never an address of a guest row: the row is shared by whoever types the same e-mail
     * address, so its default address, and its first one, may be another buyer's.
     *
     * @throws PropelException
     */
    private function addressOfTheBuyer(Cart $cart): ?Address
    {
        $customer = $cart->getCustomer();

        if (null === $customer || $customer->isGuest()) {
            return null;
        }

        return $customer->getDefaultAddress() ?? $this->addressAccess->firstOf($customer);
    }
}
