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
use Propel\Runtime\ActiveQuery\Criteria;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\Delivery\DeliveryPostageEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Checkout\DTO\ExpressCheckoutRequest;
use Thelia\Domain\Checkout\Enum\GuestCheckoutMode;
use Thelia\Domain\Checkout\Exception\CheckoutRefusedException;
use Thelia\Domain\Checkout\Exception\ExpressCheckoutRefusedException;
use Thelia\Domain\Checkout\Service\ExpressCheckoutPlacementService;
use Thelia\Domain\Checkout\Service\ExpressCheckoutTotal;
use Thelia\Domain\Checkout\Service\ExpressPaymentButtonCollector;
use Thelia\Model\AddressQuery;
use Thelia\Model\AreaDeliveryModule;
use Thelia\Model\AreaDeliveryModuleQuery;
use Thelia\Model\Cart;
use Thelia\Model\CartItemQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\ConsentQuery;
use Thelia\Model\Country;
use Thelia\Model\CountryAreaQuery;
use Thelia\Model\CountryQuery;
use Thelia\Model\Module;
use Thelia\Model\ModuleQuery;
use Thelia\Model\OrderAddressQuery;
use Thelia\Model\OrderPostage;
use Thelia\Model\OrderQuery;
use Thelia\Module\BaseModule;
use Thelia\Test\IntegrationTestCase;
use Thelia\Tests\Support\Delivery\FixedPostageDeliveryModule;
use Thelia\Tests\Support\Payment\ExpressPaymentTestModule;

/**
 * An order paid with a wallet, from the checkout.
 *
 * What is held here is that the wallet costs nothing in safety. The order carries the
 * addresses and the carrier the checkout chose; a total the buyer was not shown creates
 * nothing; and a wallet that confirms twice buys once.
 */
final class ExpressCheckoutPlacementTest extends IntegrationTestCase
{
    private ?string $previousGuestMode = null;

    private ?string $previousZones = null;

    private ?\Thelia\Model\Customer $owner = null;

