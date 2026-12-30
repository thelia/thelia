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
use CreditNote\Service\CreditNotePdfRenderer;
use Smalot\PdfParser\Parser;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\PdfEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Template\Parser\ParserResolver;
use Thelia\Core\Template\TemplateHelperInterface;
use Thelia\Domain\Order\Enum\OrderHistoryActorType;
use Thelia\Domain\Order\Enum\OrderHistoryEventType;
use Thelia\Domain\Order\Service\PickingSlipPdfService;
use Thelia\Domain\OrderReturn\Service\OrderReturnPdfService;
use Thelia\Model\LangQuery;
use Thelia\Model\ModuleQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderHistory;
use Thelia\Model\OrderReturn;
use Thelia\Model\OrderReturnLine;
use Thelia\Model\OrderReturnStatus;
use Thelia\Model\OrderReturnStatusQuery;
use Thelia\Model\OrderStatus;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;

/**
 * The documents that run over several pages, read back from the PDF itself.
 *
 * The documents belong to the PDF template package, released on its own cycle: a package that
 * does not lay them out this way yet is reported as skipped rather than failed.
 */
final class DocumentPaginationTest extends IntegrationTestCase
{
    private const int CLAUSES = 90;

    /** More lines of a note than a page can hold. */
    private const int LINES_OF_A_PAGE = 75;

    public function testTheInvoiceAndTheDeliveryNotePrintTheWholeOfALongNote(): void
    {
        $this->skipUnlessTheTemplateHas('invoice.html.twig', 'document-note');

        $order = $this->orderWithLines(1);
        $this->noteVisibleToTheCustomer($order, $this->clauses());

        foreach (['invoice', 'delivery'] as $document) {
            $pages = $this->pagesOf($document, $order);
            $text = implode("\n", $pages);

            self::assertStringContainsString('Clause '.self::CLAUSES.' :', $text, $document);
            // Text pushed past the bottom edge stays in the PDF file: what gives it away is the page holding it all.
            foreach ($pages as $page) {
                self::assertLessThan(self::LINES_OF_A_PAGE, substr_count($page, 'Clause '), $document.' prints the note past the bottom of the page');
            }
            self::assertLessThanOrEqual(3, \count($pages), $document.' adds blank pages around the note');
        }
    }

    public function testTheDeliveryNoteRepeatsItsColumnTitlesOnEveryPage(): void
    {
        $this->skipUnlessTheTemplateHas('delivery.html.twig', '<thead>');

        $this->assertColumnTitlesOnEveryPage($this->pagesOf('delivery', $this->orderWithLines(60)), 'Quantity', 'delivery');
    }

    public function testTheCreditNoteRepeatsItsColumnTitlesOnEveryPage(): void
    {
        if (!class_exists(CreditNoteCreator::class) || 1 !== ModuleQuery::create()->findOneByCode('CreditNote')?->getActivate()) {
            self::markTestSkipped('The credit note module is not active in the test database.');
        }

        $this->skipUnlessTheTemplateHas('credit-note.html.twig', '<thead>');

        $order = $this->orderWithLines(60);
        $order->setInvoiceRef('INV-PAGES-'.$order->getId())->setInvoiceDate(new \DateTime())->save($this->getPropelConnection());
        $creditNote = $this->getService(CreditNoteCreator::class)->fromOrder((int) $order->getId(), 'order_full_refund', [], 'accepted');
        $pdf = $this->getService(CreditNotePdfRenderer::class)->renderPdf($creditNote);

        $this->assertColumnTitlesOnEveryPage($this->textPagesOf((string) $pdf), 'Quantity', 'credit-note');
    }

    public function testTheReturnDocumentRepeatsItsColumnTitlesOnEveryPage(): void
    {
        $this->skipUnlessTheTemplateHas('order_return.html.twig', '<thead>');

        $order = $this->orderWithLines(60);
        $return = (new OrderReturn())
            ->setOrder($order)
            ->setCustomer($order->getCustomer())
            ->setOrderReturnStatus(OrderReturnStatusQuery::create()->findOneByCode(OrderReturnStatus::CODE_ACCEPTED));
        $return->save($this->getPropelConnection());
        foreach ($order->getOrderProducts() as $line) {
            (new OrderReturnLine())->setOrderReturn($return)->setOrderProduct($line)->setQuantity(1.0)->setRefundAmount('1.000000')->save($this->getPropelConnection());
        }
        $return->clearOrderReturnLines();

        $pdf = $this->getService(OrderReturnPdfService::class)->render($return);

        $this->assertColumnTitlesOnEveryPage($this->textPagesOf((string) $pdf), 'Refundable amount', 'order_return');
    }

