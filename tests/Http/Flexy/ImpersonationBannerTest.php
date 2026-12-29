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

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Core\SharedCache\SharedCacheMode;
use Thelia\Domain\Checkout\Enum\CheckoutDisplayMode;
use Thelia\Domain\Sales\Impersonation\ImpersonationPaymentMode;
use Thelia\Domain\Sales\Impersonation\ImpersonationService;
use Thelia\Domain\Sales\Service\PortfolioResolver;
use Thelia\Domain\Sales\Service\SalesRepPortfolioService;
use Thelia\Model\Admin;
use Thelia\Model\AdminQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Customer;
use Thelia\Model\CustomerQuery;
use Thelia\Model\ImpersonationLogQuery;
use Thelia\Model\ModuleQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\RowsKeptInMemory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The storefront while an administrator acts on behalf of a customer: a banner on every page that
 * says so and gives the administrator their identity back, and no form for what the core refuses.
 *
 * The banner belongs to the theme, which ships on its own release cycle: a theme older than this
 * feature is reported as skipped. The entry link is asked of the core the way the back office asks
 * it, from the session of the administrator, without rendering a back-office page: the test kernel
 * is never rebooted, and a back-office page rendered first would resolve the storefront templates
 * of the next requests in the back-office theme.
 */
final class ImpersonationBannerTest extends WebIntegrationTestCase
{
    private const BANNER = '[data-testid="impersonation-banner"]';

    /** Answered by a listener of the test only. */
    private const ENTRY_PATH = '/test-impersonation-entry';

    private AdminSessionInjector $injector;

    private FixtureFactory $factory;

    private Customer $customer;

    /** @var array<string, string> */
    private array $settingsBefore = [];

    private ?\Closure $cartOfTheVisit = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (!class_exists(\FlexyBundle\Components\Molecules\ImpersonationBanner\Base::class)) {
            self::markTestSkipped('The installed front-office theme has no impersonation banner yet.');
        }

