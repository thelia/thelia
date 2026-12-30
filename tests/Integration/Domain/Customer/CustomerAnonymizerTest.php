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

namespace Thelia\Tests\Integration\Domain\Customer;

use PHPUnit\Framework\Attributes\DataProvider;
use Propel\Runtime\ActiveQuery\Criteria;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\Customer\CustomerAnonymizeEvent;
use Thelia\Core\Event\Customer\CustomerGroupChangedEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Customer\Service\CustomerAnonymizer;
use Thelia\Domain\Customer\Service\CustomerPersonalDataProviderInterface;
use Thelia\Domain\Order\Enum\OrderHistoryActorType;
use Thelia\Domain\Order\Enum\OrderHistoryEventType;
use Thelia\Domain\Payment\CustomerPaymentMethodService;
use Thelia\Domain\Subscription\Enum\ActorType;
use Thelia\Domain\Subscription\Enum\SubscriptionStatus;
use Thelia\Domain\Subscription\SubscriptionLifecycle;
use Thelia\Model\Address;
use Thelia\Model\AddressQuery;
use Thelia\Model\AdminLog;
use Thelia\Model\AdminLogQuery;
use Thelia\Model\CartQuery;
use Thelia\Model\Customer;
use Thelia\Model\CustomerGroupQuery;
use Thelia\Model\CustomerPaymentMethodQuery;
use Thelia\Model\CustomerQuery;
use Thelia\Model\CustomerVersionQuery;
use Thelia\Model\Event\CustomerEvent;
use Thelia\Model\Map\AdminLogTableMap;
use Thelia\Model\Map\OrderAddressTableMap;
use Thelia\Model\Map\OrderTableMap;
use Thelia\Model\Module;
use Thelia\Model\ModuleQuery;
use Thelia\Model\Newsletter;
use Thelia\Model\NewsletterQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderAddressQuery;
use Thelia\Model\OrderConsent;
use Thelia\Model\OrderConsentQuery;
use Thelia\Model\OrderHistory;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderVersionQuery;
use Thelia\Model\SubscriptionHistoryQuery;
use Thelia\Model\SubscriptionQuery;
use Thelia\Model\TagElement;
use Thelia\Model\TagElementQuery;
use Thelia\Model\TagQuery;
use Thelia\Module\BaseModule;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;
use Thelia\Tests\Integration\Domain\Subscription\SubscriptionScenario;
use Thelia\Tests\Support\Payment\RefusingStoredMethodsPaymentModule;
use Thelia\Tests\Support\Payment\StoredMethodsPaymentModule;

final class CustomerAnonymizerTest extends IntegrationTestCase
{
    use SubscriptionScenario;