    /** @var list<array{string, callable}> */
    private array $registeredListeners = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousGuestMode = ConfigQuery::read('guest_checkout_mode');
        ConfigQuery::write('guest_checkout_mode', GuestCheckoutMode::Enabled->value);
        $this->previousZones = ConfigQuery::read(ExpressPaymentButtonCollector::ZONES_CONFIG_NAME);
        ConfigQuery::write(ExpressPaymentButtonCollector::ZONES_CONFIG_NAME, 'checkout');
    }

    protected function tearDown(): void
    {
        foreach ($this->registeredListeners as [$eventName, $listener]) {
            $this->getService(EventDispatcherInterface::class)->removeListener($eventName, $listener);
        }
        $this->registeredListeners = [];

        ConfigQuery::write('guest_checkout_mode', (string) $this->previousGuestMode);
        ConfigQuery::write(ExpressPaymentButtonCollector::ZONES_CONFIG_NAME, (string) $this->previousZones);

        parent::tearDown();
    }

    /**
     * The wallet only pays: the order takes the addresses and the carrier the buyer chose in
     * the checkout, a pickup point included, and nothing the wallet knows about them.
     */
    public function testAWalletPaymentKeepsTheAddressesAndTheCarrierOfTheCheckout(): void
    {
        [$cart, $country] = $this->aCartReadyForAWallet();
        $carrier = $this->chooseTheDeliveryInTheCheckout($cart, $country, 'Lyon');
        $addressesBefore = AddressQuery::create()->count();

        $order = OrderQuery::create()->findPk($this->service()->place($this->requestFor($cart, $country))->orderId);

        self::assertNotNull($order);
        self::assertSame($carrier, (int) $order->getDeliveryModuleId());
        self::assertSame('Lyon', OrderAddressQuery::create()->findPk($order->getDeliveryOrderAddressId())?->getCity());
        self::assertNotNull($order->getInvoiceOrderAddressId());
        self::assertEqualsWithDelta(FixedPostageDeliveryModule::AMOUNT, (float) $order->getPostage(), 0.0001);
        self::assertSame($addressesBefore, AddressQuery::create()->count(), 'The address book must be left as it was.');
    }

    public function testAWalletPaymentIsRefusedBeforeACarrierIsChosen(): void
    {
        [$cart, $country] = $this->aCartReadyForAWallet();
        $ordersBefore = OrderQuery::create()->count();

        try {
            $this->service()->place($this->requestFor($cart, $country));
            self::fail('An order was placed on a cart with no carrier chosen.');
        } catch (ExpressCheckoutRefusedException $refusal) {
            self::assertStringContainsString('delivery method', $refusal->getMessage());
        }

        self::assertSame($ordersBefore, OrderQuery::create()->count());
    }

    /**
     * The sheet showed a number and the buyer agreed to it. If the shop computes another
     * one, nothing is created at all, not the order, not the payment.
     */
    public function testATotalTheBuyerNeverSawCreatesNothing(): void
    {
        [$cart, $country] = $this->aCartReadyForAWallet();
        $this->chooseTheDeliveryInTheCheckout($cart, $country, 'Lyon');
        $ordersBefore = OrderQuery::create()->count();

        try {
            $this->service()->place($this->requestFor($cart, $country, totalShown: 1.0));
            self::fail('An order was placed for a total the buyer never saw.');
        } catch (ExpressCheckoutRefusedException $refusal) {
            self::assertStringContainsString('never saw', $refusal->getMessage());
        }

        self::assertSame($ordersBefore, OrderQuery::create()->count());
    }

    /**
     * One cent is a total the buyer never saw, whichever way it goes and whatever the
     * quantity: amounts are compared in cents, never as floats within a tolerance.
     */
    #[DataProvider('oneCentOffTotals')]
    public function testATotalOneCentOffCreatesNothing(int $quantity, int $centsOff): void
    {
        [$cart, $country] = $this->aCartReadyForAWallet(quantity: $quantity);
        $this->chooseTheDeliveryInTheCheckout($cart, $country, 'Lyon');
        $ordersBefore = OrderQuery::create()->count();
        $totalShown = round($this->totalTheSheetWouldShow($cart, $country) + $centsOff / 100, 2);

        try {
            $this->service()->place($this->requestFor($cart, $country, totalShown: $totalShown));
            self::fail(\sprintf('An order was placed for %.2f, one cent off the total of %d items.', $totalShown, $quantity));
        } catch (ExpressCheckoutRefusedException $refusal) {
            self::assertStringContainsString('never saw', $refusal->getMessage());
        }

        self::assertSame($ordersBefore, OrderQuery::create()->count());
    }

    /**
     * The sheet adds up the price of a line, 2.005, and the postage, 7.5, without rounding the
     * line: 9.504999… in floating point. The shop charges 9.51 (the line is 2.01), and the
     * wallet must not be refused for a half cent that both of them read as 9.51.
     */
    public function testATotalShownWithAHalfCentInTheMakingIsTheTotalOfTheCartRoundedUp(): void
    {
        [$cart, $country] = $this->aCartReadyForAWallet();
        $cartItem = CartItemQuery::create()->filterByCartId($cart->getId())->findOne($this->getPropelConnection());
        self::assertNotNull($cartItem);
        $cartItem->setPrice('2.005000')->setPromoPrice('2.005000')->save($this->getPropelConnection());
        $this->chooseTheDeliveryInTheCheckout($cart, $country, 'Lyon');
        $cart->reload(true, $this->getPropelConnection());
        $shown = 2.005 + FixedPostageDeliveryModule::AMOUNT;

        $order = OrderQuery::create()->findPk($this->service()->place($this->requestFor($cart, $country, totalShown: $shown))->orderId);

        self::assertNotNull($order);
        self::assertSame(9.51, $order->getTotalAmount());
    }

    /**
     * A sheet that scales the line, 2.005, by 0.9999998 shows 9.5049995990…, 0.0000004 below half a
     * cent: stored at six decimals it is 9.505, the shop charges 9.51 and the wallet must not be
     * refused for it.
     */
    public function testATotalShownWithSevenDecimalsJustBelowHalfACentIsTheTotalOfTheCartRoundedUp(): void
    {
        [$cart, $country] = $this->aCartReadyForAWallet();
        $cartItem = CartItemQuery::create()->filterByCartId($cart->getId())->findOne($this->getPropelConnection());
        self::assertNotNull($cartItem);
        $cartItem->setPrice('2.005000')->setPromoPrice('2.005000')->save($this->getPropelConnection());
        $this->chooseTheDeliveryInTheCheckout($cart, $country, 'Lyon');
        $cart->reload(true, $this->getPropelConnection());
        $shown = 2.005 * 0.9999998 + FixedPostageDeliveryModule::AMOUNT;

        $order = OrderQuery::create()->findPk($this->service()->place($this->requestFor($cart, $country, totalShown: $shown))->orderId);

        self::assertNotNull($order);
        self::assertSame(9.51, $order->getTotalAmount());
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function oneCentOffTotals(): iterable
    {
        foreach (range(1, 6) as $quantity) {
            yield $quantity.' items, one cent more' => [$quantity, 1];
            yield $quantity.' items, one cent less' => [$quantity, -1];
        }
    }

    /**
     * A wallet that confirms twice, a retried request or a double tap, buys once. The
     * guarantee is the checkout's own: the same lock, the same cart fingerprint.
     */
    public function testTwoConfirmationsForTheSameCartBuyOnce(): void
    {
        [$cart, $country] = $this->aCartReadyForAWallet();
        $this->chooseTheDeliveryInTheCheckout($cart, $country, 'Lyon');

        $first = $this->service()->place($this->requestFor($cart, $country));
        $second = $this->service()->place($this->requestFor($cart, $country));

        self::assertSame($first->orderId, $second->orderId);
        self::assertTrue($second->alreadyPlaced, 'The second confirmation reported a fresh placement.');
    }

    /**
     * Identifying the buyer is the checkout's job. A cart that belongs to nobody is refused
     * here rather than half ordered.
     */
    public function testACartThatBelongsToNobodyIsRefused(): void
    {
        [$cart, $country] = $this->aCartReadyForAWallet(ownedBySomebody: false);
        $this->chooseTheDeliveryInTheCheckout($cart, $country, 'Lyon');

        self::assertNull($cart->getCustomerId(), 'This test is only meaningful on a cart nobody owns.');

        $this->expectException(ExpressCheckoutRefusedException::class);
        $this->expectExceptionMessageMatches('/belongs to nobody/');

        $this->service()->place($this->requestFor($cart, $country));
    }

    /**
     * A cart with nothing to ship is never asked for a delivery address. The wallet pays it
     * with the invoice address alone, and the order is delivered there, on a copy of its own.
     */
    /**
     * A cart with nothing to ship is taxed and delivered at the default address of its
     * buyer, as the checkout does for every payment method: the invoice address, in another
     * country here, is not where the wallet's total or the order is taxed.
     */
    public function testACartWithNothingToShipIsTaxedAtTheDefaultAddressOfItsBuyer(): void
    {
        [$cart, $invoiceCountry] = $this->aCartWithNothingToShipReadyForAWallet();
        $factory = $this->createFixtureFactory();
        $homeCountry = CountryQuery::create()->filterById($invoiceCountry->getId(), Criteria::NOT_EQUAL)->findOne();
        self::assertNotNull($homeCountry, 'The seed data holds a single country.');

        self::assertNotNull($this->owner);
        $factory->address($this->owner, $homeCountry, null, ['city' => 'Bordeaux'])->setIsDefault(1)->save($this->getPropelConnection());
        $invoice = $factory->cartAddress(null, $invoiceCountry, null, ['city' => 'Lyon']);
        $cart->setAddressInvoiceId($invoice->getId())->save($this->getPropelConnection());

        $taxedFor = $this->getService(ExpressCheckoutTotal::class)->addressTheCartIsTaxedFor($cart);
        self::assertSame($homeCountry->getId(), $taxedFor?->getCountryId());

        $wallet = ModuleQuery::create()->findOneByCode(ExpressPaymentTestModule::MODULE_CODE);
        $result = $this->service()->place(new ExpressCheckoutRequest(
            $cart,
            (int) $wallet?->getId(),
            round($cart->getTaxedAmount($homeCountry), 2),
            $this->consentsAcceptedInTheSheet(),
        ));

        $order = OrderQuery::create()->findPk($result->orderId);
        self::assertNotNull($order);
        $delivery = OrderAddressQuery::create()->findPk($order->getDeliveryOrderAddressId());
        self::assertSame('Bordeaux', $delivery?->getCity());
        self::assertSame($homeCountry->getId(), $delivery?->getCountryId());
        self::assertSame('Lyon', OrderAddressQuery::create()->findPk($order->getInvoiceOrderAddressId())?->getCity());
    }

    /**
     * A buyer with no address of their own is taxed and delivered where they are invoiced.
     */
    public function testACartWithNothingToShipOfABuyerWithNoAddressIsPaidWithItsInvoiceAddressAlone(): void
    {
        [$cart, $country] = $this->aCartWithNothingToShipReadyForAWallet();

        $invoice = $this->createFixtureFactory()->cartAddress(null, $country, null, ['city' => 'Lyon']);
        $cart->setAddressInvoiceId($invoice->getId())->save($this->getPropelConnection());

        $wallet = ModuleQuery::create()->findOneByCode(ExpressPaymentTestModule::MODULE_CODE);
        $result = $this->service()->place(new ExpressCheckoutRequest(
            $cart,
            (int) $wallet?->getId(),
            round($cart->getTaxedAmount($country), 2),
            $this->consentsAcceptedInTheSheet(),
        ));

        $order = OrderQuery::create()->findPk($result->orderId);
        self::assertNotNull($order);
        self::assertSame('Lyon', OrderAddressQuery::create()->findPk($order->getDeliveryOrderAddressId())?->getCity());
        self::assertNotSame($cart->getAddressInvoiceId(), $cart->getAddressDeliveryId(), 'The invoice address is not shared with the delivery.');
    }

    /**
     * A refused confirmation leaves no delivery address behind: the next one is delivered
     * to the invoice address the buyer corrected in between, not to the one of the refusal.
     */
    public function testARefusedConfirmationDoesNotKeepTheDeliveryAddressOfACartWithNothingToShip(): void
    {
        [$cart, $country] = $this->aCartWithNothingToShipReadyForAWallet();
        self::assertGreaterThan(0, ConsentQuery::create()->filterByActive(1)->count(), 'This shop asks for no consent.');
        $factory = $this->createFixtureFactory();
        $wallet = (int) ModuleQuery::create()->findOneByCode(ExpressPaymentTestModule::MODULE_CODE)?->getId();

        $firstInvoice = $factory->cartAddress(null, $country, null, ['city' => 'Lyon']);
        $cart->setAddressInvoiceId($firstInvoice->getId())->save($this->getPropelConnection());

        try {
            $this->service()->place(new ExpressCheckoutRequest($cart, $wallet, round($cart->getTaxedAmount($country), 2), []));
            self::fail('A confirmation without the mandatory consents must be refused.');
        } catch (CheckoutRefusedException) {
        }
        self::assertNull($cart->getAddressDeliveryId(), 'The refused attempt left a delivery address on the cart.');

        $secondInvoice = $factory->cartAddress(null, $country, null, ['city' => 'Paris']);
        $cart->setAddressInvoiceId($secondInvoice->getId())->save($this->getPropelConnection());

        $result = $this->service()->place(new ExpressCheckoutRequest(
            $cart,
            $wallet,
            round($cart->getTaxedAmount($country), 2),
            $this->consentsAcceptedInTheSheet(),
        ));

        $order = OrderQuery::create()->findPk($result->orderId);
        self::assertNotNull($order);
        self::assertSame('Paris', OrderAddressQuery::create()->findPk($order->getDeliveryOrderAddressId())?->getCity());
    }

    /**
     * @return array{0: Cart, 1: Country}
     */
    private function aCartWithNothingToShipReadyForAWallet(): array
    {
        [$cart, $country] = $this->aCartReadyForAWallet();

        foreach ($cart->getCartItems() as $item) {
            $saleElements = $item->getProductSaleElements();
            $saleElements->setWeight(0)->save($this->getPropelConnection());
            $saleElements->getProduct()->setVirtual(1)->save($this->getPropelConnection());
        }
        $cart->clearCartItems();

        $virtualCarrier = ModuleQuery::create()->findOneByCode('VirtualProductDelivery');
        self::assertNotNull($virtualCarrier);
        $cart->setDeliveryModuleId($virtualCarrier->getId())->save($this->getPropelConnection());
        self::assertTrue($cart->isVirtual(), 'This test is only meaningful on a cart with nothing to ship.');
        $this->answerTheCarrierQuoteWithoutASession();

        return [$cart, $country];
    }

    /**
     * The carrier of a cart with nothing to ship reads the cart of the session, and a
     * placement run here has none: its quote is answered the way it would be in a browser.
     */
    private function answerTheCarrierQuoteWithoutASession(): void
    {
        $listener = static function (DeliveryPostageEvent $event): void {
            $event->setValidModule(true);
            $event->setPostage(new OrderPostage(0.0, 0.0, 'VAT'));
            $event->stopPropagation();
        };

        $this->getService(EventDispatcherInterface::class)->addListener(TheliaEvents::MODULE_DELIVERY_GET_POSTAGE, $listener, 512);
        $this->registeredListeners[] = [TheliaEvents::MODULE_DELIVERY_GET_POSTAGE, $listener];
    }

    /**
     * What the checkout writes on the cart before the payment step: both addresses and
     * the carrier.
     */
    private function chooseTheDeliveryInTheCheckout(Cart $cart, Country $country, string $city): int
    {
        $factory = $this->createFixtureFactory();
        $delivery = $factory->cartAddress(null, $country, null, ['city' => $city]);
        $invoice = $factory->cartAddress(null, $country, null, ['city' => $city]);
        $carrier = (int) ModuleQuery::create()->findOneByCode(FixedPostageDeliveryModule::MODULE_CODE)?->getId();

        $cart->setAddressDeliveryId($delivery->getId())
            ->setAddressInvoiceId($invoice->getId())
            ->setDeliveryModuleId($carrier)
            ->save($this->getPropelConnection());

        return $carrier;
    }

    private function requestFor(Cart $cart, Country $country, ?float $totalShown = null): ExpressCheckoutRequest
    {
        $wallet = ModuleQuery::create()->findOneByCode(ExpressPaymentTestModule::MODULE_CODE);
        self::assertNotNull($wallet);

        return new ExpressCheckoutRequest(
            $cart,
            (int) $wallet->getId(),
            $totalShown ?? $this->totalTheSheetWouldShow($cart, $country),
            $this->consentsAcceptedInTheSheet(),
        );
    }

    /**
     * The answers the buyer gave in the checkout. Without them a shop with a mandatory
     * consent refuses the order, which is the behaviour this shop is set up with.
     *
     * @return array<string, bool>
     */
    private function consentsAcceptedInTheSheet(): array
    {
        $answers = [];

        foreach (ConsentQuery::create()->filterByActive(1)->find() as $consent) {
            $answers[(string) $consent->getCode()] = true;
        }

        return $answers;
    }

    /**
     * What a sheet displays: the goods, taxes included, plus the carrier the buyer picked.
     */
    private function totalTheSheetWouldShow(Cart $cart, Country $country): float
    {
        return round((float) $cart->getTaxedAmount($country) + FixedPostageDeliveryModule::AMOUNT, 2);
    }

    /**
     * @return array{0: Cart, 1: Country}
     */
    private function aCartReadyForAWallet(bool $ownedBySomebody = true, int $quantity = 1): array
    {
        $factory = $this->createFixtureFactory();
        $country = $factory->country();
        $this->owner = $ownedBySomebody ? $factory->customer($factory->customerTitle()) : null;
        $cart = $factory->cart($this->owner);
        $product = $factory->product(
            $factory->category(),
            $factory->taxRule(),
            $factory->currency(),
            ['baseQuantity' => 100],
        );
        $factory->cartItem($cart, $product, overrides: ['quantity' => (float) $quantity]);

        $this->registerCarrier($country);
        $this->registerWallet();

        return [$cart, $country];
    }

    private function registerCarrier(Country $country): void
    {
        $module = ModuleQuery::create()->findOneByCode(FixedPostageDeliveryModule::MODULE_CODE);

        if (null === $module) {
            $module = (new Module())
                ->setCode(FixedPostageDeliveryModule::MODULE_CODE)
                ->setFullNamespace(FixedPostageDeliveryModule::class)
                ->setVersion('1.0.0')
                ->setType(BaseModule::DELIVERY_MODULE_TYPE)
                ->setCategory('delivery')
                ->setActivate(BaseModule::IS_ACTIVATED);
            $module->save($this->getPropelConnection());
        }

        static::getContainer()->set('module.'.FixedPostageDeliveryModule::MODULE_CODE, new FixedPostageDeliveryModule());

        $countryArea = CountryAreaQuery::create()->filterByCountryId($country->getId())->findOne();

        self::assertNotNull($countryArea, 'The seed data places this country in no zone at all.');

        $served = AreaDeliveryModuleQuery::create()
            ->filterByAreaId($countryArea->getAreaId())
            ->filterByDeliveryModuleId($module->getId())
            ->findOne();

        if (null === $served) {
            (new AreaDeliveryModule())
                ->setAreaId($countryArea->getAreaId())
                ->setDeliveryModuleId($module->getId())
                ->save($this->getPropelConnection());
        }
    }

    private function registerWallet(): void
    {
        $module = ModuleQuery::create()->findOneByCode(ExpressPaymentTestModule::MODULE_CODE);

        if (null === $module) {
            $module = (new Module())
                ->setCode(ExpressPaymentTestModule::MODULE_CODE)
                ->setFullNamespace(ExpressPaymentTestModule::class)
                ->setVersion('1.0.0')
                ->setType(BaseModule::PAYMENT_MODULE_TYPE)
                ->setCategory('payment')
                ->setActivate(BaseModule::IS_ACTIVATED);
            $module->save($this->getPropelConnection());
        }

        ExpressPaymentTestModule::reset((int) $module->getId());

        static::getContainer()->set('module.'.ExpressPaymentTestModule::MODULE_CODE, new ExpressPaymentTestModule());
    }

    private function service(): ExpressCheckoutPlacementService
    {
        return $this->getService(ExpressCheckoutPlacementService::class);
    }
}
