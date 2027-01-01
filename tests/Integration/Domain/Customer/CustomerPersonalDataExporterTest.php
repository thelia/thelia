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

use Symfony\Component\EventDispatcher\EventDispatcherInterface as ListenableEventDispatcherInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\Customer\CustomerPersonalDataExportEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Customer\Service\CustomerPersonalDataExporter;
use Thelia\Domain\Customer\Service\CustomerPersonalDataProviderInterface;
use Thelia\Domain\Order\Enum\OrderHistoryActorType;
use Thelia\Domain\Order\Enum\OrderHistoryEventType;
use Thelia\Domain\Payment\CustomerPaymentMethodService;
use Thelia\Model\Customer;
use Thelia\Model\Module;
use Thelia\Model\ModuleQuery;
use Thelia\Model\Newsletter;
use Thelia\Model\Order;
use Thelia\Model\OrderConsent;
use Thelia\Model\OrderHistory;
use Thelia\Model\OrderProduct;
use Thelia\Model\TagElement;
use Thelia\Module\BaseModule;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;
use Thelia\Tests\Integration\Domain\Subscription\SubscriptionScenario;
use Thelia\Tests\Support\Payment\StoredMethodsPaymentModule;

final class CustomerPersonalDataExporterTest extends IntegrationTestCase
{
    use SubscriptionScenario;

