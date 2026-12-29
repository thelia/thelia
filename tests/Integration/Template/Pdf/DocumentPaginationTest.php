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

use Smalot\PdfParser\Parser;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\PdfEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Template\Parser\ParserResolver;
use Thelia\Core\Template\TemplateHelperInterface;
use Thelia\Domain\Order\Enum\OrderHistoryActorType;
use Thelia\Domain\Order\Enum\OrderHistoryEventType;
use Thelia\Model\Order;
use Thelia\Model\OrderHistory;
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

        return array_values(array_map(
            static fn ($page): string => $page->getText(),
            (new Parser())->parseContent((string) $event->getPdf())->getPages(),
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
