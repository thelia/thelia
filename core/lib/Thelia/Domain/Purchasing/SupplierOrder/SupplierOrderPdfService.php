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

namespace Thelia\Domain\Purchasing\SupplierOrder;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\PdfEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Template\Parser\ParserResolver;
use Thelia\Core\Template\TemplateDefinition;
use Thelia\Core\Template\TemplateHelperInterface;
use Thelia\Domain\Purchasing\SupplierOrder\Exception\SupplierOrderDocumentUnavailableException;
use Thelia\Model\SupplierOrder;
use Twig\Loader\FilesystemLoader;

/**
 * Renders the purchase order of a supplier order with the active PDF template, from the command
 * line, a message handler, the API or the back office alike: no request needed.
 */
final readonly class SupplierOrderPdfService
{
    public const string TEMPLATE_NAME = 'supplier_order';

    public function __construct(
        private ParserResolver $parserResolver,
        private TemplateHelperInterface $templateHelper,
        private EventDispatcherInterface $eventDispatcher,
        private SupplierOrderDocumentContext $context,
        #[Autowire(service: 'twig.loader.native_filesystem')]
        private FilesystemLoader $twigLoader,
    ) {
    }

    /**
     * @param string $locale the language of the back office of the sender, never the one of a customer
     *
     * @return string the content of the PDF file
     *
     * @throws SupplierOrderDocumentUnavailableException
     */
    public function render(SupplierOrder $order, string $locale): string
    {
        $pdfTemplate = $this->templateHelper->getActivePdfTemplate();

        if (!is_file($pdfTemplate->getAbsolutePath().\DIRECTORY_SEPARATOR.self::TEMPLATE_NAME.'.html.twig')) {
            throw SupplierOrderDocumentUnavailableException::notRendered();
        }

        $parser = $this->parserResolver->getParser($pdfTemplate->getAbsolutePath(), self::TEMPLATE_NAME);
        $html = $this->withPdfTemplateFirst($pdfTemplate, function () use ($parser, $pdfTemplate, $order, $locale): string {
            // Pushed, then popped: a template rendered after the document in the same process
            // gets back the theme it was rendered with before.
            $parser->pushTemplateDefinition($pdfTemplate, true);

            try {
                return $parser->render(self::TEMPLATE_NAME, $this->context->build($order, $locale));
            } finally {
                $parser->popTemplateDefinition();
            }
        });

        $pdfEvent = new PdfEvent($html);
        $pdfEvent->setTemplateName(self::TEMPLATE_NAME);
        $pdfEvent->setFileName((string) $order->getRef());
        $pdfEvent->setObject($order);

        $this->eventDispatcher->dispatch($pdfEvent, TheliaEvents::GENERATE_PDF);

        if (!$pdfEvent->hasPdf()) {
            throw SupplierOrderDocumentUnavailableException::notRendered();
        }

        return (string) $pdfEvent->getPdf();
    }

    /**
     * The e-mail theme has a supplier_order template too, and template directories pile up in
     * one Twig loader for the whole process, the first one listed winning. An e-mail written
     * earlier in the same process (the payment of the customer order) would lend its template
     * to the document, and the document its own to an e-mail written after it. The PDF theme
     * is put first for this rendering only, then the loader gets back the directories it had.
     *
     * @param callable(): string $rendering
     */
    private function withPdfTemplateFirst(TemplateDefinition $pdfTemplate, callable $rendering): string
    {
        $previousPaths = $this->twigLoader->getPaths();
        $pdfPaths = [$pdfTemplate->getAbsolutePath()];
        foreach ($pdfTemplate->getParentList() ?? [] as $parent) {
            $pdfPaths[] = $parent->getAbsolutePath();
        }

        $this->twigLoader->setPaths(array_values(array_unique([...$pdfPaths, ...$previousPaths])));

        try {
            return $rendering();
        } finally {
            $this->twigLoader->setPaths($previousPaths);
        }
    }
}
