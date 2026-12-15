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

namespace Thelia\Tests\Integration\Domain\Checkout;

use Propel\Runtime\ActiveQuery\Criteria;
use Thelia\Domain\Checkout\Service\ExpressCheckoutTotal;
use Thelia\Model\CountryQuery;
use Thelia\Model\ModuleQuery;
use Thelia\Test\IntegrationTestCase;

/**
 * A guest's cart with nothing to ship and no delivery address, paid with an express
 * wallet, is taxed at and placed with a copy of the cart's own billing address, never the
 * default address of the shared guest row.
 */
final class ExpressCheckoutGuestVirtualCartTest extends IntegrationTestCase
{
    public function testAGuestVirtualCartIsTaxedAtItsOwnBillingAddressNotTheGuestRowDefault(): void
    {
        $factory = $this->createFixtureFactory();
        $invoiceCountry = $factory->country();
        $homeCountry = CountryQuery::create()->filterById($invoiceCountry->getId(), Criteria::NOT_EQUAL)->findOne();
        self::assertNotNull($homeCountry);

        $guest = $factory->guestCustomer($factory->customerTitle());
        $factory->address($guest, $homeCountry, null, ['city' => 'Bordeaux'])->setIsDefault(1)->save($this->getPropelConnection());
        $cart = $factory->cart($guest);
        $product = $factory->product($factory->category(), $factory->taxRule(), $factory->currency(), ['baseQuantity' => 100]);
        $factory->cartItem($cart, $product, overrides: ['quantity' => 1.0]);
        foreach ($cart->getCartItems() as $item) {
            $item->getProductSaleElements()->setWeight(0)->save($this->getPropelConnection());
            $item->getProductSaleElements()->getProduct()->setVirtual(1)->save($this->getPropelConnection());
        }
        $cart->clearCartItems();
        $virtualCarrier = ModuleQuery::create()->findOneByCode('VirtualProductDelivery');
        self::assertNotNull($virtualCarrier);
        $cart->setDeliveryModuleId($virtualCarrier->getId())->save($this->getPropelConnection());
        self::assertTrue($cart->isVirtual());
        $invoice = $factory->cartAddress(null, $invoiceCountry, null, ['city' => 'Lyon']);
        $cart->setAddressInvoiceId($invoice->getId())->save($this->getPropelConnection());

        $taxedFor = $this->getService(ExpressCheckoutTotal::class)->addressTheCartIsTaxedFor($cart);

        self::assertSame('Lyon', $taxedFor?->getCity());
    }
}
