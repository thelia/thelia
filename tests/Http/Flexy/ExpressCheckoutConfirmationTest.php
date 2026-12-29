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

use Propel\Runtime\ActiveQuery\Criteria;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Routing\RouterInterface;
use Thelia\Core\Event\Checkout\ExpressPaymentNotPlacedEvent;
use Thelia\Core\Template\TemplateHelperInterface;
use Thelia\Domain\Catalog\Stock\Exception\StockReservationRateLimitedException;
use Thelia\Domain\Checkout\DTO\ExpressWalletAnswer;
use Thelia\Domain\Checkout\Enum\CheckoutDisplayMode;
use Thelia\Domain\Checkout\Enum\GuestCheckoutMode;
use Thelia\Domain\Checkout\Exception\OrderApprovalRequestedException;
use Thelia\Domain\Checkout\Service\ExpressCheckoutConfirmationToken;
use Thelia\Domain\Checkout\Service\ExpressPaymentButtonCollector;
use Thelia\Domain\Company\CompanyFacade;
use Thelia\Domain\Company\Service\CompanyMembershipReader;
use Thelia\Domain\Order\Exception\StockShortageException;
use Thelia\Model\AreaDeliveryModule;
use Thelia\Model\AreaDeliveryModuleQuery;
use Thelia\Model\Cart;
use Thelia\Model\CartQuery;
use Thelia\Model\Company;
use Thelia\Model\CompanyCustomerQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\ConsentQuery;
use Thelia\Model\Country;
use Thelia\Model\CountryAreaQuery;
use Thelia\Model\Customer;
use Thelia\Model\CustomerQuery;
use Thelia\Model\Event\OrderProductEvent;
use Thelia\Model\Map\CartTableMap;
use Thelia\Model\Module;
use Thelia\Model\ModuleQuery;
use Thelia\Model\OrderApprovalRequestQuery;
use Thelia\Model\OrderQuery;
use Thelia\Module\BaseModule;
use Thelia\Tests\Support\Delivery\FixedPostageDeliveryModule;
use Thelia\Tests\Support\Payment\ExpressPaymentTestModule;

/**
 * The shop's express routes, driven the way a wallet script drives them: a real session in
 * which the checkout identified the buyer and chose the delivery, a POST with the token
 * that came with the button.
 *
 * What is held here is what would otherwise be each module's to get right. The order hangs
 * off the cart the buyer filled and carries what the checkout chose; a request that did not
 * come from a page served for this cart is not read at all; a session that holds nobody is
 * refused; and a refusal, whoever makes it, leaves nothing behind.
 */
final class ExpressCheckoutConfirmationTest extends GuestCheckoutTestCase
{
    private Country $country;

    private int $walletModuleId;

    private ?string $previousDisplayMode = null;

    private ?string $previousZones = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousDisplayMode = ConfigQuery::read('checkout_display_mode');
        $this->previousZones = ConfigQuery::read(ExpressPaymentButtonCollector::ZONES_CONFIG_NAME);
        ConfigQuery::write(ExpressPaymentButtonCollector::ZONES_CONFIG_NAME, 'checkout');

        $this->skipUnlessTheThemeHasTheIdentificationPage();
        $this->setGuestCheckoutMode(GuestCheckoutMode::Enabled);

