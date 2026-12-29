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

use CreditNote\CreditNote as CreditNoteModule;
use CreditNote\Model\CreditNote;
use CreditNote\Model\CreditNoteDetail;
use CreditNote\Model\CreditNoteStatusQuery;
use CreditNote\Service\CreditNoteCreator;
use CreditNote\Service\CreditNoteOrderRules;
use PHPUnit\Framework\Attributes\DataProvider;
use Thelia\Core\Template\Parser\ParserResolver;
use Thelia\Core\Template\TemplateHelperInterface;
use Thelia\Domain\Accounting\AccountingChart;
use Thelia\Domain\Accounting\AccountingEntry;
use Thelia\Domain\Accounting\AccountingPiece;
use Thelia\Domain\Accounting\SalesJournal;
use Thelia\Domain\DataTransfer\Export\ExportReport;
use Thelia\Model\ConfigQuery;
use Thelia\Model\CurrencyQuery;
use Thelia\Model\LangQuery;
use Thelia\Model\ModuleQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderPostageTax;
use Thelia\Model\OrderProductTax;
use Thelia\Model\OrderStatus;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;

/**
 * The invoice and the credit note add up from their lines to their total, rate by rate, under both
 * rounding modes; the credit note of a whole order says what its invoice said, and the sales journal
 * books what both of them print.
 */
final class InvoiceAndCreditNoteAmountsTest extends IntegrationTestCase
{
    private const VAT_20 = ['price' => '100', 'taxes' => [['20', '20']]];
    private const VAT_5_5 = ['price' => '100', 'taxes' => [['5.5', '5.5']]];
    private const SPLIT_POSTAGE = [['5', '1', '20'], ['5', '0.28', '5.5']];

    protected function setUp(): void
    {
        parent::setUp();

        $file = $this->getService(TemplateHelperInterface::class)->getActivePdfTemplate()->getAbsolutePath()
            .\DIRECTORY_SEPARATOR.'credit-note.html.twig';

        if (!class_exists(CreditNoteCreator::class) || 1 !== ModuleQuery::create()->findOneByCode(CreditNoteModule::getModuleCode())?->getActivate()) {
            self::markTestSkipped('The CreditNote module is not active in the test database.');
        }

        if (!file_exists($file) || !str_contains((string) file_get_contents($file), 'credit_note_amounts')) {
            self::markTestSkipped('The installed PDF theme does not read the amounts of a credit note from the core.');
        }
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        ConfigQuery::resetCache();
    }

    /**
     * @return iterable<string, array{int, array<string, mixed>}>
     */
    public static function orders(): iterable
    {
        $orders = [
            'one rate' => ['lines' => [self::VAT_20]],
            'one rate, discount' => ['lines' => [self::VAT_20], 'discount' => '12'],
            'two rates' => ['lines' => [self::VAT_20, self::VAT_5_5]],
            'two rates, split postage' => ['lines' => [self::VAT_20, self::VAT_5_5], 'postage' => self::SPLIT_POSTAGE],
            'two rates, split postage, discount' => ['lines' => [self::VAT_20, self::VAT_5_5], 'postage' => self::SPLIT_POSTAGE, 'discount' => '23.55'],
            'tax exempt' => ['lines' => [['price' => '100', 'taxes' => []]], 'postage' => [['10', '0', null]], 'discount' => '7.77'],
            'foreign currency' => ['lines' => [self::VAT_20, self::VAT_5_5], 'postage' => self::SPLIT_POSTAGE, 'discount' => '10', 'foreign' => true],
            'fixed tax inside the base' => ['lines' => [['price' => '100', 'taxes' => [['20', '21.6'], [null, '8']]]]],
            'fixed tax inside the base, discount' => ['lines' => [['price' => '100', 'taxes' => [['20', '21.6'], [null, '8']]], self::VAT_5_5], 'discount' => '20'],
            'fixed tax outside the base' => ['lines' => [['price' => '100', 'taxes' => [['20', '20'], [null, '8']]]]],
            'sold by measure' => ['lines' => [['price' => '14.82', 'taxes' => [['20', '2.964']], 'quantity' => 1.25], ['price' => '14.82', 'taxes' => [['20', '2.964']], 'quantity' => 1.25]]],
            'sold by measure, untaxed' => ['lines' => [['price' => '14.82', 'taxes' => [], 'quantity' => 1.25], ['price' => '14.82', 'taxes' => [], 'quantity' => 1.25]]],
            'prices below the cent' => ['lines' => [['price' => '8.325', 'taxes' => [['20', '1.665']], 'quantity' => 3], ['price' => '0.123456', 'taxes' => [['5.5', '0.00679']], 'quantity' => 250]], 'discount' => '3.33'],
            'order of 3.4, rates not kept' => ['lines' => [['price' => '100', 'taxes' => [[null, '20']]], ['price' => '100', 'taxes' => [[null, '5.5']]]], 'postage' => [['10', '2', null]], 'discount' => '10'],
            'order placed before 2.4' => ['lines' => [self::VAT_20], 'discount' => '12', 'legacy' => true],
        ];

        foreach (['units rounded' => 1, 'lines rounded' => 2] as $label => $mode) {
            foreach ($orders as $name => $order) {
                yield $name.', '.$label => [$mode, $order];
            }
        }
    }

