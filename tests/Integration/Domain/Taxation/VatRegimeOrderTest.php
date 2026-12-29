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

namespace Thelia\Tests\Integration\Domain\Taxation;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\Event\Order\OrderPaymentEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Domain\Checkout\Service\CheckoutPaymentService;
use Thelia\Domain\Checkout\Service\GiftWrappingProvider;
use Thelia\Domain\Order\DTO\AddedOrderLine;
use Thelia\Domain\Order\DTO\OrderEdit;
use Thelia\Domain\Order\Service\OrderEditor;
use Thelia\Domain\Taxation\Enum\VatExemptionMode;
use Thelia\Domain\Taxation\Enum\VatRegime;
use Thelia\Domain\Taxation\TaxEngine\TaxCalculatorFactoryInterface;
use Thelia\Model\Cart;
use Thelia\Model\CartAddress;
use Thelia\Model\CartAddressQuery;
use Thelia\Model\CartItem;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Country;
use Thelia\Model\GiftWrapping;
use Thelia\Model\ModuleQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderProductQuery;
use Thelia\Model\OrderProductTax;
use Thelia\Model\OrderProductTaxQuery;
use Thelia\Model\OrderQuery;
use Thelia\Model\Product;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Model\State;
use Thelia\Model\Tax;
use Thelia\Model\TaxRule;
use Thelia\Model\TaxRuleCountry;
use Thelia\Test\ActionIntegrationTestCase;

/**
 * A French shop sells to a German consumer under each VAT regime, and the order
 * keeps the rate and the country that taxed each line.
 *
 * The tax rule holds a rate for France (20), Germany (19) and Spain (21), so the
 * rate written on a line tells which country's rules priced it.
 */
final class VatRegimeOrderTest extends ActionIntegrationTestCase
{
    /** @var list<array{0: string, 1: callable}> */
    private array $registeredListeners = [];

    /** @var array<string, Country> */
    private array $countries = [];

    private ?TaxRule $taxRule = null;

    /** @var array<string, Tax> */
    private array $taxes = [];

    protected function tearDown(): void
    {
        foreach ($this->registeredListeners as [$eventName, $listener]) {
            $this->kernelDispatcher()->removeListener($eventName, $listener);
        }
        $this->registeredListeners = [];

        // Both memoize in static caches that outlive the transaction rollback.
        ConfigQuery::resetCache();
        Country::resetDefaultCountryCache();

        parent::tearDown();
    }

    public function testThePerCountryRulesTaxAtTheRateOfTheDeliveryCountryAsBefore(): void
    {
        $this->configure(VatRegime::PER_COUNTRY_RULES);

        $order = $this->checkout($this->cartDeliveredTo('DE'));

        self::assertSame([['19.0000', 'DE']], $this->taxTraceOf($order));
        self::assertSame('DE', $order->getTaxCountry());
    }

    public function testTheNationalRegimeTaxesAConsumerOfAnotherMemberStateAtTheRateOfTheShop(): void
    {
        $this->configure(VatRegime::NATIONAL);

        $order = $this->checkout($this->cartDeliveredTo('DE'));

        self::assertSame([['20.0000', 'FR']], $this->taxTraceOf($order));
        self::assertSame('FR', $order->getTaxCountry());
    }

    public function testTheOneStopShopTaxesAConsumerOfAnotherMemberStateAtTheRateOfTheirCountry(): void
    {
        $this->configure(VatRegime::ONE_STOP_SHOP);

        $order = $this->checkout($this->cartDeliveredTo('DE'));

        self::assertSame([['19.0000', 'DE']], $this->taxTraceOf($order));
        self::assertSame('DE', $order->getTaxCountry());
    }

    public function testASaleOutOfTheUnionKeepsTheRulesOfItsDestinationUnderTheNationalRegime(): void
    {
        $this->configure(VatRegime::NATIONAL);

        $order = $this->checkout($this->cartDeliveredTo('CH'));

        self::assertSame([], $this->taxTraceOf($order), 'The tax rule holds no rate for Switzerland.');
        self::assertSame('CH', $order->getTaxCountry());
    }

    /**
     * The catalogue, the cart lines and the postage are priced by the calculator
     * alone, without an order around them: it has to apply the regime by itself.
     */
    public function testTheCalculatorPricesForAConsumerOfAnotherMemberStateAtTheRateOfTheShopUnderTheNationalRegime(): void
    {
        $this->configure(VatRegime::NATIONAL);
        $calculator = $this->getService(TaxCalculatorFactoryInterface::class)->createTaxCalculator();

        $taxedPrice = $calculator->load($this->product(virtual: false), $this->countryOf('DE'))->getTaxedPrice(10.0);

        self::assertEqualsWithDelta(12.0, $taxedPrice, 0.0001);
    }