        $this->country = $this->fixtures()->country();
        $this->registerCarrier($this->country);
        $this->walletModuleId = $this->registerWallet();
    }

    protected function tearDown(): void
    {
        ConfigQuery::write('checkout_display_mode', (string) $this->previousDisplayMode);
        ConfigQuery::write(ExpressPaymentButtonCollector::ZONES_CONFIG_NAME, (string) $this->previousZones);

        parent::tearDown();
    }

    /**
     * A guest identified by the checkout pays with a wallet. The order hangs off the cart
     * they filled, carries the carrier they chose, and the buyer lands on the confirmation
     * page of the shop, which recognises their order.
     */
    public function testAGuestIdentifiedByTheCheckoutPaysWithAWallet(): void
    {
        $cart = $this->aGuestReadyToPay();
        ExpressPaymentTestModule::$answer = $this->answerFor($cart);

        $this->confirm($this->tokenFor($cart));

        $payload = $this->jsonAnswer(200);
        $order = OrderQuery::create()->findPk($payload['orderId']);

        self::assertNotNull($order, 'The confirmation must place an order.');
        self::assertSame($cart->getId(), ExpressPaymentTestModule::$cartIdSeenAtConfirmation, 'The module must be handed the cart of the session.');
        self::assertNotNull(CartQuery::create()->findPk($order->getCartId()), 'The cart the order was placed from must still exist.');
        self::assertSame((int) ModuleQuery::create()->findOneByCode(FixedPostageDeliveryModule::MODULE_CODE)?->getId(), (int) $order->getDeliveryModuleId());

        $buyer = CustomerQuery::create()->findPk($order->getCustomerId());
        self::assertNotNull($buyer);
        self::assertTrue($buyer->isGuest());
        self::assertSame(self::GUEST_EMAIL, $buyer->getEmail());

        self::assertSame('/checkout/confirm?order_id='.$order->getId(), $payload['nextUrl']);

        $this->forgetHydratedModels();
        $this->client->request('GET', $payload['nextUrl']);

        self::assertSame(200, $this->client->getResponse()->getStatusCode(), 'The guest must be shown the confirmation page, not sent to sign in.');

        // The page recognises the guest order of this session: it offers the tracking link,
        // which only an order placed here can carry.
        $trackingPath = $this->getService(RouterInterface::class)->generate('guest_order_track', ['token' => 'TOKEN']);
        self::assertStringContainsString(
            str_replace('TOKEN', '', $trackingPath),
            (string) $this->client->getResponse()->getContent(),
            'The confirmation page must offer the guest the link to follow this order.',
        );
    }

    /**
     * The guest is in the session to carry that one order. Once it is paid they leave it,
     * as they do after the ordinary checkout: left behind, the next checkout on this browser
     * takes them for a guest who already identified, and hides every address they type.
     */
    public function testAGuestWhoPaidWithAWalletIsNotLeftInTheSessionForTheNextCheckout(): void
    {
        $cart = $this->aGuestReadyToPay();
        ExpressPaymentTestModule::$answer = $this->answerFor($cart);
        ExpressPaymentTestModule::$paysOnTheSpot = true;

        $this->confirm($this->tokenFor($cart));
        $payload = $this->jsonAnswer(200);
        self::assertTrue($payload['paid'], 'This test is only meaningful for a wallet that takes the money on the spot.');

        $this->forgetHydratedModels();
        $this->client->request('GET', $payload['nextUrl']);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        // The replacement cart is only written once a page asks for it.
        $this->client->request('GET', '/checkout/cart');

        CartTableMap::clearInstancePool();
        CartTableMap::clearRelatedInstancePool();
        $nextCart = CartQuery::create()->filterById($cart->getId(), Criteria::GREATER_THAN)->orderById(Criteria::DESC)->findOne();

        self::assertNotNull($nextCart, 'The paid cart must have been replaced.');
        self::assertNull($nextCart->getCustomerId(), 'The cart handed back after the payment must belong to nobody.');

        // The same browser comes back for another order, through the ordinary checkout.
        $fixtures = $this->fixtures();
        $fixtures->cartItem($nextCart, $fixtures->product(
            $fixtures->category(),
            $fixtures->taxRule(),
            $fixtures->currency(),
            ['title' => 'A product for the next order'],
        ));
        CartTableMap::clearInstancePool();
        CartTableMap::clearRelatedInstancePool();
        $this->forgetHydratedModels();

        $this->client->request('GET', '/checkout/delivery');

        $this->assertResponseRedirectsTo('/checkout/identify');
    }

    public function testASignedInBuyerPaysOnTheirOwnAccount(): void
    {
        $this->openASessionWithACart();
        $account = $this->signInAsARealAccount();
        $cart = $this->cartOf((int) $account->getId());
        $this->prepareTheCheckoutOf($cart);
        ExpressPaymentTestModule::$answer = $this->answerFor($cart);

        $this->confirm($this->tokenFor($cart));

        $order = OrderQuery::create()->findPk($this->jsonAnswer(200)['orderId']);

        self::assertNotNull($order);
        self::assertSame($account->getId(), $order->getCustomerId());
    }

    /**
     * A buyer of a company whose orders all wait for an approver pays with a wallet: nothing is
     * placed, the cart is frozen in an approval request, the module is told so, and the sheet is
     * answered as the placement of the front API answers it.
     */
    public function testAWalletPaymentOfAnOrderThatWaitsForAnApproverIsAnsweredWithTheRequest(): void
    {
        $this->openASessionWithACart();
        $account = $this->signInAsARealAccount();
        $this->makeEveryOrderOfWaitForAnApprover($account);
        $cart = $this->cartOf((int) $account->getId());
        $this->prepareTheCheckoutOf($cart);
        ExpressPaymentTestModule::$answer = $this->answerFor($cart);
        $reported = $this->recordTheExpressPaymentsNotPlaced();

        $this->confirm($this->tokenFor($cart));

        $payload = $this->jsonAnswer(202);
        $request = OrderApprovalRequestQuery::create()->findPk($payload['approvalRequestId']);

        self::assertNotNull($request);
        self::assertSame((int) $account->getId(), (int) $request->getCustomerId());
        self::assertSame('pending', $payload['status']);
        self::assertSame(0, OrderQuery::create()->filterByCartId($cart->getId())->count(), 'Nothing is placed.');
        self::assertCount(1, $reported, 'The module is told nothing was placed, to release what the wallet authorized.');
        self::assertInstanceOf(OrderApprovalRequestedException::class, $reported[0]->getReason());
    }

    /**
     * The checkout identifies the buyer before it shows a wallet's button: a session that
     * holds nobody did not come through it, and nobody is opened for it.
     */
    public function testAWalletPaymentIsRefusedForABuyerNobodyIdentified(): void
    {
        $cart = $this->openASessionWithACart();
        $this->prepareTheCheckoutOf($cart);
        ExpressPaymentTestModule::$answer = $this->answerFor($cart);
        $ordersBefore = OrderQuery::create()->count();

        $this->confirm($this->tokenFor($cart));

        self::assertStringContainsString('has to be identified before paying', $this->jsonAnswer(422)['error']);
        self::assertSame($ordersBefore, OrderQuery::create()->count());
    }

    /**
     * The payment step of the checkout in steps lists the wallets with the other methods.
     */
    public function testThePaymentMethodsOfTheCheckoutInStepsOfferAnExpressOnlyModule(): void
    {
        ConfigQuery::write('checkout_display_mode', CheckoutDisplayMode::Steps->value);
        $this->openASessionWithACart();

        self::assertContains(ExpressPaymentTestModule::MODULE_CODE, $this->paymentMethodCodes());
    }

    public function testThePaymentMethodsOfTheOnePageCheckoutOfferAnExpressOnlyModule(): void
    {
        ConfigQuery::write('checkout_display_mode', CheckoutDisplayMode::OnePage->value);
        $this->openASessionWithACart();

        self::assertContains(ExpressPaymentTestModule::MODULE_CODE, $this->paymentMethodCodes());
    }

    /**
     * A shop that did not turn the checkout zone on shows the payment step of a shop
     * without the wallet: no card to choose, so no order button handed to a wallet button
     * that will never be rendered.
     */
    public function testWithTheCheckoutZoneOffThePaymentStepInStepsListsNoWallet(): void
    {
        ConfigQuery::write('checkout_display_mode', CheckoutDisplayMode::Steps->value);
        $this->aGuestReadyToPay();
        ConfigQuery::write(ExpressPaymentButtonCollector::ZONES_CONFIG_NAME, '');

        self::assertCount(0, $this->walletCardsOn('/checkout/payment'));
        self::assertNotContains(ExpressPaymentTestModule::MODULE_CODE, $this->paymentMethodCodes());
    }

    public function testWithTheCheckoutZoneOffTheOnePageCheckoutListsNoWallet(): void
    {
        $this->aGuestReadyToPay();
        ConfigQuery::write('checkout_display_mode', CheckoutDisplayMode::OnePage->value);
        ConfigQuery::write(ExpressPaymentButtonCollector::ZONES_CONFIG_NAME, '');

        self::assertCount(0, $this->walletCardsOn('/checkout/cart'));
    }

    public function testWithTheCheckoutZoneOnThePaymentStepListsTheWalletInBothModes(): void
    {
        $this->aGuestReadyToPay();

        ConfigQuery::write('checkout_display_mode', CheckoutDisplayMode::Steps->value);
        self::assertCount(1, $this->walletCardsOn('/checkout/payment'));

        ConfigQuery::write('checkout_display_mode', CheckoutDisplayMode::OnePage->value);
        self::assertCount(1, $this->walletCardsOn('/checkout/cart'));
    }

    /**
     * A cart that carried the wallet when the merchant turned the zone off gets the order
     * button back, not a slot no wallet button will ever fill: the buyer is told to choose
     * another payment method.
     */
    public function testACartThatChoseTheWalletBeforeTheCheckoutZoneWasTurnedOffGetsTheOrderButtonBack(): void
    {
        $this->skipUnlessTheOrderButtonReadsTheCheckoutZone();
        ConfigQuery::write('checkout_display_mode', CheckoutDisplayMode::Steps->value);
        $cart = $this->aGuestReadyToPay();
        CartQuery::create()->findPk($cart->getId())?->setPaymentModuleId($this->walletModuleId)->save($this->getPropelConnection());

        self::assertCount(1, $this->expressPaymentSlotsOn('/checkout/payment'), 'With the zone on, the wallet takes the place of the order button.');

        ConfigQuery::write(ExpressPaymentButtonCollector::ZONES_CONFIG_NAME, '');

        self::assertCount(0, $this->expressPaymentSlotsOn('/checkout/payment'));
    }

    /**
     * Turning the zone off also closes the door to a page opened before: the token it
     * carries buys nothing.
     */
    public function testATokenIssuedBeforeTheCheckoutZoneWasTurnedOffBuysNothing(): void
    {
        $cart = $this->aGuestReadyToPay();
        ExpressPaymentTestModule::$answer = $this->answerFor($cart);
        $token = $this->tokenFor($cart);
        $ordersBefore = OrderQuery::create()->count();

        ConfigQuery::write(ExpressPaymentButtonCollector::ZONES_CONFIG_NAME, '');
        $this->confirm($token);

        self::assertGreaterThanOrEqual(400, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        self::assertSame($ordersBefore, OrderQuery::create()->count());
    }

    /**
     * A token is only worth something for the cart it was issued for: a page on another
     * site, or a button rendered for another cart, cannot order this one.
     */
    public function testATokenIssuedForAnotherCartIsNotRead(): void
    {
        $cart = $this->aGuestReadyToPay();
        ExpressPaymentTestModule::$answer = $this->answerFor($cart);
        $ordersBefore = OrderQuery::create()->count();

        $this->confirm($this->tokenFor($this->fixtures()->cart()));

        $this->jsonAnswer(403);
        self::assertNull(ExpressPaymentTestModule::$cartIdSeenAtConfirmation, 'The module must not even be asked.');
        self::assertSame($ordersBefore, OrderQuery::create()->count());
    }

    public function testAConfirmationWithoutATokenIsNotRead(): void
    {
        $cart = $this->aGuestReadyToPay();
        ExpressPaymentTestModule::$answer = $this->answerFor($cart);

        $this->confirm('');

        $this->jsonAnswer(403);
    }

    public function testAModuleThatOffersNoExpressPaymentIsNotReachable(): void
    {
        $cart = $this->openASessionWithACart();

        $this->client->request('POST', '/checkout/express/Cheque/confirm', server: [
            'HTTP_X_EXPRESS_CONFIRMATION_TOKEN' => $this->tokenFor($cart),
        ]);

        $this->jsonAnswer(403);
    }

    public function testAPaymentTheProviderDoesNotVouchForLeavesNothingBehind(): void
    {
        $cart = $this->aGuestReadyToPay();
        ExpressPaymentTestModule::$answer = null;
        $ordersBefore = OrderQuery::create()->count();

        $this->confirm($this->tokenFor($cart));

        $this->jsonAnswer(422);
        self::assertSame($ordersBefore, OrderQuery::create()->count());
    }

    public function testAProductOutOfStockIsAConflictNotACrash(): void
    {
        $cart = $this->aGuestReadyToPay();
        ExpressPaymentTestModule::$answer = $this->answerFor($cart);

        foreach (CartQuery::create()->findPk($cart->getId())?->getCartItems() ?? [] as $item) {
            $item->getProductSaleElements()?->setQuantity(0)->save($this->getPropelConnection());
        }

        $this->confirm($this->tokenFor($cart));

        $this->jsonAnswer(409);
    }

    /**
     * Another order took the same stock at the same moment and the database broke the tie:
     * nothing was written, and the wallet is told to try again rather than that it was refused.
     */
    public function testALockConflictWithAnotherOrderIsAConflictNotARefusal(): void
    {
        $cart = $this->aGuestReadyToPay();
        ExpressPaymentTestModule::$answer = $this->answerFor($cart);

        $deadlock = new \PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock');
        $deadlock->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock'];
        $this->getService('event_dispatcher')->addListener(
            OrderProductEvent::PRE_INSERT,
            static function () use ($deadlock): never {
                throw $deadlock;
            },
        );

        $this->confirm($this->tokenFor($cart));

        $this->jsonAnswer(409);
    }

    /**
     * The hold of the stock the wallet confirmation makes is over the budget of the cart, or of its
     * address: not a shortage, so not a conflict. The wallet is told how long to wait.
     */
    public function testAHoldOverItsBudgetIsAskedToWaitNotToRetryAtOnce(): void
    {
        $cart = $this->aGuestReadyToPay();
        ExpressPaymentTestModule::$answer = $this->answerFor($cart);
        $this->getService('event_dispatcher')->addListener(
            OrderProductEvent::PRE_INSERT,
            static function (): never {
                throw new StockReservationRateLimitedException(120);
            },
        );

        $this->confirm($this->tokenFor($cart));

        $this->jsonAnswer(429);
        self::assertSame('120', $this->client->getResponse()->headers->get('Retry-After'));
    }

    /**
     * The module vouched for the payment, then the shop placed nothing: the module is told,
     * since its provider may hold the buyer's money by then.
     */
    public function testAPlacementThatFailsAfterTheWalletPaidIsReportedToTheModule(): void
    {
        $cart = $this->aGuestReadyToPay();
        ExpressPaymentTestModule::$answer = $this->answerFor($cart);
        $reported = $this->recordTheExpressPaymentsNotPlaced();

        foreach (CartQuery::create()->findPk($cart->getId())?->getCartItems() ?? [] as $item) {
            $item->getProductSaleElements()?->setQuantity(0)->save($this->getPropelConnection());
        }

        $this->confirm($this->tokenFor($cart));

        $this->jsonAnswer(409);
        self::assertCount(1, $reported);
        self::assertSame(ExpressPaymentTestModule::MODULE_CODE, $reported[0]->getPaymentModuleCode());
        self::assertSame($cart->getId(), $reported[0]->getCart()->getId());
        self::assertSame(ExpressPaymentTestModule::$answer, $reported[0]->getAnswer());
        self::assertInstanceOf(StockShortageException::class, $reported[0]->getReason());
    }

    /**
     * A second confirmation of a cart already ordered places nothing and does not call
     * `pay()` again: whatever the module authorized for it is captured by nobody.
     */
    public function testAConfirmationOfACartAlreadyOrderedIsReportedToTheModule(): void
    {
        $cart = $this->aGuestReadyToPay();
        ExpressPaymentTestModule::$answer = $this->answerFor($cart);

        $this->confirm($this->tokenFor($cart));
        self::assertFalse($this->jsonAnswer(200)['alreadyPlaced']);

        $reported = $this->recordTheExpressPaymentsNotPlaced();
        $this->confirm($this->tokenFor($cart));

        self::assertTrue($this->jsonAnswer(200)['alreadyPlaced']);
        self::assertCount(1, $reported);
        self::assertTrue($reported[0]->wasAlreadyPlaced());
    }

    /** A listener that fails while it is told must not turn the refusal into a crash. */
    public function testAListenerThatFailsLeavesTheRefusalAsItWas(): void
    {
        $cart = $this->aGuestReadyToPay();
        ExpressPaymentTestModule::$answer = $this->answerFor($cart);
        $this->getService('event_dispatcher')->addListener(
            ExpressPaymentNotPlacedEvent::class,
            static fn (): never => throw new \RuntimeException('The provider is down.'),
        );

        foreach (CartQuery::create()->findPk($cart->getId())?->getCartItems() ?? [] as $item) {
            $item->getProductSaleElements()?->setQuantity(0)->save($this->getPropelConnection());
        }

        $this->confirm($this->tokenFor($cart));

        $this->jsonAnswer(409);
    }

    public function testARefusalTheModuleMadeItselfIsNotReportedBack(): void
    {
        $cart = $this->aGuestReadyToPay();
        ExpressPaymentTestModule::$answer = null;
        $reported = $this->recordTheExpressPaymentsNotPlaced();

        $this->confirm($this->tokenFor($cart));

        $this->jsonAnswer(422);
        self::assertCount(0, $reported, 'Nothing was taken, so there is nothing to release.');
    }

    public function testAPlacedPaymentIsNotReportedAsNotPlaced(): void
    {
        $cart = $this->aGuestReadyToPay();
        ExpressPaymentTestModule::$answer = $this->answerFor($cart);
        $reported = $this->recordTheExpressPaymentsNotPlaced();

        $this->confirm($this->tokenFor($cart));

        $this->jsonAnswer(200);
        self::assertCount(0, $reported);
    }

    /**
     * The module asks what the sheet will charge every time the carrier or the cart
     * changes. Nothing until a carrier is chosen, then the goods for the chosen address plus
     * its postage, the sum the placement checks the wallet's total against.
     */
    public function testTheAmountOfTheCheckoutWaitsForACarrierThenNamesTheTotal(): void
    {
        $cart = $this->openASessionWithACart();

        $this->amount($this->tokenFor($cart));
        self::assertSame(['deliveryChosen' => false, 'totalTaxIncluded' => null], $this->jsonAnswer(200));

        $this->prepareTheCheckoutOf($cart);

        $this->amount($this->tokenFor($cart));
        $payload = $this->jsonAnswer(200);

        self::assertTrue($payload['deliveryChosen']);
        self::assertEqualsWithDelta($this->answerFor($cart)->totalTaxIncludedShownToTheBuyer, $payload['totalTaxIncluded'], 0.001);
    }

    public function testTheAmountIsNotGivenForAnotherCartsToken(): void
    {
        $this->openASessionWithACart();

        $this->amount($this->tokenFor($this->fixtures()->cart()));

        self::assertArrayNotHasKey('totalTaxIncluded', $this->jsonAnswer(403));
    }

    /**
     * A session with a guest identified through the checkout's own page, a cart that is
     * theirs, and the delivery chosen: what the checkout leaves before its payment step.
     */
    private function makeEveryOrderOfWaitForAnApprover(Customer $account): void
    {
        $fixtures = $this->fixtures();
        $company = (new Company())->setName('Express approvals');
        $company->save($this->getPropelConnection());
        $billing = $fixtures->address($fixtures->customer($fixtures->customerTitle()), $this->country);
        $billing->setCompanyId($company->getId())->save($this->getPropelConnection());
        $company->setBillingAddressId((int) $billing->getId())->save($this->getPropelConnection());

        $this->getService(CompanyFacade::class)->attach($company, $account, 'buyer', null, null, null);
        CompanyCustomerQuery::create()->findOneByCustomerId($account->getId())?->setApprovalAlways(1)->save($this->getPropelConnection());
        $this->getService(CompanyMembershipReader::class)->reset();
    }

    private function aGuestReadyToPay(): Cart
    {
        $this->openASessionWithACart();
        $this->client->submit($this->guestFormOf($this->requestIdentificationPage()));
        $this->assertResponseRedirectsTo('/checkout/delivery');

        $guest = $this->guestCustomerOf(self::GUEST_EMAIL);
        self::assertNotNull($guest);

        $cart = $this->cartOf((int) $guest->getId());
        $this->prepareTheCheckoutOf($cart);

        return $cart;
    }

    /**
     * What the checkout writes on the cart before its payment step, and enough stock for
     * the order to go through.
     */
    private function prepareTheCheckoutOf(Cart $cart): void
    {
        $fixtures = $this->fixtures();
        $delivery = $fixtures->cartAddress(null, $this->country);
        $invoice = $fixtures->cartAddress(null, $this->country);

        CartTableMap::clearInstancePool();
        CartTableMap::clearRelatedInstancePool();
        $fresh = CartQuery::create()->findPk($cart->getId());
        self::assertNotNull($fresh);

        foreach ($fresh->getCartItems() as $item) {
            $item->getProductSaleElements()?->setQuantity(100)->save($this->getPropelConnection());
        }

        $fresh->setAddressDeliveryId($delivery->getId())
            ->setAddressInvoiceId($invoice->getId())
            ->setDeliveryModuleId((int) ModuleQuery::create()->findOneByCode(FixedPostageDeliveryModule::MODULE_CODE)?->getId())
            ->setPostage((string) FixedPostageDeliveryModule::AMOUNT)
            ->save($this->getPropelConnection());
        CartTableMap::clearInstancePool();
        CartTableMap::clearRelatedInstancePool();
    }

    /**
     * What the wallet paid: the goods taxed for the delivery country plus the postage, and
     * the consents the buyer gave.
     */
    private function answerFor(Cart $cart): ExpressWalletAnswer
    {
        CartTableMap::clearInstancePool();
        CartTableMap::clearRelatedInstancePool();
        $fresh = CartQuery::create()->findPk($cart->getId());
        self::assertNotNull($fresh);

        $consents = [];
        foreach (ConsentQuery::create()->filterByActive(1)->find() as $consent) {
            $consents[(string) $consent->getCode()] = true;
        }

        return new ExpressWalletAnswer(
            round((float) $fresh->getTaxedAmount($this->country) + FixedPostageDeliveryModule::AMOUNT, 2),
            $consents,
        );
    }

    /**
     * The payment methods a buyer can choose: the theme drops those the shop judged invalid.
     *
     * @return list<string>
     */
    private function paymentMethodCodes(): array
    {
        $this->client->request('GET', '/api/front/payment/modules', server: ['HTTP_ACCEPT' => 'application/json']);

        self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());

        $modules = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);

        return array_column(array_filter($modules, static fn (array $module): bool => true === ($module['valid'] ?? null)), 'code');
    }

    /**
     * The order button that gives way to a wallet, and takes its place back once the zone
     * is off, ships with the theme. Reported as a skip on a theme without it: the core is
     * tested with whichever theme version it is given.
     */
    private function skipUnlessTheOrderButtonReadsTheCheckoutZone(): void
    {
        $themeRoot = $this->getService(TemplateHelperInterface::class)->getActiveFrontTemplate()->getAbsolutePath();
        $path = $themeRoot.\DIRECTORY_SEPARATOR.'components'.\DIRECTORY_SEPARATOR.'Organisms'.\DIRECTORY_SEPARATOR.'NextButton'.\DIRECTORY_SEPARATOR.'Base.php';

        if (!file_exists($path) || !str_contains((string) file_get_contents($path), 'isOfferedAtCheckout')) {
            self::markTestSkipped('The order button of the installed front-office theme does not read the checkout zone.');
        }
    }

    private function expressPaymentSlotsOn(string $path): Crawler
    {
        $this->forgetHydratedModels();
        $crawler = $this->client->request('GET', $path);

        self::assertSame(200, $this->client->getResponse()->getStatusCode(), 'The page must be served with a 200, or looking for the slot proves nothing.');

        return $crawler->filter('[data-express-payment-slot]');
    }

    /**
     * The payment cards of the wallet on a page of the checkout.
     */
    private function walletCardsOn(string $path): Crawler
    {
        $this->forgetHydratedModels();
        $crawler = $this->client->request('GET', $path);

        self::assertSame(200, $this->client->getResponse()->getStatusCode(), 'The page must be served with a 200, or counting its cards proves nothing.');
        self::assertGreaterThan(0, $crawler->filter('[data-live-module-id-param]')->count(), 'The page shows no payment card at all.');

        return $crawler->filter(\sprintf('[data-live-module-id-param="%d"]', $this->walletModuleId));
    }

    private function amount(string $token): void
    {
        $url = $this->getService(RouterInterface::class)->generate('express_checkout_amount', [
            'moduleCode' => ExpressPaymentTestModule::MODULE_CODE,
        ]);

        $this->client->request('POST', $url, server: ['HTTP_X_EXPRESS_CONFIRMATION_TOKEN' => $token]);
    }

    private function confirm(string $token): void
    {
        $url = $this->getService(RouterInterface::class)->generate('express_checkout_confirm', [
            'moduleCode' => ExpressPaymentTestModule::MODULE_CODE,
        ]);

        $this->client->request('POST', $url, server: ['HTTP_X_EXPRESS_CONFIRMATION_TOKEN' => $token]);
    }

    /**
     * @return array<string, mixed>
     */
    private function jsonAnswer(int $expectedStatus): array
    {
        $response = $this->client->getResponse();

        self::assertSame($expectedStatus, $response->getStatusCode(), (string) $response->getContent());

        $payload = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);

        return $payload;
    }

    private function tokenFor(Cart $cart): string
    {
        return $this->getService(ExpressCheckoutConfirmationToken::class)->issueFor($cart, $this->walletModuleId);
    }

    /**
     * The cart a sign-in left the account with. The login may have replaced the one the
     * visitor filled, which is why it is looked up rather than carried over.
     */
    private function cartOf(int $customerId): Cart
    {
        CartTableMap::clearInstancePool();

        $cart = CartQuery::create()->filterByCustomerId($customerId)->orderById(Criteria::DESC)->findOne();

        self::assertNotNull($cart, 'The sign-in must leave the account with the cart.');

        return $cart;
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

        if (null === AreaDeliveryModuleQuery::create()->filterByAreaId($countryArea->getAreaId())->filterByDeliveryModuleId($module->getId())->findOne()) {
            (new AreaDeliveryModule())
                ->setAreaId($countryArea->getAreaId())
                ->setDeliveryModuleId($module->getId())
                ->save($this->getPropelConnection());
        }
    }

    /** @return \ArrayObject<int, ExpressPaymentNotPlacedEvent> filled as the requests run */
    private function recordTheExpressPaymentsNotPlaced(): \ArrayObject
    {
        $reported = new \ArrayObject();
        $this->getService('event_dispatcher')->addListener(
            ExpressPaymentNotPlacedEvent::class,
            static function (ExpressPaymentNotPlacedEvent $event) use ($reported): void {
                $reported[] = $event;
            },
        );

        return $reported;
    }

    private function registerWallet(): int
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

        // Given the dispatcher of the kernel the requests run in: a wallet that takes the
        // money on the spot raises the status change through it.
        $wallet = new ExpressPaymentTestModule();
        $wallet->setDispatcher($this->getService('event_dispatcher'));
        static::getContainer()->set('module.'.ExpressPaymentTestModule::MODULE_CODE, $wallet);

        return (int) $module->getId();
    }
}
