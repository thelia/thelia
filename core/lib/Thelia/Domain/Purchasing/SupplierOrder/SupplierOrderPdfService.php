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

use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\PdfEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Template\Parser\ParserResolver;
use Thelia\Core\Template\TemplateHelperInterface;
use Thelia\Domain\Purchasing\SupplierOrder\Exception\SupplierOrderDocumentUnavailableException;
use Thelia\Model\SupplierOrder;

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
        $parser->setTemplateDefinition($pdfTemplate, true);
        $html = $parser->render(self::TEMPLATE_NAME, $this->context->build($order, $locale));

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
}
