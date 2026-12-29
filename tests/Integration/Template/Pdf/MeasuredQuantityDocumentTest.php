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

use Thelia\Core\Event\PdfEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Template\Parser\ParserResolver;
use Thelia\Core\Template\TemplateHelperInterface;
use Thelia\Domain\Order\Service\PickingSlipPdfService;
use Thelia\Model\LangQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderStatus;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;

/**
 * A quantity sold by measure reads the same on every printed document, the parts of a bundle included:
 * its decimals in the language of the document, and its unit.
 */
final class MeasuredQuantityDocumentTest extends IntegrationTestCase
{
    public function testThePickingSlipWritesAMeasuredQuantityWithItsUnit(): void
    {
        $this->skipUnlessTheTemplateWritesTheDecimalsOfTheParts('preparation');

        $order = $this->orderOfMeasuredGoods();
        $html = '';
        $this->getService('event_dispatcher')->addListener(
            TheliaEvents::GENERATE_PDF,
            static function (PdfEvent $event) use (&$html): void {
                $html = (string) $event->getContent();
            },
            1000,
        );

        $this->getService(PickingSlipPdfService::class)->render([(int) $order->getId()], 'fr_FR');

        $this->assertMeasuresAreWritten($html);
    }

    public function testTheDeliveryNoteWritesTheMeasuredPartsOfABundleWithTheirUnit(): void
    {
        $this->skipUnlessTheTemplateWritesTheDecimalsOfTheParts('delivery');

        $this->assertMeasuresAreWritten($this->renderedHtml('delivery', $this->orderOfMeasuredGoods()));
    }

    public function testTheInvoiceWritesTheMeasuredPartsOfABundleWithTheirUnit(): void
    {
        $this->skipUnlessTheTemplateWritesTheDecimalsOfTheParts('invoice');

        $this->assertMeasuresAreWritten($this->renderedHtml('invoice', $this->orderOfMeasuredGoods()));
    }

    private function assertMeasuresAreWritten(string $html): void
    {
        self::assertStringContainsString('1,25 kg', $html, 'the line sold by weight');
        self::assertStringContainsString('0,75 kg', $html, 'the part of the bundle sold by weight');
    }

    private function orderOfMeasuredGoods(): Order
    {
        $factory = new FixtureFactory($this->getPropelConnection());
        $order = $factory->order($factory->customer($factory->customerTitle()), ['statusCode' => OrderStatus::CODE_PAID]);
        $french = LangQuery::create()->findOneByLocale('fr_FR') ?? $factory->lang(['code' => 'fr', 'locale' => 'fr_FR']);
        $order->setLangId($french->getId())->save($this->getPropelConnection());
        $order->getCustomer()->setLangId($french->getId())->save($this->getPropelConnection());

        $this->measured($factory->orderProduct($order, ['title' => 'Comte', 'quantity' => 1.25]));
        $bundle = $factory->orderProduct($order, ['title' => 'Cheese board', 'lineType' => OrderProduct::LINE_TYPE_BUNDLE]);
        $part = $factory->orderProduct($order, ['title' => 'Cheese of the board', 'lineType' => OrderProduct::LINE_TYPE_BUNDLE_COMPONENT, 'quantity' => 0.75]);
        $part->setParent((int) $bundle->getId());
        $this->measured($part);

        return $order;
    }

    private function measured(OrderProduct $line): void
    {
        $line->setQuantityDecimals(2)->setUnitCode('kg')->save($this->getPropelConnection());
    }

    private function renderedHtml(string $document, Order $order): string
    {
        $pdfTemplate = $this->getService(TemplateHelperInterface::class)->getActivePdfTemplate();
        $parser = $this->getService(ParserResolver::class)->getParser($pdfTemplate->getAbsolutePath(), $document);
        $parser->setTemplateDefinition($pdfTemplate, true);

        return $parser->render($document, ['order_id' => $order->getId()]);
    }

    private function skipUnlessTheTemplateWritesTheDecimalsOfTheParts(string $document): void
    {
        $file = $this->getService(TemplateHelperInterface::class)->getActivePdfTemplate()->getAbsolutePath()
            .\DIRECTORY_SEPARATOR.$document.'.html.twig';

        if (!file_exists($file) || !str_contains((string) file_get_contents($file), 'component.QUANTITY_DECIMALS')) {
            self::markTestSkipped(\sprintf('The installed PDF theme writes the quantities of the parts of %s bare.', $document));
        }
    }
}
