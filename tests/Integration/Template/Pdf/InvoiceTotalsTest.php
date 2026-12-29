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
use PHPUnit\Framework\Attributes\DataProvider;
use Thelia\Core\Template\Parser\ParserResolver;
use Thelia\Core\Template\TemplateHelperInterface;
use Thelia\Model\LangQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderPostageTax;
use Thelia\Model\OrderProductTax;
use Thelia\Model\OrderStatus;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;

/**
 * Every figure of the totals of the invoice adds up from the ones above it, whichever way the
 * prices are shown to the group of the customer, a discount included.
 */
final class InvoiceTotalsTest extends IntegrationTestCase
{
    /**
     * @return iterable<string, array{int}>
     */
    public static function displays(): iterable
    {
        yield 'prices shown with tax' => [1];
        yield 'prices shown without tax' => [0];
    }

    #[DataProvider('displays')]
    public function testADiscountedInvoiceAddsUpAndStatesTheTotalWithoutTaxAfterTheDiscount(int $displayTaxedPrice): void
    {
        $this->skipUnlessTheInvoiceReads('Net total without tax');

        $order = $this->order($displayTaxedPrice, '12');
        $rows = $this->totalsOf($order);

        self::assertSame(['100.00 €', '100.00 €'], $rows['Total without tax'], 'the items, then the items and postage before the discount');
        self::assertSame(['20.00 €'], $rows['Total tax amount']);
        self::assertSame(['120.00 €'], $rows['Taxed total']);
        self::assertSame(['- 12.00 €'], $rows['Discount with tax']);
        self::assertSame(['108.00 €'], $rows['Total']);
        self::assertSame(['18.00 €'], $rows['Of which tax']);
        self::assertSame(['90.00 €'], $rows['Net total without tax']);
    }

    public function testAnInvoiceWithoutDiscountHasNoSecondTotalWithoutTax(): void
    {
        $this->skipUnlessTheInvoiceReads('Net total without tax');

        self::assertArrayNotHasKey('Net total without tax', $this->totalsOf($this->order(0, '0')));
    }

    #[DataProvider('displays')]
    public function testADiscountedCreditNoteStatesTheLinesBeforeTheDiscountAndTheTotalAfter(int $displayTaxedPrice): void
    {
        $file = $this->getService(TemplateHelperInterface::class)->getActivePdfTemplate()->getAbsolutePath()
            .\DIRECTORY_SEPARATOR.'credit-note.html.twig';

        if (!class_exists(CreditNoteCreator::class) || !file_exists($file) || !str_contains((string) file_get_contents($file), 'Net total without tax')) {
            self::markTestSkipped('The installed PDF theme does not state the total without tax after the discount of a credit note yet.');
        }

        $order = $this->order($displayTaxedPrice, '12');
        $creditNote = $this->getService(CreditNoteCreator::class)->fromOrder((int) $order->getId(), 'order_full_refund', [], 'accepted');
        $rows = $this->totalsOf($order, 'credit-note', ['credit_note_id' => $creditNote->getId()]);

        self::assertSame(['100.00 €'], $rows['Total without tax']);
        self::assertSame(['- 10.00 €'], $rows['Discount without tax']);
        self::assertSame(['90.00 €'], $rows['Net total without tax']);
        self::assertSame(['108.00 €'], $rows['Total incl. tax']);
    }

    public function testTheInvoiceStatesTheBaseAndTheTaxOfEachRateAndEachShareOfTheSplitPostage(): void
    {
        $this->skipUnlessTheInvoiceReads('order_tax_breakdown');

        $order = $this->orderWithSplitPostage();

        $html = $this->html($order, 'invoice');

        self::assertMatchesRegularExpression('#20 %</p></td>\s*<td class="align-right"><p>105\.00 €</p></td>\s*<td class="align-right"><p>21\.00 €#', $html);
        self::assertMatchesRegularExpression('#5\.5 %</p></td>\s*<td class="align-right"><p>105\.00 €</p></td>\s*<td class="align-right"><p>5\.78 €#', $html);
        self::assertStringContainsString('Postage tax amount 20 %', $html);
        self::assertStringContainsString('Postage tax amount 5.5 %', $html);
        self::assertStringNotContainsString('12.8 %', $html);
        self::assertStringNotContainsString('Of which fixed taxes', $html);
    }

    public function testTheTaxTableSaysHowMuchOfItsBaseIsATaxOfAFixedAmount(): void
    {
        $this->skipUnlessTheInvoiceReads('order_tax_breakdown');

        $order = $this->order(1, '0');
        $this->taxedLine($order, '100', '20', '21.60');
        $lines = $order->getOrderProducts(null, $this->getPropelConnection());
        (new OrderProductTax())
            ->setOrderProductId($lines->getLast()->getId())
            ->setTitle('Eco-contribution')
            ->setAmount('8')
            ->setPromoAmount('8')
            ->save($this->getPropelConnection());

        $html = $this->html($order, 'invoice');

        self::assertMatchesRegularExpression('#20 %</p></td>\s*<td class="align-right"><p>208\.00 €</p></td>\s*<td class="align-right"><p>41\.60 €#', $html);
        self::assertMatchesRegularExpression('#Of which fixed taxes</p></td>\s*<td class="align-right"><p>8\.00 €#', $html, 'the items are 200.00 without tax');
    }

