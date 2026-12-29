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

use Thelia\Core\Template\Parser\ParserResolver;
use Thelia\Core\Template\TemplateHelperInterface;
use Thelia\Model\LangQuery;
use Thelia\Model\OrderStatus;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;

/**
 * The invoice of an order paid on account says by when it falls due.
 *
 * The invoice belongs to the PDF template package, released on its own cycle: a package
 * that does not read the due date yet is reported as skipped rather than failed.
 */
final class InvoiceDueDateTest extends IntegrationTestCase
{
    public function testTheInvoiceOfAnOrderPaidOnAccountPrintsItsDueDate(): void
    {
        $this->skipUnlessTheInvoiceReadsTheDueDate();

        $html = $this->renderedInvoice(new \DateTimeImmutable('2027-01-31'));

        self::assertStringContainsString('Date d&#039;échéance', $html);
        self::assertStringContainsString('31/01/2027', $html);
    }

    public function testTheInvoiceOfAnOrderWithoutDueDatePrintsNoDueDate(): void
    {
        $this->skipUnlessTheInvoiceReadsTheDueDate();

        self::assertStringNotContainsString('échéance', $this->renderedInvoice(null));
    }

    private function renderedInvoice(?\DateTimeImmutable $dueDate): string
    {
        $factory = new FixtureFactory($this->getPropelConnection());
        $french = LangQuery::create()->findOneByLocale('fr_FR') ?? $factory->lang(['code' => 'fr', 'locale' => 'fr_FR', 'dateFormat' => 'd/m/Y']);
        $order = $factory->order($factory->customer($factory->customerTitle()), ['statusCode' => OrderStatus::CODE_PAID]);
        $order->setLangId($french->getId())->setInvoiceDate(new \DateTimeImmutable('2026-12-02'))->setDueDate($dueDate)->save($this->getPropelConnection());
        $factory->orderProduct($order);

        $pdfTemplate = $this->getService(TemplateHelperInterface::class)->getActivePdfTemplate();
        $parser = $this->getService(ParserResolver::class)->getParser($pdfTemplate->getAbsolutePath(), 'invoice');
        $parser->setTemplateDefinition($pdfTemplate, true);

        return $parser->render('invoice', ['order_id' => $order->getId()]);
    }

    private function skipUnlessTheInvoiceReadsTheDueDate(): void
    {
        $file = $this->getService(TemplateHelperInterface::class)->getActivePdfTemplate()->getAbsolutePath()
            .\DIRECTORY_SEPARATOR.'invoice.html.twig';

        if (!file_exists($file) || !str_contains((string) file_get_contents($file), 'order.DUE_DATE')) {
            self::markTestSkipped('The installed PDF template does not print the due date of an invoice yet.');
        }
    }
}