    public function testALineThatIsNotShippedIsTaxedWhereTheOrderIsInvoiced(): void
    {
        $this->configure(VatRegime::ONE_STOP_SHOP);
        $fixtures = $this->cartDeliveredTo('DE', 'ES');
        $this->addLine($fixtures['cart'], $this->product(virtual: true), '50.00');

        $order = $this->checkout($fixtures);

        self::assertSame([['19.0000', 'DE'], ['21.0000', 'ES']], $this->taxTraceOf($order));
        self::assertSame('DE', $order->getTaxCountry(), 'The order keeps the country of what it ships.');
    }

    public function testTheCartShowsTheTotalTheOrderIsPlacedAt(): void
    {
        $this->configure(VatRegime::ONE_STOP_SHOP);
        $fixtures = $this->cartDeliveredTo('DE', 'ES');
        $this->addLine($fixtures['cart'], $this->product(virtual: true), '50.00');

        $cartTotal = $fixtures['cart']->getTaxedAmount($this->countryOf('DE'));
        $order = $this->checkout($fixtures);

        self::assertEqualsWithDelta(11.90 + 60.50, $cartTotal, 0.0001);
        self::assertEqualsWithDelta($cartTotal, (float) $order->getTotalAmount(), 0.0001);
    }

    /**
     * The lines of a French shop delivering to Germany under the national regime are
     * taxed at 20 %: a discount of 6.00 is 5.00 untaxed and 1.00 of VAT, not the 5.04
     * the German 19 % would give.
     */
    public function testTheNationalRegimeUntaxesTheDiscountAtTheRateOfTheLines(): void
    {
        $this->configure(VatRegime::NATIONAL);
        $cart = $this->cartDeliveredTo('DE')['cart'];
        $cart->setDiscount('6.00')->save($this->getPropelConnection());

        self::assertEqualsWithDelta(5.00, $cart->getCalculatedDiscount(false, $this->countryOf('DE')), 0.0001);
        self::assertEqualsWithDelta(1.00, (float) $cart->getTotalVAT($this->countryOf('DE')), 0.0001);
    }

    /**
     * 10.00 shipped to Germany (19 %) and a download of 50.00 invoiced in Spain (21 %):
     * the discount is untaxed as the lines are taxed, 72.40 for 60.00.
     */
    public function testTheDiscountOfAMixedCartIsUntaxedWhereEachLineIsTaxed(): void
    {
        $this->configure(VatRegime::ONE_STOP_SHOP);
        $fixtures = $this->cartDeliveredTo('DE', 'ES');
        $this->addLine($fixtures['cart'], $this->product(virtual: true), '50.00');
        $fixtures['cart']->setDiscount('12.00')->save($this->getPropelConnection());

        self::assertEqualsWithDelta(9.94, $fixtures['cart']->getCalculatedDiscount(false, $this->countryOf('DE')), 0.0001);
    }

    public function testThePerCountryRulesTaxALineThatIsNotShippedWhereTheOrderIsDelivered(): void
    {
        $this->configure(VatRegime::PER_COUNTRY_RULES);
        $fixtures = $this->cartDeliveredTo('DE', 'ES');
        $this->addLine($fixtures['cart'], $this->product(virtual: true), '50.00');

        $order = $this->checkout($fixtures);

        self::assertSame([['19.0000', 'DE'], ['19.0000', 'DE']], $this->taxTraceOf($order));
    }

    public function testTheGiftWrappingKeepsTheRateAndTheCountryThatTaxedIt(): void
    {
        $this->configure(VatRegime::ONE_STOP_SHOP);
        $fixtures = $this->cartDeliveredTo('DE');
        $wrapping = (new GiftWrapping())->setCode('regime-box-'.uniqid())->setPrice('5')->setTaxRuleId((int) $this->taxRule()->getId())->setActive(1);
        $wrapping->setLocale('en_US')->setTitle('Box');
        $wrapping->save($this->getPropelConnection());
        $fixtures['cart']->setGiftWrappingId((int) $wrapping->getId())->save($this->getPropelConnection());
        $this->getService(GiftWrappingProvider::class)->forgetCache();

        $order = $this->checkout($fixtures);

        self::assertSame([['19.0000', 'DE'], ['19.0000', 'DE']], $this->taxTraceOf($order), 'The wrapping line and the product line.');
    }