    public function testTheInvoiceStatesTheTaxRateOfEachLine(): void
    {
        $this->skipUnlessTheInvoiceReads('order_line_tax_rates');

        $html = $this->html($this->orderWithSplitPostage(), 'invoice');

        self::assertMatchesRegularExpression('#20\.00 €<br\s*/?>\s*<span>20 %</span>#', $html);
        self::assertMatchesRegularExpression('#5\.50 €<br\s*/?>\s*<span>5\.5 %</span>#', $html);
    }

    public function testTheCreditNoteNamesTheRatesOfTheOrderForTheSharesOfASplitPostage(): void
    {
        $file = $this->getService(TemplateHelperInterface::class)->getActivePdfTemplate()->getAbsolutePath()
            .\DIRECTORY_SEPARATOR.'credit-note.html.twig';

        if (!class_exists(CreditNoteCreator::class) || !file_exists($file) || !str_contains((string) file_get_contents($file), 'order_tax_breakdown')) {
            self::markTestSkipped('The installed PDF theme works the rates of a credit note out of its rounded amounts.');
        }

        $order = $this->orderWithSplitPostage();
        $creditNote = $this->getService(CreditNoteCreator::class)->fromOrder((int) $order->getId(), 'order_full_refund', [], 'accepted');

        $html = $this->html($order, 'credit-note', ['credit_note_id' => $creditNote->getId()]);

        self::assertStringContainsString('5.5 %', $html);
        self::assertStringNotContainsString('5.6 %', $html);
    }

    private function orderWithSplitPostage(): Order
    {
        $order = $this->order(1, '0');
        $order->setPostage('11.28')->setPostageTax('1.28')->save($this->getPropelConnection());
        $this->taxedLine($order, '100', '5.5', '5.5');

        foreach ([['5', '1', '20'], ['5', '0.28', '5.5']] as [$untaxed, $tax, $rate]) {
            (new OrderPostageTax())
                ->setOrderId($order->getId())
                ->setTitle('VAT '.$rate)
                ->setUntaxedAmount($untaxed)
                ->setAmount($tax)
                ->setTaxRate($rate)
                ->save($this->getPropelConnection());
        }

        return $order;
    }

    private function order(int $displayTaxedPrice, string $discount): Order
    {
        $factory = new FixtureFactory($this->getPropelConnection());
        $order = $factory->order($factory->customer($factory->customerTitle()), ['statusCode' => OrderStatus::CODE_PAID, 'postage' => 0.0, 'postageTax' => 0.0]);
        $english = LangQuery::create()->findOneByLocale('en_US') ?? self::fail('The test database has no English.');
        $order->setLangId($english->getId())->setDiscount($discount)->setCustomerGroupDisplayTaxedPrice($displayTaxedPrice)->save($this->getPropelConnection());
        $this->taxedLine($order, '100', '20', '20');

        return $order;
    }

    private function taxedLine(Order $order, string $price, string $rate, string $tax): void
    {
        $line = (new FixtureFactory($this->getPropelConnection()))->orderProduct($order, ['price' => $price, 'promoPrice' => $price]);
        (new OrderProductTax())
            ->setOrderProductId($line->getId())
            ->setTitle('VAT '.$rate)
            ->setAmount($tax)
            ->setPromoAmount($tax)
            ->setTaxRate($rate)
            ->save($this->getPropelConnection());
    }

    /**
     * @param array<string, mixed>|null $parameters
     *
     * @return array<string, list<string>> the values of the summary rows, by label, in their order
     */
    private function totalsOf(Order $order, string $documentName = 'invoice', ?array $parameters = null): array
    {
        $html = $this->html($order, $documentName, $parameters);

        $document = new \DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8"?>'.$html);
        $rows = [];

        foreach ((new \DOMXPath($document))->query('//table[@class="table-3"]//tr[count(td)=2]') as $row) {
            [$label, $value] = [...$row->getElementsByTagName('td')];
            $rows[trim($label->textContent)][] = trim((string) preg_replace('/\s+/u', ' ', $value->textContent));
        }

        return $rows;
    }

    /**
     * @param array<string, mixed>|null $parameters
     */
    private function html(Order $order, string $documentName, ?array $parameters = null): string
    {
        $pdfTemplate = $this->getService(TemplateHelperInterface::class)->getActivePdfTemplate();
        $parser = $this->getService(ParserResolver::class)->getParser($pdfTemplate->getAbsolutePath(), $documentName);
        $parser->setTemplateDefinition($pdfTemplate, true);

        return $parser->render($documentName, $parameters ?? ['order_id' => $order->getId()]);
    }

    private function skipUnlessTheInvoiceReads(string $marker): void
    {
        $file = $this->getService(TemplateHelperInterface::class)->getActivePdfTemplate()->getAbsolutePath()
            .\DIRECTORY_SEPARATOR.'invoice.html.twig';

        if (!file_exists($file) || !str_contains((string) file_get_contents($file), $marker)) {
            self::markTestSkipped('The installed PDF theme does not state the total without tax after the discount yet.');
        }
    }
}
