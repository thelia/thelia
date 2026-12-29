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

use Thelia\Core\Event\Hook\HookRenderEvent;
use Thelia\Core\Event\PdfEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Template\TemplateDefinition;
use Thelia\Core\Template\TemplateHelperInterface;
use Thelia\Domain\Order\Service\PickingSlipPdfService;
use Thelia\Model\Order;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderShipment;
use Thelia\Model\OrderShipmentItem;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;

/**
 * The `preparation` document of the installed PDF theme, rendered for real through the picking slip service:
 * one page per order, the physical lines only, in the order of their references, and no price anywhere.
 *
 * The document belongs to the PDF theme, released on its own cycle: an installed theme that has no
 * `preparation` template yet is reported as skipped rather than failed.
 */
final class PickingSlipTemplateTest extends IntegrationTestCase
{
    private const string MARKER = 'preparation.product-location';

    private const string PRICE = '7771.55';

    public function testAMixedOrderListsItsPhysicalLinesInReferenceOrderWithoutPrice(): void
    {
        $this->skipUnlessTheThemeHasThePickingSlip();

        $factory = $this->factory();
        $order = $factory->order();
        $factory->orderProduct($order, ['productRef' => 'ZZ-LAST', 'title' => 'Last physical', 'quantity' => 2.5, 'price' => self::PRICE, 'promoPrice' => self::PRICE]);
        $factory->orderProduct($order, ['productRef' => 'AA-FIRST', 'title' => 'First physical', 'price' => self::PRICE, 'promoPrice' => self::PRICE]);
        $factory->orderProduct($order, ['productRef' => 'MM-DIGITAL', 'title' => 'Digital book', 'virtual' => 1, 'price' => self::PRICE, 'promoPrice' => self::PRICE]);
        $factory->orderProduct($order, ['productRef' => 'GIFT-WRAP', 'title' => 'Gift wrapping', 'lineType' => OrderProduct::LINE_TYPE_SERVICE, 'price' => self::PRICE, 'promoPrice' => self::PRICE]);

        [$html, $pdf] = $this->render([$order]);

        self::assertStringContainsString('PICKING SLIP', $html);
        self::assertStringContainsString($order->getRef(), $html);
        self::assertStringContainsString($order->getCustomer()->getLastname(), $html);
        self::assertStringContainsString('data:image/svg+xml;base64,', $html);
        self::assertStringContainsString('First physical', $html);
        self::assertStringContainsString('2.5', $html);
        self::assertLessThan(strpos($html, 'Last physical'), strpos($html, 'First physical'), 'Lines are sorted by reference.');
        self::assertStringNotContainsString('Digital book', $html);
        self::assertStringNotContainsString('Gift wrapping', $html);
        self::assertStringNotContainsString('7771', $html, 'A picking slip carries no price.');
        self::assertStringNotContainsString('Nothing to pick', $html);
        self::assertStringNotContainsString('Location', $html, 'No module wrote a location: no column.');
        self::assertSame(1, $this->pageCount($pdf));
    }

    public function testAnExplicitLocaleWinsOverTheLanguageOfTheShop(): void
    {
        $this->skipUnlessTheThemeHasThePickingSlip('picking_slip_locale');

        $factory = $this->factory();
        $order = $factory->order();
        $factory->orderProduct($order, ['title' => 'Widget']);

        [$html] = $this->render([$order], 'fr_FR');

        self::assertStringContainsString('BON DE PRÉPARATION', $html);
        self::assertStringNotContainsString('PICKING SLIP', $html);
    }

    public function testAnOrderOfVirtualProductsSaysThereIsNothingToPick(): void
    {
        $this->skipUnlessTheThemeHasThePickingSlip();

        $factory = $this->factory();
        $order = $factory->order();
        $factory->orderProduct($order, ['title' => 'Digital book', 'virtual' => 1]);

        [$html, $pdf] = $this->render([$order]);

        self::assertStringContainsString('Nothing to pick: this order only holds virtual products.', $html);
        self::assertStringNotContainsString('Digital book', $html);
        self::assertSame(1, $this->pageCount($pdf));
    }

    public function testABatchOfThreeOrdersGivesOnePagePerOrder(): void
    {
        $this->skipUnlessTheThemeHasThePickingSlip();

        $factory = $this->factory();
        $orders = [];
        foreach (['ONE', 'TWO', 'THREE'] as $name) {
            $order = $factory->order();
            $factory->orderProduct($order, ['title' => 'Widget '.$name, 'price' => self::PRICE, 'promoPrice' => self::PRICE]);
            $orders[] = $order;
        }

        [$html, $pdf] = $this->render($orders);

        self::assertSame(3, $this->pageCount($pdf));
        foreach ($orders as $order) {
            self::assertStringContainsString($order->getRef(), $html);
        }
        self::assertSame(2, substr_count($html, 'page-break-before: always;'));
        self::assertStringNotContainsString('7771', $html);
    }

