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

namespace Thelia\Tests\Http\Flexy;

use FlexyBundle\Components\Organisms\Payment\Base;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Thelia\Core\Event\Delivery\DeliveryPostageEvent;
use Thelia\Core\Event\Order\OrderPaymentEvent;
use Thelia\Core\Event\Payment\IsValidPaymentEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Checkout\Enum\CheckoutDisplayMode;
use Thelia\Domain\Checkout\Enum\GuestCheckoutMode;
use Thelia\Domain\Checkout\Service\ConsentProvider;
use Thelia\Domain\Order\DTO\OrderEdit;
use Thelia\Domain\Order\Service\OrderEditor;
use Thelia\Model\Address;
use Thelia\Model\Area;
use Thelia\Model\AreaDeliveryModule;
use Thelia\Model\Cart;
use Thelia\Model\CartAddress;
use Thelia\Model\CartQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Consent;
use Thelia\Model\CountryArea;
use Thelia\Model\CountryQuery;
use Thelia\Model\Map\CartTableMap;
use Thelia\Model\Map\OrderTableMap;
use Thelia\Model\Map\ProductSaleElementsTableMap;
use Thelia\Model\ModuleQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderPostage;
use Thelia\Model\OrderProductQuery;
use Thelia\Model\OrderQuery;

/**
 * A buyer back from a payment page, on an order the shop raised in the meantime: the tunnel shows
 * the cart, so the first click on the order button says the new total and the second one pays it.
 */
final class RaisedUnpaidOrderPaymentTest extends GuestCheckoutTestCase
{
    use ClockSensitiveTrait;

    private const QUOTED_POSTAGE = '12.000000';

    private const QUOTED_POSTAGE_TAX = '2.000000';

    private const GATEWAY = 'https://gateway.example.test/pay';

    /** @var list<array{0: string, 1: callable}> */
    private array $registeredListeners = [];

    private int $modulePayDispatches = 0;

    protected function setUp(): void
    {
        if (!method_exists(Base::class, 'toggleConsent')) {
            self::markTestSkipped('The installed theme asks for no consents on its payment step.');
        }

        parent::setUp();

        $this->setGuestCheckoutMode(GuestCheckoutMode::Enabled);
        static::getContainer()->get(ConsentProvider::class)->forgetCache();
    }