    /**
     * The order is open when the shop changes its regime: its lines and its postage stay taxed in the
     * one country it froze.
     */
    #[DataProvider('regimeChanges')]
    public function testAnOrderEditedAfterTheRegimeChangedStaysTaxedInItsCountry(VatRegime $placedUnder, VatRegime $changedTo, string $rate, string $country, string $taxedPostage): void
    {
        $this->configure($placedUnder);
        ConfigQuery::write('invoice_ref_auto', '0');
        ConfigQuery::write('taxrule_id_delivery_module', (string) $this->taxRule()->getId());
        $fixtures = $this->cartDeliveredTo('DE');
        $this->addLine($fixtures['cart'], $this->product(virtual: false), '50.00');
        $order = $this->checkout($fixtures);
        self::assertSame([[$rate, $country], [$rate, $country]], $this->taxTraceOf($order));

        $this->configure($changedTo);
        $order = OrderQuery::create()->findPk($order->getId()) ?? self::fail('The order is gone.');
        $line = OrderProductQuery::create()->filterByOrderId($order->getId())->orderByPrice()->findOne();
        $this->getService(OrderEditor::class)->edit($order, new OrderEdit(
            addedLines: [new AddedOrderLine((int) $this->product(virtual: false)->getDefaultSaleElements()->getId(), 1.0, '70.00')],
            unitPrices: [(int) $line?->getId() => '9.00'],
            untaxedPostage: '10.00',
        ));

        self::assertSame([[$rate, $country], [$rate, $country], [$rate, $country]], $this->taxTraceOf($order));
        self::assertSame($country, $order->getTaxCountry());
        self::assertEqualsWithDelta((float) $taxedPostage, (float) $order->getPostage(), 0.0001);
    }

    /**
     * @return iterable<string, array{VatRegime, VatRegime, string, string, string}>
     */
    public static function regimeChanges(): iterable
    {
        yield 'from the national regime to the one-stop shop' => [VatRegime::NATIONAL, VatRegime::ONE_STOP_SHOP, '20.0000', 'FR', '12.00'];
        yield 'from the one-stop shop to the national regime' => [VatRegime::ONE_STOP_SHOP, VatRegime::NATIONAL, '19.0000', 'DE', '11.90'];
    }

    public function testARateChangedAfterTheOrderLeavesItsTraceAsItWas(): void
    {
        $this->configure(VatRegime::ONE_STOP_SHOP);
        $order = $this->checkout($this->cartDeliveredTo('DE'));

        $this->taxes['DE']->setRequirements(['percent' => '16'])->save($this->getPropelConnection());

        self::assertSame([['19.0000', 'DE']], $this->taxTraceOf($order));
    }

    /**
     * The Canary Islands: 7 % where the rest of Spain pays 21 %.
     */
    public function testALineDeliveredToAStateIsOrderedAtTheRateOfTheStateTheCartShowed(): void
    {
        $this->configure(VatRegime::PER_COUNTRY_RULES);
        $fixtures = $this->cartDeliveredTo('ES');
        $state = $this->taxedStateOf('ES', '7');
        CartAddressQuery::create()->findPk($fixtures['deliveryAddressId'])?->setStateId($state->getId())->save($this->getPropelConnection());

        $cartTotal = $fixtures['cart']->getTaxedAmount($this->countryOf('ES'), true, $state);
        $order = $this->checkout($fixtures);

        self::assertEqualsWithDelta(10.70, $cartTotal, 0.0001);
        self::assertSame([['7.0000', 'ES']], $this->taxTraceOf($order));
        self::assertEqualsWithDelta($cartTotal, (float) $order->getTotalAmount(), 0.0001);
    }

    public function testALineThatIsNotShippedIsTaxedInTheStateTheOrderIsInvoicedTo(): void
    {
        $this->configure(VatRegime::ONE_STOP_SHOP);
        $fixtures = $this->cartDeliveredTo('DE', 'ES');
        $this->addLine($fixtures['cart'], $this->product(virtual: true), '50.00');
        $state = $this->taxedStateOf('ES', '7');
        CartAddressQuery::create()->findPk($fixtures['invoiceAddressId'])?->setStateId($state->getId())->save($this->getPropelConnection());

        $order = $this->checkout($fixtures);

        self::assertSame([['19.0000', 'DE'], ['7.0000', 'ES']], $this->taxTraceOf($order));
    }

