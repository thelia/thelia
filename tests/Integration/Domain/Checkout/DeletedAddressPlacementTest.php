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

use PHPUnit\Framework\Attributes\DataProvider;
use Thelia\Core\Event\Delivery\DeliveryPostageEvent;
use Thelia\Core\Event\Order\OrderPaymentEvent;
use Thelia\Core\Event\Payment\IsValidPaymentEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Checkout\CheckoutFacade;
use Thelia\Domain\Checkout\DTO\CheckoutDTO;
use Thelia\Domain\Checkout\Service\ConsentProvider;
use Thelia\Model\Address;
use Thelia\Model\AddressQuery;
use Thelia\Model\Area;
use Thelia\Model\AreaDeliveryModule;
use Thelia\Model\CartAddress;
use Thelia\Model\CartQuery;
use Thelia\Model\ConsentQuery;
use Thelia\Model\CountryArea;
use Thelia\Model\Map\CartAddressTableMap;
use Thelia\Model\Map\CartTableMap;
use Thelia\Model\ModuleQuery;
use Thelia\Model\OrderAddressQuery;
use Thelia\Model\OrderPostage;
use Thelia\Model\OrderQuery;
use Thelia\Test\ActionIntegrationTestCase;

/**
 * An address chosen in the checkout, then deleted from the address book: the cart holds a copy of
 * it, which the order is written from.
 */
final class DeletedAddressPlacementTest extends ActionIntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (ConsentQuery::create()->filterByMandatory(1)->find($this->getPropelConnection()) as $consent) {
            $consent->setActive(0)->save($this->getPropelConnection());
        }

        $this->getService(ConsentProvider::class)->forgetCache();
        $this->dispatcher->addListener(TheliaEvents::MODULE_PAY, static fn (OrderPaymentEvent $event) => $event->stopPropagation(), 512);
        $this->dispatcher->addListener(TheliaEvents::MODULE_DELIVERY_GET_POSTAGE, static function (DeliveryPostageEvent $event): void {
            $event->setValidModule(true);
            $event->setPostage(new OrderPostage(0.0, 0.0, 'VAT'));
            $event->stopPropagation();
        }, 512);
        $this->dispatcher->addListener(TheliaEvents::MODULE_PAYMENT_IS_VALID, static function (IsValidPaymentEvent $event): void {
            $event->setValidModule(true);
            $event->stopPropagation();
        }, 512);
    }

    protected function tearDown(): void
    {
        $this->getService(ConsentProvider::class)->forgetCache();

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function deletedAddresses(): iterable
    {
        yield 'the delivery address' => [true, false];
        yield 'the invoice address' => [false, true];
        yield 'both' => [true, true];
    }

    #[DataProvider('deletedAddresses')]
    public function testTheOrderIsPlacedAtTheAddressesTheBuyerChose(bool $deletesDelivery, bool $deletesInvoice): void
    {
        $country = $this->factory->country();
        $customer = $this->factory->customer($this->factory->customerTitle());
        $delivery = $this->factory->address($customer, $country)->setAddress1('1 delivery street');
        $delivery->save($this->getPropelConnection());
        $invoice = $this->factory->address($customer, $country)->setAddress1('2 invoice street');
        $invoice->save($this->getPropelConnection());
        $carrierId = (int) ModuleQuery::create()->findOneByCode('CustomDelivery')?->getId();
        $area = (new Area())->setName('Deleted address test area');
        $area->save($this->getPropelConnection());
        (new CountryArea())->setAreaId($area->getId())->setCountryId($country->getId())->save($this->getPropelConnection());
        (new AreaDeliveryModule())->setAreaId($area->getId())->setDeliveryModuleId($carrierId)->save($this->getPropelConnection());
        $cart = $this->factory->cart($customer);
        $this->factory->cartItem($cart, $this->factory->product($this->factory->category(), $this->factory->taxRule(), $this->factory->currency(), ['baseQuantity' => 100, 'basePrice' => 50.0]));
        $cart
            ->setAddressDeliveryId($this->copyOf($delivery)->getId())
            ->setAddressInvoiceId($this->copyOf($invoice)->getId())
            ->setDeliveryModuleId($carrierId)
            ->setPaymentModuleId((int) ModuleQuery::create()->findOneByCode('Cheque')?->getId())
            ->setPostage('0')
            ->setPostageTax('0')
            ->save($this->getPropelConnection());

        AddressQuery::create()->filterById(array_keys(array_filter([$delivery->getId() => $deletesDelivery, $invoice->getId() => $deletesInvoice])))->delete($this->getPropelConnection());
        CartTableMap::clearInstancePool();
        CartAddressTableMap::clearInstancePool();

        $this->getService(CheckoutFacade::class)->pay(new CheckoutDTO(CartQuery::create()->findPk($cart->getId()) ?? self::fail('The cart is gone.')));

        $order = OrderQuery::create()->findOneByCartId($cart->getId()) ?? self::fail('No order was placed.');
        self::assertSame('1 delivery street', OrderAddressQuery::create()->findPk($order->getDeliveryOrderAddressId())?->getAddress1());
        self::assertSame('2 invoice street', OrderAddressQuery::create()->findPk($order->getInvoiceOrderAddressId())?->getAddress1());
    }

    private function copyOf(Address $address): CartAddress
    {
        $copy = new CartAddress();
        $copy->copyFrom($address);
        $copy->setAddressId($address->getId())->save($this->getPropelConnection());

        return $copy;
    }
}