    /**
     * @param array<string, mixed> $described
     */
    #[DataProvider('orders')]
    public function testTheCreditNoteOfAWholeOrderSaysWhatItsInvoiceSays(int $roundingMode, array $described): void
    {
        $order = $this->order($roundingMode, $described);
        $creditNote = $this->getService(CreditNoteCreator::class)->fromOrder((int) $order->getId(), 'order_full_refund', [], 'accepted');

        $invoice = $this->invoiceOf($order);
        $credit = $this->creditNoteOf($creditNote);

        $this->assertInvoiceAddsUp($invoice);
        $this->assertCreditNoteAddsUp($credit);
        self::assertSame(
            [$invoice['rates'], $invoice['fixed'], $invoice['net'], $invoice['tax'], $invoice['total']],
            [$credit['rates'], $credit['fixed'], $credit['net'], $credit['tax'], $credit['total']],
        );
        self::assertSame($invoice['rates'], $this->bookedFor((string) $order->getInvoiceRef()));
        self::assertSame($credit['rates'], $this->bookedFor((string) $creditNote->getInvoiceRef()));
    }

    public function testTheTwoRatesOfADiscountedOrderAreGivenBackLessTheDiscount(): void
    {
        $order = $this->order(1, ['lines' => [self::VAT_20, self::VAT_5_5], 'postage' => self::SPLIT_POSTAGE, 'discount' => '23.55']);
        $creditNote = $this->getService(CreditNoteCreator::class)->fromOrder((int) $order->getId(), 'order_full_refund', [], 'accepted');

        self::assertSame(['20' => [9455, 1891], '5.5' => [9456, 521]], $this->creditNoteOf($creditNote)['rates']);
    }

    public function testALineWithAFixedTaxIsGivenBackAtTheRateItWasTaxedAt(): void
    {
        $order = $this->order(1, ['lines' => [['price' => '100', 'taxes' => [['20', '21.6'], [null, '8']]]]]);
        $creditNote = $this->getService(CreditNoteCreator::class)->fromOrder((int) $order->getId(), 'order_full_refund', [], 'accepted');
        $credit = $this->creditNoteOf($creditNote);

        self::assertSame(['20 %'], array_column($credit['lines'], 'rate'));
        self::assertSame(['20' => [10800, 2160]], $credit['rates']);
        self::assertSame(800, $credit['fixed']);
        self::assertSame(2960, $credit['tax']);
    }