    public function testEveryPageOfAPickingSlipNamesItsOrderAndItsColumns(): void
    {
        $this->skipUnlessTheTemplateHas('preparation.html.twig', 'picking-slip-order');

        $first = $this->orderWithLines(2);
        $long = $this->orderWithLines(60);

        $slip = $this->getService(PickingSlipPdfService::class)->render([(int) $first->getId(), (int) $long->getId()], 'en_US');
        $pages = $this->textPagesOf($slip->content);

        self::assertGreaterThan(2, \count($pages));
        foreach (\array_slice($pages, 1) as $number => $page) {
            self::assertStringContainsString((string) $long->getRef(), $page, 'page '.($number + 2));
            self::assertStringContainsString('Quantity', $page, 'page '.($number + 2));
        }
    }

    /**
     * @param list<string> $pages
     */
    private function assertColumnTitlesOnEveryPage(array $pages, string $title, string $document): void
    {
        self::assertGreaterThan(1, \count($pages), $document.' was meant to run over several pages');
        self::assertStringContainsString('Long document line 60', $pages[\count($pages) - 1].$pages[1]);

        foreach ($pages as $number => $page) {
            if (str_contains($page, 'Long document line')) {
                self::assertStringContainsString($title, $page, $document.', page '.($number + 1));
            }
        }
    }

    private function clauses(): string
    {
        return implode("\n", array_map(
            static fn (int $number): string => 'Clause '.$number.' : the buyer has read the terms of installation and delivery.',
            range(1, self::CLAUSES),
        ));
    }

    private function orderWithLines(int $count): Order
    {
        $factory = new FixtureFactory($this->getPropelConnection());
        $order = $factory->order(null, ['statusCode' => OrderStatus::CODE_PAID]);
        $english = LangQuery::create()->findOneByLocale('en_US') ?? throw new \RuntimeException('Language missing: run bin/test-prepare.');
        $order->setLangId($english->getId())->save($this->getPropelConnection());
        $order->getCustomer()->setLangId($english->getId())->save($this->getPropelConnection());

        for ($line = 1; $line <= $count; ++$line) {
            $factory->orderProduct($order, ['title' => 'Long document line '.$line]);
        }

        return $order;
    }

    private function noteVisibleToTheCustomer(Order $order, string $comment): void
    {
        (new OrderHistory())
            ->setOrderId($order->getId())
            ->setEventType(OrderHistoryEventType::NOTE->value)
            ->setActorType(OrderHistoryActorType::ADMIN->value)
            ->setComment($comment)
            ->setVisibleToCustomer(1)
            ->save($this->getPropelConnection());
    }

    /**
     * @return list<string> the text of each page
     */
    private function pagesOf(string $document, Order $order): array
    {
        $pdfTemplate = $this->getService(TemplateHelperInterface::class)->getActivePdfTemplate();
        $parser = $this->getService(ParserResolver::class)->getParser($pdfTemplate->getAbsolutePath(), $document);
        $parser->setTemplateDefinition($pdfTemplate, true);

        $event = new PdfEvent($parser->render($document, ['order_id' => $order->getId()]));
        $event->setTemplateName($document);
        $this->getService(EventDispatcherInterface::class)->dispatch($event, TheliaEvents::GENERATE_PDF);

        return $this->textPagesOf((string) $event->getPdf());
    }

    /**
     * @return list<string> the text of each page
     */
    private function textPagesOf(string $pdf): array
    {
        return array_values(array_map(
            static fn ($page): string => $page->getText(),
            (new Parser())->parseContent($pdf)->getPages(),
        ));
    }

    private function skipUnlessTheTemplateHas(string $file, string $marker): void
    {
        $path = $this->getService(TemplateHelperInterface::class)->getActivePdfTemplate()->getAbsolutePath()
            .\DIRECTORY_SEPARATOR.$file;

        if (!file_exists($path) || !str_contains((string) file_get_contents($path), $marker)) {
            self::markTestSkipped(\sprintf('The installed PDF template has no "%s" in %s.', $marker, $file));
        }
    }
}