        $this->injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);
        $this->factory = new FixtureFactory($this->getPropelConnection());
        $this->customer = $this->factory->customer($this->factory->customerTitle());
    }

    protected function tearDown(): void
    {
        foreach ($this->settingsBefore as $key => $value) {
            ConfigQuery::write($key, $value);
        }
        ConfigQuery::resetCache();

        if (null !== $this->cartOfTheVisit) {
            $this->getService(EventDispatcherInterface::class)->removeListener(KernelEvents::REQUEST, $this->cartOfTheVisit);
        }

        if (isset($this->injector)) {
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);
            $this->injector->clear();
        }

        parent::tearDown();
    }

    public function testNoBannerOutsideAnImpersonation(): void
    {
        $this->injector->setAdmin($this->salesRep());

        $crawler = $this->client->request('GET', '/');

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(0, $crawler->filter(self::BANNER));
    }

    public function testTheBannerNamesTheCustomerOnEveryKindOfPage(): void
    {
        $this->enterAsTheCustomer();

        foreach (['/', '/contact', '/account', '/checkout/cart'] as $url) {
            $crawler = $this->client->request('GET', $url);

            self::assertSame(200, $this->client->getResponse()->getStatusCode(), $url);
            $banner = $crawler->filter(self::BANNER);
            self::assertCount(1, $banner, $url.': the banner is there.');
            self::assertStringContainsString((string) $this->customer->getLastname(), $banner->text(), $url.': the customer is named.');
            self::assertCount(1, $banner->filter('form[action$="/impersonation/stop"] [data-testid="impersonation-banner-stop"]'), $url.': the way out is there.');
            self::assertSame('SkipLink', $crawler->filter('body a')->first()->attr('class'), $url.': the skip link stays the first tab stop.');
        }
    }

    public function testTheAccountShowsNoFormForWhatTheCoreRefuses(): void
    {
        $this->enterAsTheCustomer();

        $crawler = $this->client->request('GET', '/account');

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(1, $crawler->filter('[data-testid="account-impersonation-notice"]'));
        self::assertCount(0, $crawler->filter('form[action$="/account/password"]'), 'No password form.');
        self::assertCount(0, $crawler->filter('form[action$="/account/personal-data"]'), 'No export of the personal data.');
        self::assertCount(0, $crawler->filter('form[action$="/customer/update"]'), 'No form for the identity and the e-mail address.');
    }

    /**
     * The pages carry the name of the customer: even with the shared cache on, none of them may be
     * kept by a proxy and served to another visitor.
     */
    public function testEveryPageOfTheImpersonationStaysPrivate(): void
    {
        $this->writeSetting(SharedCacheMode::CONFIG_KEY, SharedCacheMode::ENABLED->value);
        $this->enterAsTheCustomer();

        foreach (['/', '/contact', '/checkout/cart'] as $url) {
            $this->client->request('GET', $url);
            $response = $this->client->getResponse();

            self::assertSame(200, $response->getStatusCode(), $url);
            self::assertFalse($response->headers->hasCacheControlDirective('public'), $url.': not public.');
            self::assertFalse($response->headers->hasCacheControlDirective('s-maxage'), $url.': no shared lifetime.');
            self::assertTrue($response->headers->hasCacheControlDirective('private') || $response->headers->hasCacheControlDirective('no-store'), $url.': private.');
            self::assertFalse($response->headers->has('Surrogate-Control'), $url.': nothing announced to a proxy.');
        }
    }

    /**
     * An invitation would create or attach a company account that outlives the impersonation.
     */
    public function testACompanyInvitationIsRefused(): void
    {
        $this->enterAsTheCustomer();

        $this->client->request('POST', '/account/company/invitations', ['email' => 'someone@example.com']);

        $response = $this->client->getResponse();
        self::assertSame(403, $response->getStatusCode());
        self::assertStringContainsString('not allowed while acting on behalf of a customer', (string) $response->getContent());
    }

    #[DataProvider('tunnels')]
    public function testThePaymentStepSaysThatPayingIsNotAllowed(CheckoutDisplayMode $displayMode, string $url): void
    {
        $this->writeSetting('checkout_display_mode', $displayMode->value);
        $this->writeSetting(ImpersonationPaymentMode::CONFIG_KEY, ImpersonationPaymentMode::Forbidden->value);
        $this->enterAsTheCustomer();
        $this->fillTheCartUpToThePaymentStep();

        $crawler = $this->client->request('GET', $url);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $notice = $crawler->filter('[data-testid="checkout-impersonation-payment-refusal"]');
        self::assertCount(1, $notice, 'The step says why nothing is offered.');
        self::assertStringContainsString('Payment is not allowed while you act on behalf of a customer.', $notice->text());
        self::assertStringNotContainsString('Choose a payment method to continue.', $crawler->text(), 'No choice is asked for where none is offered.');
    }

    #[DataProvider('tunnels')]
    public function testThePaymentStepSaysNothingOfItWhenPayingIsAllowed(CheckoutDisplayMode $displayMode, string $url): void
    {
        $this->writeSetting('checkout_display_mode', $displayMode->value);
        $this->writeSetting(ImpersonationPaymentMode::CONFIG_KEY, ImpersonationPaymentMode::Allowed->value);
        $this->enterAsTheCustomer();
        $this->fillTheCartUpToThePaymentStep();

        $crawler = $this->client->request('GET', $url);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(0, $crawler->filter('[data-testid="checkout-impersonation-payment-refusal"]'));
        self::assertStringContainsString('Choose a payment method to continue.', $crawler->text());
    }

    /**
     * @return iterable<string, array{0: CheckoutDisplayMode, 1: string}>
     */
    public static function tunnels(): iterable
    {
        yield 'one page per step' => [CheckoutDisplayMode::Steps, '/checkout/payment'];
        yield 'one page' => [CheckoutDisplayMode::OnePage, '/checkout/cart'];
    }

    public function testTheBannerGivesTheAdministratorTheirIdentityBack(): void
    {
        $this->enterAsTheCustomer();
        $crawler = $this->client->request('GET', '/');

        $this->client->submit($crawler->filter(self::BANNER.' form')->form());

        $response = $this->client->getResponse();
        self::assertTrue($response->isRedirection());
        self::assertStringContainsString('/admin/customer/update', (string) $response->headers->get('Location'), 'Back on the sheet of the customer.');

        $crawler = $this->client->request('GET', '/');
        self::assertCount(0, $crawler->filter(self::BANNER), 'The banner is gone with the impersonation.');
    }

    /**
     * The administrator did not sign in with the password of the customer.
     */
    public function testANewPasswordOfTheCustomerDoesNotEndTheImpersonation(): void
    {
        $this->enterAsTheCustomer();
        // The session answers from now on, not the injector.
        $this->injector->clear();
        self::assertCount(1, $this->client->request('GET', '/')->filter(self::BANNER));

        RowsKeptInMemory::forget();
        CustomerQuery::create()->findPk($this->customer->getId())->setPassword('Another-password-1')->save();
        RowsKeptInMemory::forget();

        self::assertCount(1, $this->client->request('GET', '/')->filter(self::BANNER));
    }

    public function testANewPasswordOfTheAdministratorEndsTheImpersonation(): void
    {
        $this->enterAsTheCustomer();
        $this->injector->clear();
        self::assertCount(1, $this->client->request('GET', '/')->filter(self::BANNER));

        $log = ImpersonationLogQuery::create()->filterByCustomerId($this->customer->getId())->findOne();
        RowsKeptInMemory::forget();
        AdminQuery::create()->findPk($log->getAdminId())->setPassword('Another-password-1')->save();
        RowsKeptInMemory::forget();

        self::assertCount(0, $this->client->request('GET', '/')->filter(self::BANNER));
        $this->client->request('GET', '/account');
        self::assertTrue($this->client->getResponse()->isRedirection(), 'Nobody is signed in any more.');

        RowsKeptInMemory::forget();
        $log = ImpersonationLogQuery::create()->findPk($log->getId());
        self::assertNotNull($log->getEndedAt(), 'The log is closed.');
        self::assertSame(ImpersonationService::REASON_REVOKED, $log->getEndReason());
    }

    private function enterAsTheCustomer(): void
    {
        $this->injector->setAdmin($this->salesRep());
        $customerId = (int) $this->customer->getId();
        $impersonation = $this->getService(ImpersonationService::class);
        $issueTheLink = static function (RequestEvent $event) use ($impersonation, $customerId): void {
            if (self::ENTRY_PATH === $event->getRequest()->getPathInfo()) {
                $event->setResponse(new RedirectResponse($impersonation->entryUrl($customerId)));
            }
        };
        // After the session and the administrator are in place (200), before the router (32).
        $dispatcher = $this->getService(EventDispatcherInterface::class);
        $dispatcher->addListener(KernelEvents::REQUEST, $issueTheLink, 100);

        try {
            $this->client->request('GET', self::ENTRY_PATH);
        } finally {
            $dispatcher->removeListener(KernelEvents::REQUEST, $issueTheLink);
        }

        $entry = (string) $this->client->getResponse()->headers->get('Location');
        self::assertStringContainsString('/impersonation/start?', $entry);

        $this->client->request('GET', $entry);
        self::assertTrue($this->client->getResponse()->isRedirection(), 'The entry link opens the shop.');
    }

    /**
     * A download, so that no delivery address nor carrier stands between the cart and the payment.
     */
    private function fillTheCartUpToThePaymentStep(): void
    {
        $connection = $this->getPropelConnection();
        $country = $this->factory->country();
        $address = $this->factory->address($this->customer, $country);
        $cart = $this->factory->cart($this->customer);
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(['isDefault' => false]), $this->factory->currency(), ['baseQuantity' => 100]);
        $product->setVirtual(1)->save($connection);
        $this->factory->cartItem($cart, $product);
        $cart
            ->setAddressDeliveryId($this->factory->cartAddress($address, $country)->getId())
            ->setAddressInvoiceId($this->factory->cartAddress($address, $country)->getId())
            ->setDeliveryModuleId((int) ModuleQuery::create()->findOneByCode('VirtualProductDelivery')->getId())
            ->setPostage('0')
            ->setPostageTax('0')
            ->save($connection);

        $this->cartOfTheVisit = static function (RequestEvent $event) use ($cart): void {
            $event->getRequest()->getSession()->set(Session::SESSION_CART_ID_NAME, $cart->getId());
        };
        $this->getService(EventDispatcherInterface::class)->addListener(KernelEvents::REQUEST, $this->cartOfTheVisit, 100);
    }

    private function writeSetting(string $key, string $value): void
    {
        $this->settingsBefore[$key] ??= (string) ConfigQuery::read($key, '');
        ConfigQuery::write($key, $value);
        ConfigQuery::resetCache();
    }

    private function salesRep(): Admin
    {
        $admin = $this->factory->restrictedAdmin([
            AdminResources::CUSTOMER => [AccessManager::VIEW],
            AdminResources::CUSTOMER_IMPERSONATION => [AccessManager::VIEW],
            AdminResources::HOME => [AccessManager::VIEW],
        ]);
        $admin->eraseCredentials();
        $portfolios = $this->getService(SalesRepPortfolioService::class);
        $portfolios->markSalesRep((int) $admin->getId(), true);
        $admin->setIsSalesRep(1);
        $portfolios->assignCustomers((int) $admin->getId(), [(int) $this->customer->getId()]);
        $this->getService(PortfolioResolver::class)->reset();

        return $admin;
    }
}