    #[DataProvider('roundingModes')]
    public function testTwoHalvesOfALineSoldByMeasurePrintWhatEachOfThemGivesBack(int $roundingMode): void
    {
        $order = $this->order($roundingMode, ['lines' => [['price' => '14.82', 'taxes' => [], 'quantity' => 2.5]]]);
        $line = (int) $order->getOrderProducts()->getFirst()->getId();

        foreach ([1853, 1852] as $half) {
            $creditNote = $this->getService(CreditNoteCreator::class)->fromOrder((int) $order->getId(), 'back_product', [$line => 1.25], 'accepted');
            $credit = $this->creditNoteOf($creditNote);

            $this->assertCreditNoteAddsUp($credit);
            self::assertSame($half, (int) round((float) $creditNote->getTotalPriceWithTax() * 100));
            self::assertSame([$half], array_column($credit['lines'], 'total'));
            self::assertSame([$half, $half], [$credit['net'], $credit['total']]);
            self::assertSame(['0' => [$half, 0]], $credit['rates']);
            self::assertSame($credit['rates'], $this->bookedFor((string) $creditNote->getInvoiceRef()));
        }
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function roundingModes(): iterable
    {
        yield 'units rounded' => [1];
        yield 'lines rounded' => [2];
    }

    #[DataProvider('roundingModes')]
    public function testAPartialCreditNoteOfADiscountedOrderAddsUp(int $roundingMode): void
    {
        $order = $this->order($roundingMode, ['lines' => [self::VAT_20 + ['quantity' => 3], self::VAT_5_5], 'postage' => self::SPLIT_POSTAGE, 'discount' => '23.55']);
        $lines = iterator_to_array($order->getOrderProducts(), false);

        foreach ([[$lines[0]->getId() => 1.0], [$lines[0]->getId() => 1.0, $lines[1]->getId() => 1.0], [$lines[0]->getId() => 1.0]] as $quantities) {
            $creditNote = $this->getService(CreditNoteCreator::class)->fromOrder((int) $order->getId(), 'back_product', $quantities, 'accepted');
            $credit = $this->creditNoteOf($creditNote);

            $this->assertCreditNoteAddsUp($credit);
            self::assertSame($credit['rates'], $this->bookedFor((string) $creditNote->getInvoiceRef()));
        }
    }

    /**
     * @return iterable<string, array{int, string, string, array<string, array{int, int}>}>
     */
    public static function keptFees(): iterable
    {
        foreach (self::roundingModes() as $label => [$mode]) {
            yield 'taxed as the goods, '.$label => [$mode, '-10', '-12', ['20' => [8000, 1600]]];
            yield 'untaxed, '.$label => [$mode, '-10', '-10', ['20' => [9000, 1800], '0' => [-1000, 0]]];
        }
    }

    /**
     * @param array<string, array{int, int}> $rates
     */
    #[DataProvider('keptFees')]
    public function testAFeeKeptOnADiscountedOrderDoesNotMoveTheTaxOfTheGoods(int $roundingMode, string $price, string $priceWithTax, array $rates): void
    {
        $order = $this->order($roundingMode, ['lines' => [self::VAT_20], 'discount' => '12']);
        $creditNote = $this->getService(CreditNoteCreator::class)->fromOrder((int) $order->getId(), 'order_full_refund', [], 'proposed');
        $creditNote->addCreditNoteDetail((new CreditNoteDetail())->setTitle('Return fee')->setType('fees')->setQuantity(1)->setPrice($price)->setPriceWithTax($priceWithTax));
        $this->getService(CreditNoteOrderRules::class)->setTotals($creditNote);
        $creditNote->setCreditNoteStatus(CreditNoteStatusQuery::create()->findOneByCode('accepted'))->save();

        $credit = $this->creditNoteOf($creditNote);

        $this->assertCreditNoteAddsUp($credit);
        self::assertSame($rates, $credit['rates']);
        self::assertSame($rates, $this->bookedFor((string) $creditNote->getInvoiceRef()));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, array<string, mixed>, array<string, array{int, int}>}>
     */
    public static function creditNotesIssuedBefore511(): iterable
    {
        yield 'one rate' => [
            ['lines' => [self::VAT_20], 'discount' => '12'],
            '88',
            ['lines' => [['rate' => '20 %', 'total' => 12000]], 'gross' => 10000, 'discountWithoutTax' => 1200, 'discountWithTax' => 1200, 'net' => 8800, 'tax' => 2000, 'total' => 10800, 'rates' => ['20' => [10000, 2000]], 'fixed' => 0],
            ['20' => [9000, 1800]],
        ];
        yield 'two rates, split postage' => [
            ['lines' => [self::VAT_20, self::VAT_5_5], 'postage' => self::SPLIT_POSTAGE, 'discount' => '23.55'],
            '186.45',
            ['lines' => [['rate' => '20 %', 'total' => 12000], ['rate' => '5.5 %', 'total' => 10550], ['rate' => '20 %', 'total' => 600], ['rate' => '5.5 %', 'total' => 528]], 'gross' => 21000, 'discountWithoutTax' => 2355, 'discountWithTax' => 2355, 'net' => 18645, 'tax' => 2678, 'total' => 21323, 'rates' => ['5.5' => [10500, 578], '20' => [10500, 2100]], 'fixed' => 0],
            ['20' => [9455, 1891], '5.5' => [9456, 521]],
        ];
        yield 'fixed tax' => [
            ['lines' => [['price' => '100', 'taxes' => [['20', '21.6'], [null, '8']]], self::VAT_5_5], 'discount' => '20'],
            '180',
            ['lines' => [['rate' => '29.6 %', 'total' => 12960], ['rate' => '5.5 %', 'total' => 10550]], 'gross' => 20000, 'discountWithoutTax' => 2000, 'discountWithTax' => 2000, 'net' => 18000, 'tax' => 3510, 'total' => 21510, 'rates' => ['5.5' => [10000, 550], '29.6' => [10000, 2960]], 'fixed' => 0],
            ['20' => [9881, 1976], '5.5' => [9150, 503]],
        ];
    }

    /**
     * Before its version 5.1.1, the module took the discount with its tax off the total without tax. Such
     * a credit note is printed again as it was handed to the customer; the journal untaxes its discount.
     *
     * @param array<string, mixed>           $described
     * @param array<string, mixed>           $printed
     * @param array<string, array{int, int}> $booked
     */
    #[DataProvider('creditNotesIssuedBefore511')]
    public function testACreditNoteIssuedWithATaxedDiscountIsPrintedAgainAsItWas(array $described, string $totalWithoutTax, array $printed, array $booked): void
    {
        $order = $this->order(1, $described);
        $creditNote = $this->getService(CreditNoteCreator::class)->fromOrder((int) $order->getId(), 'order_full_refund', [], 'accepted');
        $creditNote->setDiscountWithoutTax($described['discount'])->setTotalPrice($totalWithoutTax)->save();

        self::assertSame($printed, $this->creditNoteOf($creditNote));
        self::assertSame($booked, $this->bookedFor((string) $creditNote->getInvoiceRef()));
    }

    /**
     * @param array<string, mixed> $invoice
     */
    private function assertInvoiceAddsUp(array $invoice): void
    {
        self::assertSame($invoice['items'], array_sum(array_column($invoice['lines'], 'total')), 'the lines make the total of the items');
        self::assertSame($invoice['total'], $invoice['net'] + $invoice['tax'], 'net + tax = total');
        self::assertSame($invoice['net'], array_sum(array_column($invoice['rates'], 0)) - $invoice['fixed'], 'the bases make the net total');
        self::assertSame($invoice['tax'], array_sum(array_column($invoice['rates'], 1)) + $invoice['fixed'], 'the taxes make their total');
    }

    /**
     * @param array<string, mixed> $credit
     */
    private function assertCreditNoteAddsUp(array $credit): void
    {
        self::assertSame($credit['total'] + $credit['discountWithTax'], array_sum(array_column($credit['lines'], 'total')), 'the lines, less the discount, make the total');
        self::assertSame($credit['net'], $credit['gross'] - $credit['discountWithoutTax'], 'the total without tax, less the discount, makes the net total');
        self::assertSame($credit['total'], $credit['net'] + $credit['tax'], 'net + tax = total');
        self::assertSame($credit['net'], array_sum(array_column($credit['rates'], 0)) - $credit['fixed'], 'the bases make the net total');
        self::assertSame($credit['tax'], array_sum(array_column($credit['rates'], 1)) + $credit['fixed'], 'the taxes make their total');
    }

    /**
     * What the journal books of an invoice or a credit note, in the currency of the document, by rate.
     *
     * @return array<string, array{int, int}>
     */
    private function bookedFor(string $invoiceRef): array
    {
        $rates = ['20', '10', '5.5', '0'];
        $chart = AccountingChart::fromValues('VE', 'Sales', '411000', '708500', implode(',', array_map(static fn (string $rate): string => $rate.':70:44', $rates)));
        $pieces = (new SalesJournal())->pieces($chart, new \DateTime('-1 day'), new \DateTime('+1 day'), $report = new ExportReport(), 'en_US');

        foreach ($pieces as $piece) {
            if ($invoiceRef === $piece->invoiceRef) {
                return self::byRate($piece);
            }
        }

        self::fail('Nothing was booked for '.$invoiceRef.': '.implode(' ', $report->warnings()));
    }

    /**
     * @return array<string, array{int, int}>
     */
    private static function byRate(AccountingPiece $piece): array
    {
        $rates = [];

        foreach ($piece->entries as $entry) {
            if (null === $entry->rateKey) {
                continue;
            }

            $cents = ($entry->creditCents - $entry->debitCents) * ($piece->isCreditNote() ? -1 : 1);
            $cents = null === $entry->foreignCents ? $cents : ($cents <=> 0) * $entry->foreignCents;
            $rate = (string) (float) $entry->rateKey;
            $rates[$rate] ??= [0, 0];
            $rates[$rate][AccountingEntry::ROLE_TAX === $entry->role ? 1 : 0] += $cents;
        }

        krsort($rates, \SORT_NUMERIC);

        return $rates;
    }

    /**
     * @param array<string, mixed> $described
     */
    private function order(int $roundingMode, array $described): Order
    {
        ConfigQuery::write('order_rounding_mode', (string) $roundingMode);
        $connection = $this->getPropelConnection();
        $factory = new FixtureFactory($connection);
        $order = $factory->order($factory->customer($factory->customerTitle()), ['statusCode' => OrderStatus::CODE_PAID, 'postage' => 0.0, 'postageTax' => 0.0]);
        $postage = $described['postage'] ?? [];
        $postageTax = array_sum(array_column($postage, 1));
        $currency = CurrencyQuery::create()->findOneByByDefault(1);

        if ($described['foreign'] ?? false) {
            $currency = CurrencyQuery::create()->findOneByCode('USD') ?? self::fail('The test database has no dollar.');
            $order->setCurrencyRate(1.1);
        }

        $order
            ->setLangId((LangQuery::create()->findOneByLocale('en_US') ?? self::fail('The test database has no English.'))->getId())
            ->setCurrencyId($currency->getId())
            ->setDiscount($described['discount'] ?? '0')
            ->setPostage((string) (array_sum(array_column($postage, 0)) + $postageTax))
            ->setPostageTax((string) $postageTax)
            ->setInvoiceRef('AMOUNTS-'.$order->getId())
            ->setInvoiceDate(new \DateTime())
            ->save($connection);

        foreach ($described['lines'] as $line) {
            $orderProduct = $factory->orderProduct($order, ['price' => $line['price'], 'promoPrice' => $line['price']]);
            $quantity = $line['quantity'] ?? 1;
            $orderProduct->setQuantity($quantity)->setQuantityDecimals(\is_float($quantity) ? 2 : 0)->save($connection);

            foreach ($line['taxes'] as [$rate, $amount]) {
                (new OrderProductTax())
                    ->setOrderProductId($orderProduct->getId())
                    ->setTitle($rate ?? 'Eco-contribution')
                    ->setAmount($amount)
                    ->setPromoAmount($amount)
                    ->setTaxRate($rate)
                    ->save($connection);
            }
        }

        if (\count($postage) > 1) {
            foreach ($postage as [$untaxed, $tax, $rate]) {
                (new OrderPostageTax())->setOrderId($order->getId())->setTitle('VAT')->setUntaxedAmount($untaxed)->setAmount($tax)->setTaxRate($rate)->save($connection);
            }
        }

        if ($described['legacy'] ?? false) {
            ConfigQuery::write('last_legacy_rounding_order_id', (string) $order->getId());
        }

        $order->clearOrderProducts();

        return $order;
    }

    /**
     * @return array<string, mixed> the amounts printed, in cents
     */
    private function invoiceOf(Order $order): array
    {
        $document = $this->document('invoice', ['order_id' => $order->getId()]);
        $summary = self::summaryOf($document);
        $rates = [];
        $fixed = 0;

        foreach ($document->query('//table[@class="table-2"]/tbody/tr') as $row) {
            [$label, $base, $tax] = self::cellsOf($row);

            if ('Of which fixed taxes' === $label) {
                $fixed = self::cents($base);
                continue;
            }

            $rates[rtrim($label, ' %')] = [self::cents($base), self::cents($tax)];
        }

        return [
            'lines' => self::linesOf($document),
            'items' => $summary['Total without tax'][0],
            'discountWithTax' => -($summary['Discount with tax'][0] ?? 0),
            'net' => $summary['Net total without tax'][0] ?? $summary['Total without tax'][1],
            'tax' => $summary['Of which tax'][0] ?? (isset($summary['Net total without tax']) ? 0 : $summary['Total tax amount'][0]),
            'total' => $summary['Total'][0],
            'rates' => $rates,
            'fixed' => $fixed,
        ];
    }

    /**
     * @return array<string, mixed> the amounts printed, in cents
     */
    private function creditNoteOf(CreditNote $creditNote): array
    {
        $document = $this->document('credit-note', ['credit_note_id' => $creditNote->getId()]);
        $summary = self::summaryOf($document);
        $rates = [];

        foreach ($summary as $label => $amounts) {
            if (1 === preg_match('/^Tax ([\d.]+) % \((.+)\)$/', $label, $matches)) {
                $rates[$matches[1]] = [self::cents($matches[2]), $amounts[0]];
            }
        }

        return [
            'lines' => self::linesOf($document),
            'gross' => $summary['Total without tax'][0],
            'discountWithoutTax' => -($summary['Discount without tax'][0] ?? 0),
            'discountWithTax' => -($summary['Discount with tax'][0] ?? 0),
            'net' => $summary['Net total without tax'][0] ?? $summary['Total without tax'][0],
            'tax' => $summary['Total tax amount'][0],
            'total' => $summary['Total incl. tax'][0],
            'rates' => $rates,
            'fixed' => $summary['Of which fixed taxes'][0] ?? 0,
        ];
    }

    /**
     * @return list<array{rate: string, total: int}>
     */
    private static function linesOf(\DOMXPath $document): array
    {
        $lines = [];

        foreach ($document->query('//tr[@class="table-2"]') as $row) {
            $cells = self::cellsOf($row);
            $lines[] = ['rate' => $cells[2], 'total' => self::cents($cells[5])];
        }

        return $lines;
    }

    /**
     * @return array<string, list<int>> the values of the summary, by label, in their order
     */
    private static function summaryOf(\DOMXPath $document): array
    {
        $rows = [];

        foreach ($document->query('//table[@class="table-3"]//tr[count(td)=2]') as $row) {
            [$label, $value] = self::cellsOf($row);
            $rows[$label][] = self::cents($value);
        }

        return $rows;
    }

    /**
     * @return list<string>
     */
    private static function cellsOf(\DOMNode $row): array
    {
        $cells = [];

        foreach ($row->childNodes as $cell) {
            if ('td' === $cell->nodeName) {
                $cells[] = trim((string) preg_replace('/\s+/u', ' ', $cell->textContent));
            }
        }

        return $cells;
    }

    private static function cents(string $amount): int
    {
        return (int) round((float) preg_replace('/[^\d.-]/', '', $amount) * 100);
    }

    private function document(string $name, array $parameters): \DOMXPath
    {
        $pdfTemplate = $this->getService(TemplateHelperInterface::class)->getActivePdfTemplate();
        $parser = $this->getService(ParserResolver::class)->getParser($pdfTemplate->getAbsolutePath(), $name);
        $parser->setTemplateDefinition($pdfTemplate, true);
        $document = new \DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8"?>'.$parser->render($name, $parameters));

        return new \DOMXPath($document);
    }
}