    public function testTheComponentsOfABundleArePickedUnderItsHeader(): void
    {
        $this->skipUnlessTheThemeHasThePickingSlip();

        $factory = $this->factory();
        $order = $factory->order();
        $bundle = $factory->orderProduct($order, ['productRef' => 'BUNDLE', 'title' => 'Starter pack', 'lineType' => OrderProduct::LINE_TYPE_BUNDLE, 'quantity' => 2.0]);
        $component = $factory->orderProduct($order, ['productRef' => 'PART', 'title' => 'Pack part', 'lineType' => OrderProduct::LINE_TYPE_BUNDLE_COMPONENT, 'quantity' => 4.0]);
        $component->setParent((int) $bundle->getId())->save($this->getPropelConnection());

        [$html] = $this->render([$order]);

        self::assertStringContainsString('Starter pack', $html);
        self::assertLessThan(strpos($html, 'Pack part'), strpos($html, 'Starter pack'));
        self::assertStringNotContainsString('Nothing to pick', $html);
    }

    public function testAPartiallyShippedOrderAsksOnlyForWhatIsLeft(): void
    {
        $this->skipUnlessTheThemeHasThePickingSlip('shipped_quantities');

        $factory = $this->factory();
        $order = $factory->order();
        $partly = $factory->orderProduct($order, ['title' => 'Partly gone', 'quantity' => 7.0]);
        $gone = $factory->orderProduct($order, ['title' => 'Gone entirely', 'quantity' => 4.0]);
        $factory->orderProduct($order, ['title' => 'Still here', 'quantity' => 1.0]);
        $drafted = $factory->orderProduct($order, ['title' => 'Only drafted', 'quantity' => 6.0]);
        $bundle = $factory->orderProduct($order, ['title' => 'Shipped pack', 'lineType' => OrderProduct::LINE_TYPE_BUNDLE]);
        $component = $factory->orderProduct($order, ['title' => 'Shipped pack part', 'lineType' => OrderProduct::LINE_TYPE_BUNDLE_COMPONENT, 'quantity' => 2.0]);
        $component->setParent((int) $bundle->getId())->save($this->getPropelConnection());
        $this->shipment($order, OrderShipment::STATUS_SHIPPED, [[$partly, 3.0], [$gone, 4.0], [$component, 2.0]]);
        $this->shipment($order, OrderShipment::STATUS_DRAFT, [[$drafted, 6.0]]);

        [$html] = $this->render([$order]);

        self::assertSame(['Partly gone' => '4', 'Still here' => '1', 'Only drafted' => '6'], array_intersect_key($this->quantities($html), ['Partly gone' => 0, 'Still here' => 0, 'Only drafted' => 0]));
        self::assertStringNotContainsString('Gone entirely', $html);
        self::assertStringNotContainsString('Shipped pack', $html);
        self::assertStringContainsString('Part of this order has already been shipped', $html);
    }

    public function testAnOrderThatLeftEntirelySaysThereIsNothingLeftToPick(): void
    {
        $this->skipUnlessTheThemeHasThePickingSlip('shipped_quantities');

        $factory = $this->factory();
        $order = $factory->order();
        $line = $factory->orderProduct($order, ['title' => 'Gone entirely', 'quantity' => 4.0]);
        $this->shipment($order, OrderShipment::STATUS_SHIPPED, [[$line, 4.0]]);

        [$html] = $this->render([$order]);

        self::assertStringContainsString('Everything of this order has already been shipped', $html);
        self::assertStringNotContainsString('Gone entirely', $html);
    }

    /**
     * @param list<array{OrderProduct, float}> $lines
     */
    private function shipment(Order $order, string $status, array $lines): void
    {
        $shipment = (new OrderShipment())->setOrderId((int) $order->getId())->setRef('SLIP-'.$order->getId().'-'.$status)->setStatus($status);
        $shipment->save($this->getPropelConnection());

        foreach ($lines as [$line, $quantity]) {
            (new OrderShipmentItem())
                ->setOrderShipmentId((int) $shipment->getId())
                ->setOrderProductId((int) $line->getId())
                ->setQuantity($quantity)
                ->save($this->getPropelConnection());
        }
    }

    /**
     * @return array<string, string> the quantity asked for each title of the slip
     */
    private function quantities(string $html): array
    {
        $document = new \DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8"?>'.$html);
        $xpath = new \DOMXPath($document);
        $quantities = [];

        foreach ($xpath->query('//tbody/tr[td/p[contains(@class, "product-title")]]') ?: [] as $row) {
            $cells = $row->getElementsByTagName('td');
            $quantities[trim((string) $xpath->query('.//p[contains(@class, "product-title")]', $row)->item(0)?->textContent)] = trim((string) $cells->item($cells->length - 1)?->textContent);
        }

        return $quantities;
    }