    private FixtureFactory $factory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->factory = $this->createFixtureFactory();
        StoredMethodsPaymentModule::reset();
        $this->setUpTheSubscriptionShop();
    }

    protected function tearDown(): void
    {
        $this->tearDownTheSubscriptionShop();
        StoredMethodsPaymentModule::reset();

        parent::tearDown();
    }

    public function testExportCollectsTheWholeCustomerFile(): void
    {
        $customer = $this->createCustomerWithHistory();

        $event = new CustomerPersonalDataExportEvent($customer);
        $this->getService(EventDispatcherInterface::class)->dispatch(
            $event,
            TheliaEvents::CUSTOMER_PERSONAL_DATA_EXPORT,
        );

        $personalData = $event->getPersonalData();

        self::assertCoreSectionsComeFirst($personalData);

        self::assertSame('Exported', $personalData['customer']['firstname']);
        self::assertSame('exporter-subject@test.com', $personalData['customer']['email']);
        self::assertArrayNotHasKey('password', $personalData['customer']);

        self::assertCount(1, $personalData['addresses']);
        self::assertSame('Exported', $personalData['addresses'][0]['firstname']);

        self::assertCount(1, $personalData['orders']);
        $order = $personalData['orders'][0];
        self::assertNotNull($order['reference']);
        self::assertSame(12.5, (float) $order['postage']);
        self::assertNotNull($order['invoice_address']);
        self::assertNotNull($order['delivery_address']);
        self::assertCount(1, $order['products']);
        self::assertSame('REF-EXPORTER', $order['products'][0]['product_reference']);

        // The address the consent was given from is personal data the shop keeps on
        // purpose, so the person can ask for it.
        self::assertCount(1, $order['consents']);
        self::assertSame('terms_and_conditions', $order['consents'][0]['code']);
        self::assertSame('I accept the terms and conditions of sale', $order['consents'][0]['title']);
        self::assertTrue($order['consents'][0]['accepted']);
        self::assertSame('203.0.113.7', $order['consents'][0]['ip_address']);
        self::assertNotNull($order['consents'][0]['answered_at']);

        self::assertNotEmpty($personalData['carts']);

        self::assertNotNull($personalData['newsletter']);
        self::assertSame('exporter-subject@test.com', $personalData['newsletter']['email']);
    }

    public function testExportOrderIncludesTheFullHistoryInChronologicalOrderWithoutAdminId(): void
    {
        $customer = $this->createCustomerWithHistory();
        $order = $this->factory->order($customer);
        $admin = $this->factory->admin(['firstname' => 'Jane', 'lastname' => 'Admin']);

        $this->createHistoryEntry($order, [
            'eventType' => OrderHistoryEventType::ORDER_CREATED->value,
            'actorType' => OrderHistoryActorType::SYSTEM->value,
            'actorLabel' => 'System',
            'visibleToCustomer' => 1,
        ]);
        $this->createHistoryEntry($order, [
            'eventType' => OrderHistoryEventType::STATUS_CHANGED->value,
            'actorType' => OrderHistoryActorType::ADMIN->value,
            'actorLabel' => 'Jane Admin',
            'adminId' => $admin->getId(),
            'payload' => ['from' => 'not_paid', 'to' => 'paid'],
            'comment' => 'Internal note: payment double-checked by phone',
            'visibleToCustomer' => 0,
        ]);
        $this->createHistoryEntry($order, [
            'eventType' => OrderHistoryEventType::EMAIL_SENT->value,
            'actorType' => OrderHistoryActorType::SYSTEM->value,
            'actorLabel' => 'System',
            'comment' => 'Order confirmation sent',
            'visibleToCustomer' => 1,
        ]);

        $event = new CustomerPersonalDataExportEvent($customer);
        $this->getService(EventDispatcherInterface::class)->dispatch(
            $event,
            TheliaEvents::CUSTOMER_PERSONAL_DATA_EXPORT,
        );

        $exportedOrder = $this->findExportedOrder($event->getPersonalData(), $order->getRef());
        $history = $exportedOrder['history'];

        self::assertCount(3, $history);

        self::assertSame(OrderHistoryEventType::ORDER_CREATED->value, $history[0]['event_type']);
        self::assertSame(OrderHistoryEventType::STATUS_CHANGED->value, $history[1]['event_type']);
        self::assertSame(OrderHistoryEventType::EMAIL_SENT->value, $history[2]['event_type']);

        // The internal note is exported like any other entry: order history is
        // data attached to the customer's own order, not a channel the shop
        // reserves for itself.
        self::assertFalse($history[1]['visible_to_customer']);
        self::assertSame('Internal note: payment double-checked by phone', $history[1]['comment']);
        self::assertSame(OrderHistoryActorType::ADMIN->value, $history[1]['actor_type']);
        self::assertSame('Jane Admin', $history[1]['actor_label']);
        self::assertSame(['from' => 'not_paid', 'to' => 'paid'], $history[1]['payload']);
        self::assertNotNull($history[1]['date']);
        self::assertArrayNotHasKey('admin_id', $history[1]);

        self::assertTrue($history[0]['visible_to_customer']);
        self::assertTrue($history[2]['visible_to_customer']);
    }

    public function testExportCarriesTheGiftMessagesOfTheOrdersAndOfTheCarts(): void
    {
        $customer = $this->factory->customer($this->factory->customerTitle());
        $this->factory->order($customer)->setGiftMessage('Happy birthday Zoe')->save();
        $this->factory->cart($customer)->setGiftMessage('Merry Christmas Ana')->save();

        $personalData = $this->getService(CustomerPersonalDataExporter::class)->export($customer);

        self::assertSame('Happy birthday Zoe', $personalData['orders'][0]['gift_message'] ?? null);
        self::assertContains('Merry Christmas Ana', array_column($personalData['carts'], 'gift_message'));
    }

    public function testExportOrderHistoryIsEmptyWhenTheOrderHasNoEntry(): void
    {
        $customer = $this->createCustomerWithHistory();
        $order = $this->factory->order($customer);

        $event = new CustomerPersonalDataExportEvent($customer);
        $this->getService(EventDispatcherInterface::class)->dispatch(
            $event,
            TheliaEvents::CUSTOMER_PERSONAL_DATA_EXPORT,
        );

        $exportedOrder = $this->findExportedOrder($event->getPersonalData(), $order->getRef());

        self::assertSame([], $exportedOrder['history']);
    }

    /**
     * @param array<string, mixed> $personalData
     *
     * @return array<string, mixed>
     */
    private function findExportedOrder(array $personalData, ?string $orderReference): array
    {
        foreach ($personalData['orders'] as $exportedOrder) {
            if ($exportedOrder['reference'] === $orderReference) {
                return $exportedOrder;
            }
        }

        self::fail(\sprintf('No exported order found with reference "%s".', $orderReference));
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function createHistoryEntry(Order $order, array $overrides): void
    {
        (new OrderHistory())
            ->setOrderId($order->getId())
            ->setEventType($overrides['eventType'])
            ->setActorType($overrides['actorType'])
            ->setActorLabel($overrides['actorLabel'])
            ->setAdminId($overrides['adminId'] ?? null)
            ->setPayload(isset($overrides['payload']) ? json_encode($overrides['payload'], \JSON_THROW_ON_ERROR) : null)
            ->setComment($overrides['comment'] ?? null)
            ->setVisibleToCustomer($overrides['visibleToCustomer'])
            ->save($this->getPropelConnection());
    }

    public function testExportIncludesTheSectionsDeclaredByModules(): void
    {
        $customer = $this->createCustomerWithHistory();

        $provider = new class implements CustomerPersonalDataProviderInterface {
            public function getPersonalDataSectionName(): string
            {
                return 'loyalty';
            }

            public function exportPersonalData(Customer $customer): array
            {
                return ['points' => 120];
            }

            public function anonymizePersonalData(Customer $customer): void
            {
            }
        };

        $personalData = (new CustomerPersonalDataExporter([$provider]))->export($customer);

        self::assertCoreSectionsComeFirst($personalData);
        self::assertSame(['points' => 120], $personalData['loyalty']);
    }

    /**
     * A module adds its section through CustomerPersonalDataProviderInterface
     * or by listening to the event after core: the core sections stay, in
     * their order, and the module section comes on top of them.
     */
    public function testExportKeepsTheCoreSectionsWhenAModuleAddsOne(): void
    {
        $customer = $this->createCustomerWithHistory();

        $dispatcher = $this->getService(EventDispatcherInterface::class);
        self::assertInstanceOf(ListenableEventDispatcherInterface::class, $dispatcher);
        $dispatcher->addListener(
            TheliaEvents::CUSTOMER_PERSONAL_DATA_EXPORT,
            static fn (CustomerPersonalDataExportEvent $event): CustomerPersonalDataExportEvent => $event->addSection('loyalty', ['points' => 120]),
            64,
        );

        $event = new CustomerPersonalDataExportEvent($customer);
        $dispatcher->dispatch($event, TheliaEvents::CUSTOMER_PERSONAL_DATA_EXPORT);

        $personalData = $event->getPersonalData();

        self::assertCoreSectionsComeFirst($personalData);
        self::assertSame(['points' => 120], $personalData['loyalty']);
    }

    public function testExportRejectsAProviderReusingACoreSectionName(): void
    {
        $customer = $this->createCustomerWithHistory();

        $provider = new class implements CustomerPersonalDataProviderInterface {
            public function getPersonalDataSectionName(): string
            {
                return 'orders';
            }

            public function exportPersonalData(Customer $customer): array
            {
                return [];
            }

            public function anonymizePersonalData(Customer $customer): void
            {
            }
        };

        $this->expectException(\LogicException::class);

        (new CustomerPersonalDataExporter([$provider]))->export($customer);
    }

    /**
     * The tags an administrator put on a customer are internal markers, and the
     * file handed to that customer must carry no trace of them — not even an
     * empty section, which is why the clean-up lives in CustomerAnonymizer
     * rather than behind CustomerPersonalDataProviderInterface: the exporter
     * writes a section for every provider it holds, empty or not.
     */
    public function testExportCarriesNoTagSectionForATaggedCustomer(): void
    {
        $customer = $this->createCustomerWithHistory();
        $tag = $this->factory->tag(['label' => 'Bad payer']);
        $this->factory->tagElement($tag, TagElement::ELEMENT_KEY_CUSTOMER, $customer->getId());

        $event = new CustomerPersonalDataExportEvent($customer);
        $this->getService(EventDispatcherInterface::class)->dispatch(
            $event,
            TheliaEvents::CUSTOMER_PERSONAL_DATA_EXPORT,
        );

        $personalData = $event->getPersonalData();

        self::assertCoreSectionsComeFirst($personalData);
        self::assertSame([], array_filter(
            array_keys($personalData),
            static fn (string $sectionName): bool => str_contains($sectionName, 'tag'),
        ));

        // The label itself, wherever it might have slipped in. Not a naive search
        // for "tag": "postage" contains it.
        self::assertStringNotContainsString('Bad payer', json_encode($personalData, \JSON_THROW_ON_ERROR));
    }

    /**
     * Modules add sections through CustomerPersonalDataProviderInterface, so the
     * export holds the core sections, in their order, and possibly more.
     *
     * @param array<string, mixed> $personalData
     */
    private static function assertCoreSectionsComeFirst(array $personalData): void
    {
        self::assertSame(
            CustomerPersonalDataExporter::CORE_SECTION_NAMES,
            \array_slice(array_keys($personalData), 0, \count(CustomerPersonalDataExporter::CORE_SECTION_NAMES)),
            'The core sections must all be exported, in their order, before any module section.',
        );
    }

    /**
     * The provider reference is a secret handed to the payment module, never to
     * the person reading their own export.
     */
    public function testExportIncludesStoredPaymentMethodsWithoutTheToken(): void
    {
        $customer = $this->createCustomerWithHistory();
        $module = $this->paymentModuleRow(StoredMethodsPaymentModule::class);
        $this->getService(CustomerPaymentMethodService::class)->register(
            $customer,
            $module,
            'pm_export_secret_token',
            'Visa ending 4242',
            new \DateTimeImmutable('today +5 years'),
        );

        $event = new CustomerPersonalDataExportEvent($customer);
        $this->getService(EventDispatcherInterface::class)->dispatch(
            $event,
            TheliaEvents::CUSTOMER_PERSONAL_DATA_EXPORT,
        );

        $personalData = $event->getPersonalData();

        self::assertCount(1, $personalData['payment_methods']);
        $exportedMethod = $personalData['payment_methods'][0];
        self::assertSame(StoredMethodsPaymentModule::getModuleCode(), $exportedMethod['module_code']);
        self::assertSame('Visa ending 4242', $exportedMethod['label']);
        self::assertTrue($exportedMethod['is_default']);
        self::assertNotNull($exportedMethod['expires_at']);
        self::assertNotNull($exportedMethod['created_at']);

        self::assertStringNotContainsString(
            'pm_export_secret_token',
            json_encode($personalData, \JSON_THROW_ON_ERROR),
            'The provider token must never appear in the customer export.',
        );
    }

    /**
     * What was subscribed to, with the values frozen on the subscription, each installment with
     * the reference of its order, the history, and the label of the method: never its token.
     */
    public function testExportIncludesTheSubscriptionsWithoutTheTokenOfTheirMethod(): void
    {
        [$subscription, , $method] = $this->aSubscription(['CommitmentCount' => 3]);
        $this->moveTo('2028-03-01 10:00:00');
        $this->biller()->bill((int) $subscription->getId());
        $this->aSubscription();

        $personalData = $this->getService(CustomerPersonalDataExporter::class)->export($subscription->getCustomer());

        self::assertContains('subscriptions', CustomerPersonalDataExporter::CORE_SECTION_NAMES);
        self::assertCount(1, $personalData['subscriptions'], 'Only the subscriptions of this customer.');
        $exported = $personalData['subscriptions'][0];
        self::assertSame($subscription->getRef(), $exported['reference']);
        self::assertSame('active', $exported['status']);
        self::assertSame('month', $exported['period_unit']);
        self::assertSame(3, $exported['commitment_count']);
        self::assertSame('Visa ending 4242', $exported['payment_method_label']);
        self::assertSame($subscription->getInitialOrder()->getRef(), $exported['initial_order_reference']);
        self::assertSame([1, 2], array_column($exported['installments'], 'number'));
        self::assertSame(['paid', 'paid'], array_column($exported['installments'], 'state'));
        self::assertSame(['active'], array_column($exported['history'], 'to'), 'The creation is the one line of history of a subscription that never changed status.');
        self::assertSame([], $this->getService(CustomerPersonalDataExporter::class)->export($this->aCustomer())['subscriptions']);
        self::assertStringNotContainsString((string) $method->getToken(), json_encode($personalData, \JSON_THROW_ON_ERROR), 'The token of the method never appears in the export.');
    }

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

    private function createCustomerWithHistory(): Customer
    {
        $customer = $this->factory->customer(
            $this->factory->customerTitle(),
            [
                'firstname' => 'Exported',
                'lastname' => 'Subject',
                'email' => 'exporter-subject@test.com',
            ],
        );

        $this->factory->address($customer, null, null, ['firstname' => 'Exported']);

        $newsletter = new Newsletter();
        $newsletter
            ->setEmail('exporter-subject@test.com')
            ->setFirstname('Exported')
            ->setLastname('Subject')
            ->save($this->getPropelConnection());

        $order = $this->factory->order($customer, ['postage' => '12.5', 'postageTax' => '2.5']);

        $orderProduct = new OrderProduct();
        $orderProduct
            ->setOrderId($order->getId())
            ->setProductRef('REF-EXPORTER')
            ->setProductSaleElementsRef('REF-EXPORTER-PSE')
            ->setTitle('Product')
            ->setQuantity(1)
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

        return $customer;
    }
}