    private FixtureFactory $factory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->factory = $this->createFixtureFactory();
        StoredMethodsPaymentModule::reset();
        RefusingStoredMethodsPaymentModule::reset();
        $this->setUpTheSubscriptionShop();
    }

    protected function tearDown(): void
    {
        $this->tearDownTheSubscriptionShop();
        StoredMethodsPaymentModule::reset();
        RefusingStoredMethodsPaymentModule::reset();

        parent::tearDown();
    }

    public function testAnonymizeKeepsTheOrderAndItsAmounts(): void
    {
        $customer = $this->createCustomerWithHistory();
        $order = $customer->getOrders()->getFirst();
        self::assertInstanceOf(Order::class, $order);

        $orderId = $order->getId();
        $orderReference = $order->getRef();

        $this->anonymize($customer);

        $reloadedOrder = OrderQuery::create()->findPk($orderId);
        self::assertNotNull($reloadedOrder, 'Anonymizing a customer must not delete the orders.');
        self::assertSame($orderReference, $reloadedOrder->getRef());
        self::assertSame($customer->getId(), $reloadedOrder->getCustomerId());
        self::assertSame('12.500000', $reloadedOrder->getPostage());
        self::assertSame('2.500000', $reloadedOrder->getPostageTax());

        $orderProduct = $reloadedOrder->getOrderProducts()->getFirst();
        self::assertNotNull($orderProduct);
        self::assertSame('99.990000', $orderProduct->getPrice());
        self::assertSame(2.0, $orderProduct->getQuantity());
    }

    public function testAnonymizeMovesTheAccountBackToTheDefaultGroupAndAnnouncesIt(): void
    {
        $customer = $this->createCustomerWithHistory();
        $group = $this->factory->customerGroup('anonymized-pro', 10.0);
        $customer->setCustomerGroupId($group->getId())->save();
        $heard = [];
        $listener = static function (CustomerGroupChangedEvent $event) use (&$heard): void {
            $heard[] = $event;
        };
        $dispatcher = $this->getService(EventDispatcherInterface::class);
        $dispatcher->addListener(TheliaEvents::CUSTOMER_GROUP_CHANGED, $listener);

        try {
            $this->anonymize($customer);
        } finally {
            $dispatcher->removeListener(TheliaEvents::CUSTOMER_GROUP_CHANGED, $listener);
        }

        $reloaded = CustomerQuery::create()->findPk($customer->getId());
        self::assertNotNull($reloaded);
        self::assertSame(CustomerGroupQuery::findDefault()->getId(), $reloaded->getCustomerGroupId(), 'The group an administrator chose says something about the person.');
        self::assertCount(1, $heard);
        self::assertSame($group->getId(), $heard[0]->getPreviousCustomerGroupId());
        self::assertSame(CustomerGroupQuery::findDefault()->getId(), $heard[0]->getCustomerGroupId());
    }

    public function testAnonymizeErasesTheAccountIdentity(): void
    {
        $customer = $this->createCustomerWithHistory();

        $this->anonymize($customer);

        $reloaded = CustomerQuery::create()->findPk($customer->getId());
        self::assertNotNull($reloaded);
        self::assertSame(CustomerAnonymizer::ANONYMIZED_VALUE, $reloaded->getFirstname());
        self::assertSame(CustomerAnonymizer::ANONYMIZED_VALUE, $reloaded->getLastname());
        self::assertStringEndsWith('@'.CustomerAnonymizer::ANONYMIZED_EMAIL_DOMAIN, (string) $reloaded->getEmail());
        self::assertSame('', $reloaded->getPassword());
        self::assertNull($reloaded->getAlgo());
        self::assertNull($reloaded->getRememberMeToken());
        self::assertNull($reloaded->getRememberMeSerial());
        self::assertNull($reloaded->getConfirmationToken());
        self::assertSame(0, $reloaded->getEnable());
    }

    public function testAnonymizeErasesTheGiftMessageOfTheOrdersAndOfTheirHistory(): void
    {
        $customer = $this->createCustomerWithHistory();
        $order = $customer->getOrders()->getFirst();
        self::assertInstanceOf(Order::class, $order);
        $order->setDisableVersioning(false)->setGiftMessage('Happy birthday Zoe')->save();
        self::assertGreaterThan(0, OrderVersionQuery::create()->filterById($order->getId())->filterByGiftMessage('Happy birthday Zoe')->count());

        $this->anonymize($customer);

        OrderTableMap::clearInstancePool();
        self::assertNull(OrderQuery::create()->findPk($order->getId())?->getGiftMessage());
        self::assertSame(0, OrderVersionQuery::create()->filterById($order->getId())->filterByGiftMessage(null, Criteria::ISNOTNULL)->count());
    }

    /**
     * The consent rows are the shop's evidence that the buyer agreed to something, so
     * what they agreed to stays. The address they agreed from is what identifies them,
     * and goes with the rest of the identity.
     */
    public function testAnonymizeErasesTheAddressTheConsentsWereGivenFrom(): void
    {
        $customer = $this->createCustomerWithHistory();
        $order = $customer->getOrders()->getFirst();
        self::assertInstanceOf(Order::class, $order);

        $this->anonymize($customer);

        $orderConsent = OrderConsentQuery::create()->filterByOrderId($order->getId())->findOne();
        self::assertNotNull($orderConsent, 'Anonymizing must not delete the record of what was agreed to.');
        self::assertNull($orderConsent->getIpAddress());
        self::assertSame('I accept the terms and conditions of sale', $orderConsent->getTitle());
        self::assertTrue($orderConsent->isAccepted());
    }

    /**
     * The history of an order says what happened and who did it. What happened is
     * kept, because the order is kept. Who did it goes where that author was this
     * customer: the label on those entries is their customer reference, which is one
     * lookup away from the person.
     */
    public function testAnonymizeErasesTheCustomerLabelLeftInTheOrderHistory(): void
    {
        $customer = $this->createCustomerWithHistory();
        $order = $customer->getOrders()->getFirst();
        self::assertInstanceOf(Order::class, $order);

        $customerEntry = $this->orderHistoryEntry(
            $order,
            OrderHistoryActorType::CUSTOMER,
            (string) $customer->getRef(),
        );
        $moduleEntry = $this->orderHistoryEntry($order, OrderHistoryActorType::MODULE, 'Cheque');

        $this->anonymize($customer);

        $customerEntry->reload(false, $this->getPropelConnection());
        $moduleEntry->reload(false, $this->getPropelConnection());

        self::assertNull($customerEntry->getActorLabel(), 'The buyer must no longer be named as the author.');
        self::assertSame(
            OrderHistoryActorType::CUSTOMER->value,
            $customerEntry->getActorType(),
            'The line stays, and still says a customer acted.',
        );
        self::assertSame(
            'Cheque',
            $moduleEntry->getActorLabel(),
            'An entry authored by a module names the module, not the buyer, and is left alone.',
        );
    }

    public function testAnonymizeStampsTheAccountWithTheErasureDate(): void
    {
        $customer = $this->createCustomerWithHistory();
        self::assertNull($customer->getAnonymizedAt(), 'An account carrying an identity must not be marked.');

        $this->anonymize($customer);

        $reloaded = CustomerQuery::create()->findPk($customer->getId());
        self::assertNotNull($reloaded);
        self::assertNotNull(
            $reloaded->getAnonymizedAt(),
            'Nothing else tells an anonymous account from an account that simply has no name yet.',
        );
    }

    /**
     * The marker records when the data actually went away, so replaying the
     * operation must not push the date forward.
     */
    public function testAnonymizingTwiceKeepsTheFirstErasureDate(): void
    {
        $customer = $this->createCustomerWithHistory();
        $customer->setAnonymizedAt(new \DateTime('2020-01-02 03:04:05'))->save($this->getPropelConnection());

        $this->anonymize($customer);

        $reloaded = CustomerQuery::create()->findPk($customer->getId());
        self::assertNotNull($reloaded);
        self::assertSame('2020-01-02 03:04:05', $reloaded->getAnonymizedAt('Y-m-d H:i:s'));
    }

    public function testAnonymizeLeavesNoIdentifyingDataBehind(): void
    {
        $customer = $this->createCustomerWithHistory();
        $customerId = $customer->getId();

        $this->anonymize($customer);

        self::assertSame(
            0,
            AddressQuery::create()->filterByCustomerId($customerId)->count(),
            'The address book must be deleted.',
        );
        self::assertSame(
            0,
            CartQuery::create()->filterByCustomerId($customerId)->count(),
            'The carts must be deleted.',
        );
        self::assertSame(
            0,
            NewsletterQuery::create()->filterByEmail('anonymizer-subject@test.com')->count(),
            'The newsletter subscription must be deleted.',
        );
        self::assertSame(
            0,
            CustomerVersionQuery::create()->filterById($customerId)->count(),
            'The versionable history keeps a readable copy of the identity and must be deleted.',
        );

        $order = OrderQuery::create()->filterByCustomerId($customerId)->findOne();
        self::assertNotNull($order);

        foreach ([$order->getInvoiceOrderAddressId(), $order->getDeliveryOrderAddressId()] as $orderAddressId) {
            $orderAddress = OrderAddressQuery::create()->findPk($orderAddressId);
            self::assertNotNull($orderAddress);
            self::assertSame(CustomerAnonymizer::ANONYMIZED_VALUE, $orderAddress->getLastname());
            self::assertSame(CustomerAnonymizer::ANONYMIZED_VALUE, $orderAddress->getAddress1());
            self::assertNull($orderAddress->getPhone());
            self::assertNull($orderAddress->getCompany());
            self::assertNotNull(
                $orderAddress->getCountryId(),
                'The country justifies the tax rate applied on the order and must be kept.',
            );
        }
    }

    /**
     * A back-office edit of a customer writes their identity twice in the
     * audit trail: in the message, composed from the name, and in the
     * serialized request, which holds the whole posted form.
     */
    public function testAnonymizeErasesTheIdentityLeftInTheAdminLog(): void
    {
        $customer = $this->createCustomerWithHistory();

        $editLog = $this->adminLog(
            AdminResources::CUSTOMER,
            $customer->getId(),
            'UPDATE',
            'Customer Anonymizer Subject (ID '.$customer->getId().') modified',
            'POST /admin/customer/save lastname=Subject&email=anonymizer-subject@test.com',
        );

        $this->anonymize($customer);

        $rewritten = AdminLogQuery::create()->findPk($editLog->getId());
        self::assertNotNull($rewritten);
        self::assertSame(CustomerAnonymizer::ANONYMIZED_ADMIN_LOG_MESSAGE, $rewritten->getMessage());
        self::assertNull($rewritten->getRequest());

        self::assertSame('admin-login', $rewritten->getAdminLogin(), 'An erasure must not erase who performed the logged action.');
        self::assertSame('UPDATE', $rewritten->getAction());
        self::assertSame($customer->getId(), $rewritten->getResourceId());
        self::assertSame('2020-01-02 03:04:05', $rewritten->getCreatedAt('Y-m-d H:i:s'), 'The trail must still say when the action happened.');
        self::assertNotSame(
            '2020-01-02 03:04:05',
            $rewritten->getUpdatedAt('Y-m-d H:i:s'),
            'The rewrite is itself recorded, rather than letting an audited row change silently.',
        );
    }

    /**
     * The rewrite is bounded to the rows about that customer: an audit trail
     * that erased entries about other resources, or about other customers,
     * would destroy evidence unrelated to the erasure.
     */
    public function testAnonymizeLeavesTheAdminLogOfOtherResourcesUntouched(): void
    {
        $customer = $this->createCustomerWithHistory();
        $otherCustomer = $this->factory->customer($this->factory->customerTitle());

        $orderLog = $this->adminLog(AdminResources::ORDER, $customer->getId(), 'UPDATE', 'Order 12 modified', 'order payload');
        $otherCustomerLog = $this->adminLog(AdminResources::CUSTOMER, $otherCustomer->getId(), 'UPDATE', 'Customer Other Person modified', 'other payload');

        $this->anonymize($customer);

        $reloadedOrderLog = AdminLogQuery::create()->findPk($orderLog->getId());
        self::assertNotNull($reloadedOrderLog);
        self::assertSame('Order 12 modified', $reloadedOrderLog->getMessage());
        self::assertSame('order payload', $reloadedOrderLog->getRequest());
        self::assertSame('2020-01-02 03:04:05', $reloadedOrderLog->getUpdatedAt('Y-m-d H:i:s'), 'The row must not be written at all.');

        $reloadedOtherCustomerLog = AdminLogQuery::create()->findPk($otherCustomerLog->getId());
        self::assertNotNull($reloadedOtherCustomerLog);
        self::assertSame('Customer Other Person modified', $reloadedOtherCustomerLog->getMessage());
        self::assertSame('other payload', $reloadedOtherCustomerLog->getRequest());
    }

    /**
     * @return iterable<string, array{string, string, string, bool}>
     */
    public static function entriesOfOtherScreensNamingTheCustomer(): iterable
    {
        yield 'created from the sheet of a company' => [AdminResources::COMPANY, 'Customer 5 created and attached to company 3', "POST /admin/companies/3/buyers/create HTTP/1.1\r\n\r\nfirstname=Zo%C3%A9&lastname=O%27Subject&email=zoe.subject%2Bshop%40test.com&role_code=buyer", false];
        yield 'named by the message' => [AdminResources::ORDER, 'Order 12 of Zoé O\'Subject edited', 'POST /admin/order/12', true];
        yield 'searched by e-mail address' => [AdminResources::ORDER, 'Orders exported', 'GET /admin/orders?q=Zoe.Subject%2Bshop@test.com HTTP/1.1', false];
        yield 'written by the admin API' => [AdminResources::ORDER, 'Refused', '{"firstname":"Zo\u00e9","lastname":"O\'Subject"}', false];
        yield 'an earlier e-mail address' => [AdminResources::COMPANY, 'Buyer attached', 'email=earlier.subject%40test.com', false];
        yield 'the last name first' => [AdminResources::ORDER, 'Orders exported', 'GET /admin/orders?q=O%27Subject+Zo%C3%A9 HTTP/1.1', false];
        yield 'the delivery address of an order' => [AdminResources::ORDER, 'Order address edited', 'order_address%5Blastname%5D=O%27Subject&order_address%5Bfirstname%5D=Zo%C3%A9&address1=9+rue+du+Port', false];
        yield 'far into a very long entry of escaped JSON' => [AdminResources::ORDER, 'Refused', '{"comment":"'.str_repeat('\\u00e9', 60000).'","email":"zoe.subject+shop@test.com"}', false];
    }

    /**
     * The trail of the other screens holds the posted form too: whichever one wrote the customer,
     * nothing may name them once erased.
     */
    #[DataProvider('entriesOfOtherScreensNamingTheCustomer')]
    public function testAnonymizeErasesTheIdentityFromTheEntriesOfTheOtherScreens(string $resource, string $message, string $request, bool $messageErased): void
    {
        $customer = $this->customerNamedInTheAdminLog();
        $entry = $this->adminLog($resource, 3, 'UPDATE', $message, $request);

        $this->anonymize($customer);

        $this->assertErased($entry, $messageErased ? CustomerAnonymizer::ANONYMIZED_ADMIN_LOG_MESSAGE : $message);
    }

    public function testAnonymizeErasesTheEntriesOfTheAddressBookWhateverTheyHold(): void
    {
        $customer = $this->customerNamedInTheAdminLog();
        $address = $customer->getAddresses()->getFirst();
        self::assertInstanceOf(Address::class, $address);
        $entry = $this->adminLog(AdminResources::ADDRESS, (int) $address->getId(), 'UPDATE', 'Address Home modified', 'address1=1+former+street');

        $this->anonymize($customer);

        $this->assertErased($entry, CustomerAnonymizer::ANONYMIZED_ADMIN_LOG_MESSAGE);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function entriesAboutSomebodyElse(): iterable
    {
        yield 'an e-mail address that ends the same' => ['email=another.zoe.subject%2Bshop%40test.com'];
        yield 'an e-mail address that starts the same' => ['email=zoe.subject%2Bshop%40test.com.example'];
        yield 'the same first name' => ['firstname=Zo%C3%A9&lastname=Else'];
        yield 'a last name that only starts the same' => ['firstname=Zo%C3%A9&lastname=O%27Subjects'];
        yield 'a neighbour' => ['firstname=Ann&lastname=Else&address1=7+all%C3%A9e+des+Pins&zipcode=63000'];
        yield 'two people on one order' => ['delivery%5Bfirstname%5D=Zo%C3%A9&delivery%5Blastname%5D=Else&invoice%5Bfirstname%5D=Luc&invoice%5Blastname%5D=O%27Subject'];
        yield 'both names in the text of a product' => ['title=The+Zo%C3%A9+shirt&chapo=Drawn+by+the+house+of+O%27Subject'];
    }

    #[DataProvider('entriesAboutSomebodyElse')]
    public function testAnonymizeLeavesTheEntriesAboutSomebodyElse(string $request): void
    {
        $customer = $this->customerNamedInTheAdminLog();
        $entry = $this->adminLog(AdminResources::COMPANY, 3, 'UPDATE', 'Company 3 modified', $request);

        $this->anonymize($customer);

        AdminLogTableMap::clearInstancePool();
        self::assertSame($request, AdminLogQuery::create()->findPk($entry->getId())?->getRequest());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function waysToWriteANameWithoutALatinLetter(): iterable
    {
        yield 'a form' => ['firstname=%D0%98%D0%B2%D0%B0%D0%BD&lastname=%D0%9F%D0%B5%D1%82%D1%80%D0%BE%D0%B2'];
        yield 'escaped JSON' => ['{"firstname":"\u0418\u0432\u0430\u043d","lastname":"\u041f\u0435\u0442\u0440\u043e\u0432"}'];
        yield 'plain JSON' => ['{"firstname":"Иван","lastname":"Петров"}'];
    }

    #[DataProvider('waysToWriteANameWithoutALatinLetter')]
    public function testAnonymizeFindsANameWithoutALatinLetter(string $request): void
    {
        $customer = $this->factory->customer($this->factory->customerTitle(), ['firstname' => 'Иван', 'lastname' => 'Петров']);
        $entry = $this->adminLog(AdminResources::COMPANY, 3, 'UPDATE', 'Company 3 modified', $request);

        $this->anonymize($customer);

        $this->assertErased($entry, 'Company 3 modified');
    }

    /**
     * Every anonymized account holds the same values: anonymizing one again is not a search for them.
     */
    public function testAnonymizingAgainLeavesTheTrailOfTheOtherAnonymizedAccounts(): void
    {
        $customer = $this->createCustomerWithHistory();
        $this->anonymize($customer);
        $entry = $this->adminLog(AdminResources::ORDER, 3, 'UPDATE', 'Order 3 modified', 'firstname=anonymous&lastname=anonymous&address1=anonymous&zipcode=anonymous');

        $this->anonymize($customer);

        AdminLogTableMap::clearInstancePool();
        self::assertNotNull(AdminLogQuery::create()->findPk($entry->getId())?->getRequest());
    }

    public function testDeletingAnAccountErasesItFromTheAdminLog(): void
    {
        $customer = $this->customerNamedInTheAdminLog(withOrder: false);
        $ofTheCustomer = $this->adminLog(AdminResources::CUSTOMER, (int) $customer->getId(), 'UPDATE', 'Customer Zoé O\'Subject modified', 'lastname=O%27Subject');
        $ofTheCompany = $this->adminLog(AdminResources::COMPANY, 3, 'CREATE', 'Customer created', 'email=zoe.subject%2Bshop%40test.com');

        $this->getService(EventDispatcherInterface::class)->dispatch(new CustomerEvent($customer), TheliaEvents::CUSTOMER_DELETEACCOUNT);

        $this->assertErased($ofTheCustomer, CustomerAnonymizer::ANONYMIZED_ADMIN_LOG_MESSAGE);
        $this->assertErased($ofTheCompany, 'Customer created');
    }

    private function customerNamedInTheAdminLog(bool $withOrder = true): Customer
    {
        $customer = $this->factory->customer($this->factory->customerTitle(), ['firstname' => 'Zoé', 'lastname' => "O'Subject", 'email' => 'earlier.subject@test.com']);
        $customer->setEmail('zoe.subject+shop@test.com')->save($this->getPropelConnection());
        $this->factory->address($customer)->save($this->getPropelConnection());

        if ($withOrder) {
            $this->factory->order($customer);
        }

        return $customer;
    }

    private function assertErased(AdminLog $entry, string $message): void
    {
        AdminLogTableMap::clearInstancePool();
        $erased = AdminLogQuery::create()->findPk($entry->getId());
        self::assertNull($erased?->getRequest());
        self::assertSame($message, $erased->getMessage());
        self::assertSame('admin-login', $erased->getAdminLogin());
        self::assertSame('2020-01-02 03:04:05', $erased->getCreatedAt('Y-m-d H:i:s'));
    }

    public function testAnonymizeCallsThePersonalDataProviders(): void
    {
        $customer = $this->createCustomerWithHistory();

        $provider = new class implements CustomerPersonalDataProviderInterface {
            /** @var array<int, int> */
            public array $anonymizedCustomerIds = [];

            public function getPersonalDataSectionName(): string
            {
                return 'recording';
            }

            public function exportPersonalData(Customer $customer): array
            {
                return ['seen' => $customer->getId()];
            }

            public function anonymizePersonalData(Customer $customer): void
            {
                $this->anonymizedCustomerIds[] = $customer->getId();
            }
        };

        $this->anonymizerWithProviders([$provider])->anonymize($customer);

        self::assertSame([$customer->getId()], $provider->anonymizedCustomerIds);
    }

    /**
     * Anonymization runs in a transaction, so a module that fails aborts the
     * whole operation instead of leaving a half-erased account behind. Only
     * the propagation is asserted here: this test itself runs inside the
     * transaction opened by IntegrationTestCase, where the inner rollback is
     * deferred to the outer one.
     */
    public function testAnonymizeStopsWhenAProviderFails(): void
    {
        $customer = $this->createCustomerWithHistory();

        $failingProvider = new class implements CustomerPersonalDataProviderInterface {
            public function getPersonalDataSectionName(): string
            {
                return 'failing';
            }

            public function exportPersonalData(Customer $customer): array
            {
                return [];
            }

            public function anonymizePersonalData(Customer $customer): void
            {
                throw new \RuntimeException('module failure');
            }
        };

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('module failure');

        $this->anonymizerWithProviders([$failingProvider])->anonymize($customer);
    }

    /**
     * @param iterable<CustomerPersonalDataProviderInterface> $providers
     */
    private function anonymizerWithProviders(iterable $providers): CustomerAnonymizer
    {
        return new CustomerAnonymizer($this->getService(CustomerPaymentMethodService::class), $providers);
    }

    private function adminLog(string $resource, int $resourceId, string $action, string $message, string $request): AdminLog
    {
        $adminLog = new AdminLog();
        $adminLog
            ->setAdminLogin('admin-login')
            ->setResource($resource)
            ->setResourceId($resourceId)
            ->setAction($action)
            ->setMessage($message)
            ->setRequest($request)
            ->setCreatedAt(new \DateTime('2020-01-02 03:04:05'))
            ->setUpdatedAt(new \DateTime('2020-01-02 03:04:05'))
            ->save($this->getPropelConnection());

        return $adminLog;
    }

    /**
     * Anonymizing drops the internal markers with the rest of the identity: the
     * tags say something about the person, not about the accounting record the
     * orders are.
     */
    public function testAnonymizeRemovesTheTagsOfTheCustomer(): void
    {
        $customer = $this->createCustomerWithHistory();
        $tag = $this->factory->tag(['label' => 'Anonymized subject']);
        $this->factory->tagElement($tag, TagElement::ELEMENT_KEY_CUSTOMER, $customer->getId());

        $this->anonymize($customer);

        self::assertSame(
            0,
            TagElementQuery::create()
                ->filterByElementKey(TagElement::ELEMENT_KEY_CUSTOMER)
                ->filterByElementId($customer->getId())
                ->count(),
        );
        self::assertNotNull(
            TagQuery::create()->findPk($tag->getId()),
            'Anonymizing one customer must not delete a tag other customers may carry.',
        );
    }

    private function orderHistoryEntry(Order $order, OrderHistoryActorType $actorType, string $actorLabel): OrderHistory
    {
        $entry = new OrderHistory();
        $entry
            ->setOrderId($order->getId())
            ->setEventType(OrderHistoryEventType::NOTE->value)
            ->setActorType($actorType->value)
            ->setActorLabel($actorLabel)
            ->setComment('Something happened to this order.')
            ->setVisibleToCustomer(0)
            ->save($this->getPropelConnection());

        return $entry;
    }

    public function testAnonymizeErasesTheVatVerificationOfAnExemptOrderButKeepsItsExemption(): void
    {
        $customer = $this->createCustomerWithHistory();
        $order = $customer->getOrders()->getFirst();
        self::assertInstanceOf(Order::class, $order);
        OrderAddressQuery::create()
            ->filterById($order->getInvoiceOrderAddressId())
            ->update([
                'Company' => 'Acme',
                'VatNumber' => 'BE0123456789',
                'VatVerifiedAt' => '2026-09-20 10:00:00',
                'VatVerifiedName' => 'Acme SPRL',
                'VatExempted' => 1,
                'VatExemptedAmount' => '20.000000',
            ]);

        $this->anonymize($customer);

        OrderAddressTableMap::clearInstancePool();
        $invoiceAddress = OrderAddressQuery::create()->findPk($order->getInvoiceOrderAddressId());
        self::assertNotNull($invoiceAddress);
        self::assertNull($invoiceAddress->getVatNumber());
        self::assertNull($invoiceAddress->getVatVerifiedAt());
        self::assertNull($invoiceAddress->getVatVerifiedName());
        self::assertSame(1, $invoiceAddress->getVatExempted());
        self::assertSame('20.000000', $invoiceAddress->getVatExemptedAmount());
    }

    /**
     * The row goes with the rest of the identity, and the provider is told only
     * once the erasure has committed: forgetAllOf() hands the anonymizer a
     * callback for exactly this, run after the transaction closes.
     */
    public function testAnonymizeDropsStoredPaymentMethodsAndTellsTheProviderAfterCommit(): void
    {
        $customer = $this->createCustomerWithHistory();
        $module = $this->paymentModuleRow(StoredMethodsPaymentModule::class);
        $method = $this->getService(CustomerPaymentMethodService::class)
            ->register($customer, $module, 'pm_anonymizer', 'Visa ending 4242', null);
        $methodId = $method->getId();

        $this->anonymize($customer);

        self::assertSame(
            0,
            CustomerPaymentMethodQuery::create()->filterById($methodId)->count(),
            'Stored payment methods must be dropped by the anonymization.',
        );
        self::assertSame(
            [$methodId],
            StoredMethodsPaymentModule::$forgottenMethodIds,
            'The provider is told once the erasure transaction has committed.',
        );
    }

    /**
     * The subscriptions are charged to a person who no longer is one: every running one is
     * cancelled and ended by the system, with a line of history, whatever its state, and the
     * orders it emitted stay as the accounting record they are.
     */
    public function testAnonymizeEndsTheRunningSubscriptionsAndKeepsTheirOrders(): void
    {
        [$active] = $this->aSubscription(['Pausable' => 1]);
        $customer = $active->getCustomer();
        $this->moveTo('2028-03-01 10:00:00');
        $this->biller()->bill((int) $active->getId());
        $installmentOrders = $this->installmentOrdersOf($this->reloaded($active));
        self::assertCount(1, $installmentOrders);

        $this->anonymize($customer);

        $ended = $this->reloaded($active);
        self::assertSame(SubscriptionStatus::Ended->value, $ended->getStatus());
        self::assertNull($ended->getNextBillingAt(), 'Nothing is left to bill.');
        self::assertNull($ended->getCustomerPaymentMethodId(), 'The method went with the stored methods.');
        self::assertSame(
            ['cancelled', 'ended'],
            \array_slice(SubscriptionHistoryQuery::create()->filterBySubscriptionId($active->getId())->orderById()->select('ToStatus')->find()->toArray(), -2),
        );
        self::assertSame('system', SubscriptionHistoryQuery::create()->filterBySubscriptionId($active->getId())->orderById('DESC')->findOne()->getActorType());
        self::assertSame(2, OrderQuery::create()->filterByCustomerId($customer->getId())->count(), 'The initial order and the installment are kept.');
        self::assertCount(0, $this->getMailerMessages(), 'Nobody is told of the cancellation of an erased customer.');
    }

    public function testAnonymizeEndsASubscriptionThatIsAlreadyCancelledAndLeavesAnEndedOneAlone(): void
    {
        [$cancelled] = $this->aSubscription();
        $this->getService(SubscriptionLifecycle::class)->cancel($cancelled, ActorType::Customer, (int) $cancelled->getCustomerId());
        $customer = $cancelled->getCustomer();

        $this->anonymize($customer);
        $historyAfterTheFirstErasure = SubscriptionHistoryQuery::create()->filterBySubscriptionId($cancelled->getId())->count();
        $this->anonymize($customer);

        self::assertSame(SubscriptionStatus::Ended->value, $this->reloaded($cancelled)->getStatus());
        self::assertSame($historyAfterTheFirstErasure, SubscriptionHistoryQuery::create()->filterBySubscriptionId($cancelled->getId())->count(), 'An ended subscription is not ended again.');
        self::assertSame(1, SubscriptionQuery::create()->filterByCustomerId($customer->getId())->count(), 'The record of the subscription is kept.');
    }

    /**
     * The erasure of personal data does not wait on a third party: a provider
     * that refuses is only logged, never allowed to keep the row or to hold
     * the other callbacks back.
     */
    public function testAnonymizeDropsAStoredPaymentMethodEvenWhenItsProviderRefuses(): void
    {
        $customer = $this->createCustomerWithHistory();
        $refusingModule = $this->paymentModuleRow(RefusingStoredMethodsPaymentModule::class);
        $acceptingModule = $this->paymentModuleRow(StoredMethodsPaymentModule::class);
        $service = $this->getService(CustomerPaymentMethodService::class);

        $refused = $service->register($customer, $refusingModule, 'pm_refused', 'Visa ending 1111', null);
        $accepted = $service->register($customer, $acceptingModule, 'pm_accepted', 'Visa ending 2222', null);

        $this->anonymize($customer);

        self::assertSame(
            0,
            CustomerPaymentMethodQuery::create()->filterById([$refused->getId(), $accepted->getId()])->count(),
            'Both rows are dropped in the anonymization transaction, whatever a provider later answers.',
        );
        self::assertSame([$refused->getId()], RefusingStoredMethodsPaymentModule::$askedToForgetMethodIds);
        self::assertSame(
            [$accepted->getId()],
            StoredMethodsPaymentModule::$forgottenMethodIds,
            'The other provider is still told, even though the first one refused.',
        );
    }

    /**
     * @param class-string<BaseModule> $moduleClass
     */
    private function paymentModuleRow(string $moduleClass): Module
    {
        $code = $moduleClass::getModuleCode();
        $existing = ModuleQuery::create()->findOneByCode($code);

        if (null !== $existing) {
            return $existing;
        }

        $module = (new Module())
            ->setCode($code)
            ->setFullNamespace($moduleClass)
            ->setVersion('1.0.0')
            ->setType(BaseModule::PAYMENT_MODULE_TYPE)
            ->setCategory('payment')
            ->setActivate(BaseModule::IS_ACTIVATED);
        $module->save($this->getPropelConnection());

        return $module;
    }

    private function anonymize(Customer $customer): void
    {
        $this->getService(EventDispatcherInterface::class)->dispatch(
            new CustomerAnonymizeEvent($customer),
            TheliaEvents::CUSTOMER_ANONYMIZE,
        );
    }

    /**
     * A customer with everything core knows how to store about a person:
     * an account, an address, a newsletter subscription, a cart and a paid
     * order carrying a product line.
     */
    private function createCustomerWithHistory(): Customer
    {
        $customer = $this->factory->customer(
            $this->factory->customerTitle(),
            [
                'firstname' => 'Anonymizer',
                'lastname' => 'Subject',
                'email' => 'anonymizer-subject@test.com',
            ],
        );

        $this->factory->address($customer);

        $newsletter = new Newsletter();
        $newsletter
            ->setEmail('anonymizer-subject@test.com')
            ->setFirstname('Anonymizer')
            ->setLastname('Subject')
            ->save($this->getPropelConnection());

        $order = $this->factory->order($customer, ['postage' => '12.5', 'postageTax' => '2.5']);

        $orderProduct = new OrderProduct();
        $orderProduct
            ->setOrderId($order->getId())
            ->setProductRef('REF-ANONYMIZER')
            ->setProductSaleElementsRef('REF-ANONYMIZER-PSE')
            ->setTitle('Product')
            ->setQuantity(2)
            ->setPrice('99.99')
            ->setWasNew(0)
            ->setWasInPromo(0)
            ->save($this->getPropelConnection());

        (new OrderConsent())
            ->setOrderId($order->getId())
            ->setConsentCode('terms_and_conditions')
            ->setTitle('I accept the terms and conditions of sale')
            ->setAccepted(1)
            ->setIpAddress('203.0.113.7')
            ->save($this->getPropelConnection());

        // The factory already created the cart backing the order; add one more
        // so that a cart without an order is covered too.
        $this->factory->cart($customer);

        return $customer;
    }
}