    private function factory(): FixtureFactory
    {
        return new FixtureFactory($this->getPropelConnection());
    }

    /**
     * A module writes the storage location of each line on `preparation.product-location`: the column
     * shows it, and the picker walks the locations in order, a line without one coming last by reference.
     */
    public function testTheLinesAModuleLocatesShowTheirLocationAndArePickedInItsOrder(): void
    {
        $this->skipUnlessTheThemeHasThePickingSlip("locations['line_' ~ first.ID]");

        $factory = $this->factory();
        $order = $factory->order();
        $first = $factory->orderProduct($order, ['productRef' => 'AA-FIRST', 'title' => 'Shelf B item']);
        $last = $factory->orderProduct($order, ['productRef' => 'ZZ-LAST', 'title' => 'Shelf A item']);
        $factory->orderProduct($order, ['productRef' => 'MM-MIDDLE', 'title' => 'Unlocated item']);
        $locations = [(int) $first->getId() => 'B-02', (int) $last->getId() => 'A-01'];

        $listener = static function (HookRenderEvent $event) use ($locations): void {
            $event->add($locations[(int) $event->getArgument('order_product')] ?? '');
        };
        $dispatcher = $this->getService('event_dispatcher');
        $dispatcher->addListener('hook.'.TemplateDefinition::PDF.'.preparation.product-location', $listener);

        try {
            [$html] = $this->render([$order]);
        } finally {
            $dispatcher->removeListener('hook.'.TemplateDefinition::PDF.'.preparation.product-location', $listener);
        }

        self::assertStringContainsString('Location', $html, 'A module wrote a location: the column is there.');
        self::assertStringContainsString('A-01', $html);
        self::assertStringContainsString('B-02', $html);
        self::assertLessThan(strpos($html, 'Shelf B item'), strpos($html, 'Shelf A item'), 'A-01 before B-02, whatever the references.');
        self::assertLessThan(strpos($html, 'Unlocated item'), strpos($html, 'Shelf B item'), 'A line without a location comes after the located ones.');
    }

    /**
     * An order reference Code 128 cannot encode has no barcode, its reference printed in clear, and the other
     * orders of the batch keep theirs: the batch is printed.
     */
    public function testAReferenceWithAnAccentIsPrintedWithoutBarcodeAndTheBatchGoesOn(): void
    {
        $this->skipUnlessTheThemeHasThePickingSlip('set barcode = barcode_code128');

        $factory = $this->factory();
        $accented = $factory->order();
        $accented->setRef('CMD-ÉTÉ-'.random_int(1000, 9999))->save();
        $plain = $factory->order();
        foreach ([$accented, $plain] as $order) {
            $factory->orderProduct($order, ['title' => 'Widget']);
        }

        [$html, $pdf] = $this->render([$accented, $plain]);

        self::assertSame(2, $this->pageCount($pdf));
        self::assertStringContainsString($accented->getRef(), $html);
        self::assertStringNotContainsString('alt="'.$accented->getRef().'"', $html, 'no barcode image for the accented reference');
        self::assertStringContainsString('alt="'.$plain->getRef().'"', $html, 'the other order keeps its barcode');
    }

    /**
     * @param list<Order> $orders
     *
     * @return array{string, string} the HTML handed to the PDF engine, and the PDF
     */
    private function render(array $orders, ?string $locale = null): array
    {
        $html = '';
        $this->getService('event_dispatcher')->addListener(
            TheliaEvents::GENERATE_PDF,
            static function (PdfEvent $event) use (&$html): void {
                $html = (string) $event->getContent();
            },
            1000,
        );

        $slip = $this->getService(PickingSlipPdfService::class)->render(array_map(static fn (Order $order): int => (int) $order->getId(), $orders), $locale);

        return [$html, $slip->content];
    }

    private function pageCount(string $pdf): int
    {
        return (int) preg_match_all('#/Type\s*/Page\b(?!s)#', $pdf);
    }

    private function skipUnlessTheThemeHasThePickingSlip(string $marker = self::MARKER): void
    {
        $themeRoot = $this->getService(TemplateHelperInterface::class)->getActivePdfTemplate()->getAbsolutePath();
        $path = $themeRoot.\DIRECTORY_SEPARATOR.'preparation.html.twig';

        if (!file_exists($path) || !str_contains((string) file_get_contents($path), $marker)) {
            self::markTestSkipped(\sprintf('The installed PDF theme has no "%s" in preparation.html.twig.', $marker));
        }
    }
}
