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

namespace Thelia\Tests\Integration\Domain\Purchasing;

use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Thelia\Core\Event\PdfEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Template\Parser\ParserResolver;
use Thelia\Core\Template\TemplateHelperInterface;
use Thelia\Domain\Purchasing\Enum\SupplierOrderState;
use Thelia\Domain\Purchasing\SupplierOrder\Exception\SupplierOrderNotSentException;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderDocumentContext;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderPdfService;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderSender;
use Thelia\Domain\Purchasing\SupplierOrder\SupplierOrderService;
use Thelia\Model\ConfigQuery;
use Thelia\Model\CountryQuery;
use Thelia\Model\Supplier;
use Thelia\Model\SupplierOrder;
use Thelia\Model\SupplierOrderLineOrder;
use Thelia\Model\SupplierOrderLineQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;
use Thelia\Test\RecordingMailerFactory;

/**
 * The purchase order, its document and the e-mail that carries it, without a request.
 */
final class SupplierOrderSenderTest extends IntegrationTestCase
{
    use PurchasingFixtures;

    private FixtureFactory $factory;

    private SupplierOrderService $service;

    /** @var list<Email> */
    private array $delivered = [];

    /** @var list<array<string, mixed>> what each e-mail was written from */
    private array $contexts = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->factory = $this->createFixtureFactory();
        $this->service = $this->getService(SupplierOrderService::class);
        $this->delivered = [];
        $this->contexts = [];
        ConfigQuery::write('store_name', 'Acme Shop');
        ConfigQuery::write('store_email', 'shop@acme.example');
        ConfigQuery::resetCache();
    }

    protected function tearDown(): void
    {
        ConfigQuery::resetCache();

        parent::tearDown();
    }

    public function testTheFirstSendingCarriesTheAgreedVariablesDatedAndNothingOfTheCustomer(): void
    {
        $this->skipWithoutTheTemplates();
        [$order, $supplier] = $this->draftOf(3, ['price' => '4.5', 'leadTimeDays' => 4]);
        $customer = $this->factory->customer($this->factory->customerTitle());
        $customerOrder = $this->factory->order($customer);
        // Opened by a sale: its line keeps the customer order that asked for it.
        foreach (SupplierOrderLineQuery::create()->filterBySupplierOrderId($order->getId())->find($this->getPropelConnection()) as $line) {
            (new SupplierOrderLineOrder())->setSupplierOrderLineId($line->getId())->setOrderId($customerOrder->getId())->setQuantity($line->getQuantity())->save($this->getPropelConnection());
        }
        $today = new \DateTimeImmutable('today');

        // The draft is sent as it is: what the e-mail and its document are written from is read
        // once the order is marked as sent and dated.
        $this->sender()->send($order->getId(), 'Merci de confirmer la date.', [], 'fr_FR', null);

        self::assertCount(1, $this->contexts);
        $context = $this->contexts[0];

        self::assertSame(['supplier_order', 'supplier', 'lines', 'totals', 'locale', 'document_locale', 'supplier_order_ref', 'custom_message'], array_keys($context));
        self::assertSame(['id', 'ref', 'state', 'currency_code', 'sent_at', 'expected_on', 'acknowledgement_ref', 'source_order_ref', 'payment_terms'], array_keys($context['supplier_order']));
        self::assertSame(['name', 'order_email', 'address1', 'address2', 'zipcode', 'city', 'country', 'phone'], array_keys($context['supplier']));
        self::assertSame(['position', 'supplier_ref', 'ref', 'title', 'quantity', 'unit_price', 'total', 'expected_on'], array_keys($context['lines'][0]));
        self::assertSame(['total_excluding_taxes', 'line_count'], array_keys($context['totals']));

        self::assertSame('sent', $context['supplier_order']['state']);
        self::assertSame($today->format('Y-m-d'), $context['supplier_order']['sent_at']);
        self::assertNotNull($context['supplier_order']['expected_on']);
        self::assertNotContains(null, array_column($context['lines'], 'expected_on'), 'every line is dated');
        self::assertSame($context['supplier_order']['expected_on'], max(array_column($context['lines'], 'expected_on')));
        self::assertSame($customerOrder->getRef(), $context['supplier_order']['source_order_ref']);
        self::assertSame('30 jours fin de mois', $context['supplier_order']['payment_terms']);
        self::assertSame('Textiles Martin', $context['supplier']['name']);
        self::assertSame((string) $supplier->getCountry()?->setLocale('fr_FR')->getTitle(), $context['supplier']['country'], 'in the language of the sender');
        self::assertNotSame((string) $supplier->getCountry()?->setLocale('en_US')->getTitle(), $context['supplier']['country']);
        self::assertSame(1, $context['lines'][0]['position']);
        self::assertSame(2.0, $context['lines'][0]['quantity']);
        self::assertSame('4.500000', $context['lines'][0]['unit_price']);
        self::assertSame('9.000000', $context['lines'][0]['total']);
        self::assertSame('27.000000', $context['totals']['total_excluding_taxes']);
        self::assertSame(3, $context['totals']['line_count']);
        self::assertSame('fr_FR', $context['locale']);
        self::assertSame('Merci de confirmer la date.', $context['custom_message']);

        $flat = json_encode($context, \JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString((string) $customer->getEmail(), $flat);
        self::assertStringNotContainsString((string) $customer->getLastname(), $flat);
    }

    public function testAnAddressThatIsNotOneLeavesTheDraftAsItWas(): void
    {
        foreach (['not an address', "achats@martin.example\r\nBcc: spy@evil.example", "achats@martin.example\nX-Injected: 1"] as $address) {
            [$order, $supplier] = $this->draftOf(1);
            $supplier->setOrderEmail($address)->save($this->getPropelConnection());

            try {
                $this->sender()->send($order->getId(), 'Hello', [], 'en_US', null);
                self::fail('An invalid address is refused: '.$address);
            } catch (SupplierOrderNotSentException $notSent) {
                self::assertSame(SupplierOrderNotSentException::INVALID_ADDRESS, $notSent->getReason());
            }

            self::assertSame(SupplierOrderState::Draft->value, $this->reread($order)->getState());
        }

        self::assertSame([], $this->delivered);
    }

    public function testASupplierWithoutAddressIsRefused(): void
    {
        [$order, $supplier] = $this->draftOf(1);
        $supplier->setOrderEmail(null)->save($this->getPropelConnection());

        $this->expectExceptionObject(SupplierOrderNotSentException::noAddress());

        $this->sender()->send($order->getId(), null, [], 'en_US', null);
    }

    public function testAShopWithoutAddressSendsNothingAndLeavesTheDraft(): void
    {
        [$order] = $this->draftOf(1);
        ConfigQuery::write('store_email', '');
        ConfigQuery::resetCache();

        try {
            $this->sender()->send($order->getId(), null, [], 'en_US', null);
            self::fail('Without an address of the shop, nothing is sent.');
        } catch (SupplierOrderNotSentException $notSent) {
            self::assertSame(SupplierOrderNotSentException::NO_SHOP_ADDRESS, $notSent->getReason());
        }

        self::assertSame(SupplierOrderState::Draft->value, $this->reread($order)->getState());
    }

    public function testTheOrderIsMailedToTheSupplierWithItsPdfAndTheShopInCopy(): void
    {
        $this->skipWithoutTheTemplates();
        [$order] = $this->draftOf(3, ['price' => '4.5']);

        $sent = $this->sender()->send($order->getId(), "Merci de confirmer la date.\r\n", ['shop@acme.example'], 'fr_FR', null);

        self::assertSame(SupplierOrderState::Sent->value, $sent->getState());
        self::assertSame('Merci de confirmer la date.', $this->reread($order)->getMessage());
        self::assertCount(1, $this->delivered);
        $email = $this->delivered[0];
        self::assertSame('achats@martin.example', $email->getTo()[0]->getAddress());
        self::assertSame('shop@acme.example', $email->getCc()[0]->getAddress());
        self::assertStringContainsString((string) $order->getRef(), (string) $email->getSubject());
        self::assertStringContainsString('Merci de confirmer la date.', (string) $email->getTextBody());

        $attachments = $email->getAttachments();
        self::assertCount(1, $attachments);
        self::assertSame($order->getRef().'.pdf', $attachments[0]->getFilename());
        self::assertStringStartsWith('%PDF', $attachments[0]->getBody());
    }

    public function testAMailServerThatRefusesIsNotQuotedInTheRefusal(): void
    {
        $this->skipWithoutTheTemplates();
        [$order] = $this->draftOf(1);
        $cause = new \RuntimeException('Failed to authenticate on SMTP server "smtp.shop.example:587" with username "smtp-account".');

        try {
            $this->sender($cause)->send($order->getId(), null, [], 'en_US', null);
            self::fail('The mail server refused.');
        } catch (SupplierOrderNotSentException $notSent) {
            self::assertSame(SupplierOrderNotSentException::MAIL_FAILED, $notSent->getReason());
            self::assertStringNotContainsString('smtp', strtolower($notSent->getMessage()));
            self::assertSame($cause, $notSent->getPrevious());
        }
    }

    public function testThePurchaseOrderOfAHundredLinesIsRendered(): void
    {
        $this->skipWithoutTheTemplates();
        [$order] = $this->draftOf(100, ['price' => '1.25']);

        $pdf = $this->getService(SupplierOrderPdfService::class)->render($this->reread($order), 'en_US');

        self::assertStringStartsWith('%PDF', $pdf);
    }

    public function testThePurchaseOrderIsTheDocumentEvenWhenAnEmailWasWrittenBeforeIt(): void
    {
        $this->skipWithoutTheTemplates();
        [$order] = $this->draftOf(1, ['price' => '4.5']);
        $order = $this->reread($order);

        // The e-mail theme and the PDF theme both have a supplier_order template. An e-mail
        // written earlier in the same process (the payment of the customer order, when the
        // purchase order leaves on its own) must not lend its template to the document.
        $this->getService(\Thelia\Mailer\MailerFactory::class)->createEmailMessage(
            SupplierOrderSender::MESSAGE_CODE,
            ['shop@acme.example' => 'Acme Shop'],
            ['achats@martin.example' => 'Textiles Martin'],
            $this->getService(SupplierOrderDocumentContext::class)->build($order, 'en_US', null),
            'en_US',
        );

        $html = $this->documentHtmlOf(fn () => $this->getService(SupplierOrderPdfService::class)->render($order, 'en_US'));

        self::assertStringContainsString('PURCHASE ORDER', $html);
        self::assertStringNotContainsString('Please find attached', $html);
    }

    public function testTheEmailWrittenAfterThePurchaseOrderIsTheEmail(): void
    {
        $this->skipWithoutTheTemplates();
        [$order] = $this->draftOf(1, ['price' => '4.5']);

        $html = $this->documentHtmlOf(fn () => $this->sender()->send($order->getId(), null, [], 'en_US', null));

        self::assertStringContainsString('PURCHASE ORDER', $html);
        self::assertCount(1, $this->delivered);
        self::assertStringContainsString('Please find attached', (string) $this->delivered[0]->getHtmlBody());
        self::assertStringNotContainsString('PURCHASE ORDER', (string) $this->delivered[0]->getHtmlBody());
    }

    /**
     * @return string the HTML the document was made from
     */
    private function documentHtmlOf(callable $rendering): string
    {
        $html = null;
        $capture = static function (PdfEvent $event) use (&$html): void {
            $html = (string) $event->getContent();
        };
        $dispatcher = static::getContainer()->get('event_dispatcher');
        $dispatcher->addListener(TheliaEvents::GENERATE_PDF, $capture, 255);

        try {
            $rendering();
        } finally {
            $dispatcher->removeListener(TheliaEvents::GENERATE_PDF, $capture);
        }

        return $html ?? self::fail('No document was rendered.');
    }

    public function testTheDocumentPrintsAUnitPriceWithTheDecimalsItWasAgreedAt(): void
    {
        $this->skipWithoutTheTemplates();
        [$order] = $this->draftOf(1, ['price' => '80.125']);
        $html = $this->documentHtmlOf(fn () => $this->getService(SupplierOrderPdfService::class)->render($order, 'en_US'));

        self::assertStringContainsString('80.125', $html);
        self::assertStringContainsString('160.25', $html, 'the total of the two units');
    }

    /**
     * @param array<string, mixed> $link
     *
     * @return array{0: SupplierOrder, 1: Supplier}
     */
    private function draftOf(int $lineCount, array $link = []): array
    {
        $supplier = $this->supplier(['name' => 'Textiles Martin']);
        $supplier
            ->setOrderEmail('achats@martin.example')
            ->setAddress1('3 rue du Port')
            ->setZipcode('13002')
            ->setCity('Marseille')
            ->setCountryId(CountryQuery::create()->findOneByIsoalpha2('FR')?->getId())
            ->setPaymentTerms('30 jours fin de mois')
            ->save($this->getPropelConnection());
        $order = $this->service->createDraft($supplier->getId());

        foreach ($this->saleElements($this->factory, $lineCount) as $saleElements) {
            $this->link($supplier, $saleElements, $link);
            $this->service->addLine($order->getId(), $saleElements->getId(), 2.0, 'en_US');
        }

        return [$this->reread($order), $supplier];
    }

    private function reread(SupplierOrder $order): SupplierOrder
    {
        return \Thelia\Model\SupplierOrderQuery::create()->findPk($order->getId()) ?? self::fail('gone');
    }

    private function sender(?\Throwable $failure = null): SupplierOrderSender
    {
        $transport = new class($this->delivered, $failure) implements TransportInterface {
            /** @param list<Email> $delivered */
            public function __construct(private array &$delivered, private readonly ?\Throwable $failure)
            {
            }

            public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
            {
                if (null !== $this->failure) {
                    throw $this->failure;
                }

                if ($message instanceof Email) {
                    $this->delivered[] = $message;
                }

                return null;
            }

            public function __toString(): string
            {
                return 'recording://';
            }
        };

        return new SupplierOrderSender(
            $this->service,
            $this->getService(SupplierOrderPdfService::class),
            $this->getService(SupplierOrderDocumentContext::class),
            new class($this->contexts, $this->getService(TemplateHelperInterface::class), $this->getService(ParserResolver::class), $this->getService(MailerInterface::class), $transport) extends RecordingMailerFactory {
                /** @param list<array<string, mixed>> $contexts */
                public function __construct(private array &$contexts, TemplateHelperInterface $templateHelper, ParserResolver $parserResolver, MailerInterface $mailer, TransportInterface $transport)
                {
                    parent::__construct($templateHelper, $parserResolver, $mailer, $transport);
                }

                public function createEmailMessage(string $messageCode, array $from, array $to, array $messageParameters = [], ?string $locale = null, array $cc = [], array $bcc = [], array $replyTo = []): Email
                {
                    $this->contexts[] = $messageParameters;

                    return parent::createEmailMessage($messageCode, $from, $to, $messageParameters, $locale, $cc, $bcc, $replyTo);
                }
            },
        );
    }

    private function skipWithoutTheTemplates(): void
    {
        $helper = $this->getService(TemplateHelperInterface::class);

        if (!is_file($helper->getActivePdfTemplate()->getAbsolutePath().\DIRECTORY_SEPARATOR.'supplier_order.html.twig')
            || !is_file($helper->getActiveMailTemplate()->getAbsolutePath().\DIRECTORY_SEPARATOR.'supplier_order.html.twig')) {
            self::markTestSkipped('The installed PDF and e-mail templates have no purchase order yet.');
        }
    }
}