    protected function tearDown(): void
    {
        foreach ($this->registeredListeners as [$eventName, $listener]) {
            static::getContainer()->get('event_dispatcher')->removeListener($eventName, $listener);
        }

        $this->registeredListeners = [];
        ConfigQuery::resetCache();

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{CheckoutDisplayMode, string}>
     */
    public static function tunnels(): iterable
    {
        yield 'step by step' => [CheckoutDisplayMode::Steps, '/checkout/payment'];
        yield 'on one page' => [CheckoutDisplayMode::OnePage, '/checkout/cart'];
    }

    #[DataProvider('tunnels')]
    public function testTheBuyerIsGivenTheNewTotalBeforeTheSecondClickPaysIt(CheckoutDisplayMode $mode, string $paymentPage): void
    {
        ConfigQuery::write('checkout_display_mode', $mode->value);
        ConfigQuery::resetCache();
        $cart = $this->openACheckoutReadyCart();
        $this->listen(TheliaEvents::MODULE_PAY, function (OrderPaymentEvent $event): void {
            ++$this->modulePayDispatches;
            $event->setResponse(new RedirectResponse(self::GATEWAY));
            $event->stopPropagation();
        });

        $this->orderAfterAcceptingTheTerms($paymentPage);
        self::assertSame(self::GATEWAY, $this->client->getResponse()->headers->get('Location'), 'Control: the buyer is sent to pay.');
        $order = $this->orderOf($cart);
        $this->raise($order);

        $this->orderAfterAcceptingTheTerms($paymentPage);

        $this->assertResponseRedirectsTo($paymentPage);
        $page = $this->client->followRedirect();

        self::assertStringContainsString('The shop changed your order', $page->filter('body')->text());
        self::assertSame(1, $this->modulePayDispatches, 'Nothing is asked to the payment module.');

        $this->client->request('GET', '/checkout/pay');

        $this->assertResponseRedirectsTo($paymentPage);
        self::assertSame(1, $this->modulePayDispatches, 'A click that left before the total could be read pays nothing.');

        self::mockTime('+5 seconds');
        $this->client->request('GET', '/checkout/pay');

        self::assertSame(self::GATEWAY, $this->client->getResponse()->headers->get('Location'));
        self::assertSame(2, $this->modulePayDispatches);
        self::assertSame($order->getId(), $this->orderOf($cart)->getId());
    }

    private function orderAfterAcceptingTheTerms(string $paymentPage): void
    {
        $crawler = $this->client->request('GET', $paymentPage);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $this->tickTheBoxOf($crawler, Consent::CODE_TERMS_AND_CONDITIONS);
        $this->client->request('GET', '/checkout/pay');
    }

    private function orderOf(Cart $cart): Order
    {
        OrderTableMap::clearInstancePool();
        $orders = OrderQuery::create()->filterByCartId($cart->getId())->find($this->getPropelConnection());
        self::assertCount(1, $orders);

        return $orders->getFirst();
    }

    private function raise(Order $order): void
    {
        $line = OrderProductQuery::create()->filterByOrderId($order->getId())->findOne($this->getPropelConnection());
        $this->getService(OrderEditor::class)->edit($order, new OrderEdit(unitPrices: [(int) $line?->getId() => '1000']));
        OrderTableMap::clearInstancePool();
        OrderTableMap::clearRelatedInstancePool();
    }

    private function openACheckoutReadyCart(): Cart
    {
        $cart = $this->openASessionWithACart();
        $account = $this->signInAsARealAccount();
        $connection = $this->getPropelConnection();

        CartTableMap::clearInstancePool();
        CartTableMap::clearRelatedInstancePool();
        $cart = CartQuery::create()->filterByCustomerId($account->getId())->orderById('desc')->findOne($connection)
            ?? CartQuery::create()->findPk($cart->getId(), $connection)
            ?? self::fail('The cart the session was filling is gone.');

        $country = CountryQuery::create()->findOneByIsoalpha2('FR') ?? self::fail('No country.');
        $address = $this->fixtures()->address($account, $country, $account->getCustomerTitle(), ['zipcode' => '75002', 'city' => 'Paris']);

        $this->serveTheCountryOf($address);

        $cart
            ->setAddressDeliveryId($this->copyToCartAddress($address)->getId())
            ->setAddressInvoiceId($this->copyToCartAddress($address)->getId())
            ->setDeliveryModuleId($this->moduleNamed('CustomDelivery'))
            ->setPaymentModuleId($this->moduleNamed('Cheque'))
            ->setPostage(self::QUOTED_POSTAGE)
            ->setPostageTax(self::QUOTED_POSTAGE_TAX)
            ->setPostageTaxRuleTitle('VAT 20')
            ->save($connection);

        foreach ($cart->getCartItems() as $cartItem) {
            $cartItem->getProductSaleElements()->setQuantity(100)->save($connection);
        }

        CartTableMap::clearInstancePool();
        CartTableMap::clearRelatedInstancePool();
        ProductSaleElementsTableMap::clearInstancePool();
        ProductSaleElementsTableMap::clearRelatedInstancePool();

        $this->answerTheDeliveryQuote();
        $this->acceptEveryPayment();

        return $cart;
    }

    private function listen(string $eventName, callable $listener, int $priority = 512): void
    {
        static::getContainer()->get('event_dispatcher')->addListener($eventName, $listener, $priority);
        $this->registeredListeners[] = [$eventName, $listener];
    }

    /**
     * Ticks a box the way the browser does.
     *
     * Nothing is invented here: the action, its arguments and the component to send them
     * to are all read off the input the page rendered, which is what the Stimulus
     * controller behind it does with the same attributes. A box the theme renders
     * without them cannot be ticked by this either.
     */
    private function tickTheBoxOf(Crawler $crawler, string $code): void
    {
        $box = $this->consentBoxOf($crawler, $code);

        self::assertCount(1, $box, \sprintf('There is no box to tick for the "%s" consent.', $code));

        $component = $box->ancestors()->filter('[data-live-url-value]')->first();

        self::assertCount(1, $component, 'The box must live inside a live component for its answer to reach the server.');

        $this->client->request(
            'POST',
            \sprintf('%s/%s', $component->attr('data-live-url-value'), $box->attr('data-live-action-param')),
            ['data' => json_encode([
                'props' => json_decode((string) $component->attr('data-live-props-value'), true, 512, \JSON_THROW_ON_ERROR),
                'updated' => new \stdClass(),
                'args' => [
                    'code' => $box->attr('data-live-code-param'),
                    'accepted' => json_decode((string) $box->attr('data-live-accepted-param'), true, 512, \JSON_THROW_ON_ERROR),
                ],
            ], \JSON_THROW_ON_ERROR)],
            [],
            [
                'HTTP_ACCEPT' => 'application/vnd.live-component+html',
                'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
            ],
        );

        self::assertSame(
            200,
            $this->client->getResponse()->getStatusCode(),
            'The action behind the box must answer, or the answer is never recorded.',
        );
    }

    /**
     * The box of one consent, found by the action it carries rather than by a class name.
     */
    private function consentBoxOf(Crawler $crawler, string $code): Crawler
    {
        return $crawler->filter(\sprintf(
            'input[data-live-action-param="toggleConsent"][data-live-code-param="%s"]',
            $code,
        ));
    }

    private function copyToCartAddress(Address $source): CartAddress
    {
        $address = (new CartAddress())
            // What CartFacade resolves the customer address from when the order is built.
            ->setAddressId($source->getId())
            ->setCustomerTitleId($source->getTitleId())
            ->setFirstname((string) $source->getFirstname())
            ->setLastname((string) $source->getLastname())
            ->setAddress1((string) $source->getAddress1())
            ->setZipcode((string) $source->getZipcode())
            ->setCity((string) $source->getCity())
            ->setCellphone($source->getCellphone())
            ->setCountryId($source->getCountryId());
        $address->save($this->getPropelConnection());

        return $address;
    }

    /**
     * Puts the buyer's country in an area the delivery module serves, which is what the
     * delivery guard asks before it quotes anything.
     */
    private function serveTheCountryOf(Address $address): void
    {
        $connection = $this->getPropelConnection();

        $area = (new Area())->setName('Raised order test area');
        $area->save($connection);

        (new CountryArea())
            ->setAreaId($area->getId())
            ->setCountryId($address->getCountryId())
            ->save($connection);

        (new AreaDeliveryModule())
            ->setAreaId($area->getId())
            ->setDeliveryModuleId($this->moduleNamed('CustomDelivery'))
            ->save($connection);
    }

    private function answerTheDeliveryQuote(): void
    {
        $this->listen(
            TheliaEvents::MODULE_DELIVERY_GET_POSTAGE,
            static function (DeliveryPostageEvent $event): void {
                $event->setValidModule(true);
                $event->setPostage(new OrderPostage(
                    (float) self::QUOTED_POSTAGE,
                    (float) self::QUOTED_POSTAGE_TAX,
                    'VAT 20',
                ));
                $event->stopPropagation();
            },
            512,
        );
    }

    private function acceptEveryPayment(): void
    {
        $this->listen(
            TheliaEvents::MODULE_PAYMENT_IS_VALID,
            static function (IsValidPaymentEvent $event): void {
                $event->setValidModule(true);
                $event->stopPropagation();
            },
            512,
        );
    }

    private function moduleNamed(string $code): int
    {
        $module = ModuleQuery::create()->findOneByCode($code)
            ?? self::fail(\sprintf('No "%s" module installed — run bin/test-prepare.', $code));

        return (int) $module->getId();
    }
}