    private function taxedStateOf(string $isoAlpha2, string $percent): State
    {
        $state = (new State())->setCountryId($this->countryOf($isoAlpha2)->getId())->setIsocode('TF')->setVisible(1);
        $state->save($this->getPropelConnection());

        (new TaxRuleCountry())
            ->setTaxRuleId($this->taxRule()->getId())
            ->setCountryId($this->countryOf($isoAlpha2)->getId())
            ->setStateId($state->getId())
            ->setTaxId($this->factory->tax(['requirements' => ['percent' => $percent], 'title' => 'State VAT'])->getId())
            ->setPosition(1)
            ->save($this->getPropelConnection());

        return $state;
    }

    /**
     * @return list<array{0: string|null, 1: string|null}> the rate and the country of every tax line, ordered by line price
     */
    private function taxTraceOf(Order $order): array
    {
        $orderProducts = OrderProductQuery::create()
            ->filterByOrderId($order->getId())
            ->orderByPrice()
            ->find($this->getPropelConnection());

        $trace = [];

        foreach ($orderProducts as $orderProduct) {
            $taxes = OrderProductTaxQuery::create()
                ->filterByOrderProductId($orderProduct->getId())
                ->find($this->getPropelConnection());

            foreach ($taxes as $tax) {
                \assert($tax instanceof OrderProductTax);
                $trace[] = [null === $tax->getTaxRate() ? null : (string) $tax->getTaxRate(), $tax->getTaxCountry()];
            }
        }

        return $trace;
    }

    private function configure(VatRegime $regime): void
    {
        ConfigQuery::write(VatRegime::CONFIG_KEY, $regime->value);
        ConfigQuery::write(VatExemptionMode::CONFIG_KEY, VatExemptionMode::DISABLED->value);
        ConfigQuery::write('store_vat_exempt', '0');
        ConfigQuery::write('store_country', (string) $this->countryOf('FR')->getId());
    }

    /**
     * A cart of one shipped line of 10.00, delivered to the given country and
     * invoiced to another one when asked.
     *
     * @return array{cart: Cart, customer: \Thelia\Model\Customer, currency: \Thelia\Model\Currency, deliveryModule: \Thelia\Model\Module, paymentModule: \Thelia\Model\Module, deliveryAddressId: int, invoiceAddressId: int}
     */
    private function cartDeliveredTo(string $deliveryCountryCode, ?string $invoiceCountryCode = null): array
    {
        $currency = $this->factory->currency();
        $customerTitle = $this->factory->customerTitle();
        $customer = $this->factory->customer($customerTitle);

        $deliveryAddress = $this->createCartAddress($customerTitle->getId(), $this->countryOf($deliveryCountryCode)->getId());
        $invoiceAddress = $this->createCartAddress($customerTitle->getId(), $this->countryOf($invoiceCountryCode ?? $deliveryCountryCode)->getId());

        $deliveryModule = ModuleQuery::create()->findOneByCode('CustomDelivery')
            ?? throw new \RuntimeException('No delivery module installed - run bin/test-prepare.');
        $paymentModule = ModuleQuery::create()->findOneByCode('Cheque')
            ?? throw new \RuntimeException('No payment module installed - run bin/test-prepare.');

        $cart = (new Cart())
            ->setCustomerId($customer->getId())
            ->setCurrencyId($currency->getId())
            ->setToken(uniqid('vat-regime-', true))
            ->setAddressDeliveryId($deliveryAddress->getId())
            ->setAddressInvoiceId($invoiceAddress->getId())
            ->setDeliveryModuleId($deliveryModule->getId())
            ->setPaymentModuleId($paymentModule->getId())
            ->setPostage('0')
            ->setPostageTax('0');
        $cart->save($this->getPropelConnection());

        $this->addLine($cart, $this->product(virtual: false), '10.00');

        return [
            'cart' => $cart,
            'customer' => $customer,
            'currency' => $currency,
            'deliveryModule' => $deliveryModule,
            'paymentModule' => $paymentModule,
            'deliveryAddressId' => $deliveryAddress->getId(),
            'invoiceAddressId' => $invoiceAddress->getId(),
        ];
    }

    private function product(bool $virtual): Product
    {
        $product = $this->factory->product(
            $this->factory->category(),
            $this->taxRule(),
            $this->factory->currency(),
            ['baseQuantity' => 100],
        );
        $product->setVirtual($virtual ? 1 : 0)->save($this->getPropelConnection());

        return $product;
    }

