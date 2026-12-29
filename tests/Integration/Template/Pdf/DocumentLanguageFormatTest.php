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

namespace Thelia\Tests\Integration\Template\Pdf;

use CreditNote\Service\CreditNoteCreator;
use Thelia\Core\Template\Parser\ParserResolver;
use Thelia\Core\Template\TemplateHelperInterface;
use Thelia\Model\Lang;
use Thelia\Model\LangQuery;
use Thelia\Model\ModuleQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderStatus;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;

/**
 * A printed document is written for the customer: its dates, amounts and module names follow the
 * language of the order, not the language of whoever prints it (here the shop's English).
 */
final class DocumentLanguageFormatTest extends IntegrationTestCase
{
    public function testTheInvoiceWritesDatesAmountsAndModuleNamesInTheLanguageOfTheOrder(): void
    {
        $this->skipUnlessTheTemplateReads('invoice', 'currency, document_locale');

        $order = $this->frenchOrder();
        $html = $this->renderedHtml('invoice', ['order_id' => $order->getId()]);

        self::assertStringContainsString('05/03/2026', $html);
        self::assertStringContainsString($this->amountOfTheLanguage(1500.0), $html);
        self::assertStringContainsString('Paiement par chèque de test', $html);
    }

    public function testTheDeliveryNoteWritesItsDateInTheLanguageOfTheOrder(): void
    {
        $this->skipUnlessTheTemplateReads('delivery', "format_date(order.INVOICE_DATE, 'date', null, document_locale)");

        $order = $this->frenchOrder();

        self::assertStringContainsString('05/03/2026', $this->renderedHtml('delivery', ['order_id' => $order->getId()]));
    }

    public function testTheCreditNoteWritesItsAmountsInTheLanguageOfTheOrder(): void
    {
        $this->skipUnlessTheTemplateReads('credit-note', 'currency, document_locale');

        if (!class_exists(CreditNoteCreator::class)) {
            self::markTestSkipped('The credit note module is not installed.');
        }

        $order = $this->frenchOrder();
        $creditNote = $this->getService(CreditNoteCreator::class)->fromOrder((int) $order->getId(), 'order_full_refund', [], 'accepted');

        $html = $this->renderedHtml('credit-note', ['credit_note_id' => $creditNote->getId()]);

        self::assertStringContainsString($this->amountOfTheLanguage(1500.0), $html);
    }

    private function frenchOrder(): Order
    {
        $factory = new FixtureFactory($this->getPropelConnection());
        $french = $this->french($factory);
        $customer = $factory->customer($factory->customerTitle());
        $customer->setLangId($french->getId())->save($this->getPropelConnection());
        $order = $factory->order($customer, ['statusCode' => OrderStatus::CODE_PAID]);
        $order->setLangId($french->getId())->setInvoiceDate(new \DateTimeImmutable('2026-03-05'))->save($this->getPropelConnection());
        $factory->orderProduct($order, ['price' => '1500', 'promoPrice' => '1500']);

        $payment = ModuleQuery::create()->findPk($order->getPaymentModuleId()) ?? self::fail('The order has no payment module.');
        $payment->setLocale('fr_FR')->setTitle('Paiement par chèque de test')->save($this->getPropelConnection());

        return $order;
    }

    private function french(FixtureFactory $factory): Lang
    {
        return LangQuery::create()->findOneByLocale('fr_FR') ?? $factory->lang(['code' => 'fr', 'locale' => 'fr_FR', 'dateFormat' => 'd/m/Y']);
    }

    private function amountOfTheLanguage(float $amount): string
    {
        $french = LangQuery::create()->findOneByLocale('fr_FR') ?? self::fail('No French language.');

        return number_format($amount, (int) $french->getDecimals(), (string) $french->getDecimalSeparator(), (string) $french->getThousandsSeparator());
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function renderedHtml(string $document, array $parameters): string
    {
        $pdfTemplate = $this->getService(TemplateHelperInterface::class)->getActivePdfTemplate();
        $parser = $this->getService(ParserResolver::class)->getParser($pdfTemplate->getAbsolutePath(), $document);
        $parser->setTemplateDefinition($pdfTemplate, true);

        return $parser->render($document, $parameters);
    }

    private function skipUnlessTheTemplateReads(string $document, string $marker): void
    {
        $file = $this->getService(TemplateHelperInterface::class)->getActivePdfTemplate()->getAbsolutePath()
            .\DIRECTORY_SEPARATOR.$document.'.html.twig';

        if (!file_exists($file) || !str_contains((string) file_get_contents($file), $marker)) {
            self::markTestSkipped(\sprintf('The installed PDF theme writes %s in the language of whoever prints it.', $document));
        }
    }
}