    private function addLine(Cart $cart, Product $product, string $price): void
    {
        $productSaleElements = ProductSaleElementsQuery::create()
            ->filterByProductId($product->getId())
            ->findOne();
        self::assertNotNull($productSaleElements);

        (new CartItem())
            ->setCartId($cart->getId())
            ->setProductId($product->getId())
            ->setProductSaleElementsId($productSaleElements->getId())
            ->setQuantity(1)
            ->setPrice($price)
            ->setPromoPrice($price)
            ->setPromo(0)
            ->save($this->getPropelConnection());

        $cart->clearCartItems();
    }

    private function taxRule(): TaxRule
    {
        if ($this->taxRule instanceof TaxRule) {
            return $this->taxRule;
        }

        $this->taxRule = $this->factory->taxRule(['isDefault' => false]);

        foreach (['FR' => '20', 'DE' => '19', 'ES' => '21'] as $isoAlpha2 => $percent) {
            $tax = $this->taxes[$isoAlpha2] = $this->factory->tax(['requirements' => ['percent' => $percent], 'title' => 'VAT '.$isoAlpha2]);

            (new TaxRuleCountry())
                ->setTaxRuleId($this->taxRule->getId())
                ->setCountryId($this->countryOf($isoAlpha2)->getId())
                ->setTaxId($tax->getId())
                ->setPosition(1)
                ->save($this->getPropelConnection());
        }

        return $this->taxRule;
    }

    private function createCartAddress(int $titleId, int $countryId): CartAddress
    {
        $cartAddress = (new CartAddress())
            ->setCustomerTitleId($titleId)
            ->setFirstname('Anna')
            ->setLastname('Schmidt')
            ->setAddress1('1 Main Street')
            ->setAddress2('')
            ->setAddress3('')
            ->setZipcode('10115')
            ->setCity('Berlin')
            ->setCountryId($countryId);
        $cartAddress->save($this->getPropelConnection());

        return $cartAddress;
    }

    /**
     * FixtureFactory::country() inserts a new row on every call that carries
     * overrides: asked once per code, so a tax rule and an address agree on it.
     */
    private function countryOf(string $isoAlpha2): Country
    {
        return $this->countries[$isoAlpha2] ??= $this->factory->country([
            'isocode' => $isoAlpha2,
            'isoalpha2' => $isoAlpha2,
            'isoalpha3' => $isoAlpha2.'X',
        ]);
    }

    private function listen(string $eventName, callable $listener, int $priority = 0): void
    {
        $this->kernelDispatcher()->addListener($eventName, $listener, $priority);
        $this->registeredListeners[] = [$eventName, $listener];
    }

    private function kernelDispatcher(): EventDispatcherInterface
    {
        return static::getContainer()->get('event_dispatcher');
    }

    private function session(): Session
    {
        return static::getContainer()->get('request_stack')->getCurrentRequest()->getSession();
    }

    /**
     * @param array{cart: Cart, customer: \Thelia\Model\Customer, currency: \Thelia\Model\Currency, deliveryModule: \Thelia\Model\Module, paymentModule: \Thelia\Model\Module, deliveryAddressId: int, invoiceAddressId: int} $fixtures
     */
    private function checkout(array $fixtures): Order
    {
        $session = $this->session();
        $session->setCustomerUser($fixtures['customer']);
        $session->setSessionCart($fixtures['cart']);
        $session->setCurrency($fixtures['currency']);

        $placedOrder = null;
        $this->listen(
            TheliaEvents::ORDER_BEFORE_PAYMENT,
            static function (OrderEvent $event) use (&$placedOrder): void {
                $placedOrder = $event->getOrder();
            },
        );
        // The payment module would answer with its own payment page; the amounts
        // are settled by then, so the chain stops here.
        $this->listen(
            TheliaEvents::MODULE_PAY,
            static function (OrderPaymentEvent $event): void {
                $event->stopPropagation();
            },
            256,
        );

        $this->getService(CheckoutPaymentService::class)->pay(
            $fixtures['cart'],
            $fixtures['deliveryAddressId'],
            $fixtures['invoiceAddressId'],
            $fixtures['deliveryModule']->getId(),
            $fixtures['paymentModule']->getId(),
        );

        self::assertInstanceOf(Order::class, $placedOrder, 'The checkout did not place an order.');

        return $placedOrder;
    }
}
