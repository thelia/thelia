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

namespace Thelia\Domain\DataTransfer\Export\Type;

use Propel\Runtime\ActiveQuery\ModelCriteria;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Core\Translation\Translator;
use Thelia\Domain\Accounting\AccountingChart;
use Thelia\Domain\Accounting\AccountingEntry;
use Thelia\Domain\Accounting\SalesJournal;
use Thelia\Domain\DataTransfer\Export\ArrayAbstractExport;
use Thelia\Domain\DataTransfer\Export\CustomerPortfolioScopedExportInterface;
use Thelia\Domain\DataTransfer\Export\ExportReport;
use Thelia\Domain\DataTransfer\Export\MailableReportInterface;
use Thelia\Domain\DataTransfer\Export\ReportingExportInterface;
use Thelia\Domain\DataTransfer\Export\ReportSummaryLine;
use Thelia\Domain\DataTransfer\Export\ResourceRestrictedExportInterface;
use Thelia\Domain\DataTransfer\Export\SaleUnitScopedExportInterface;
use Thelia\Model\Lang;

/**
 * The taxes of the invoices of a period, less those of its credit notes, one row per month of
 * invoice and per rate: the amount taxed, the tax and the number of pieces. Read from the pieces of the sales
 * journal, so that both say the same thing to the cent.
 */
class TaxSummaryExport extends ArrayAbstractExport implements ReportingExportInterface, MailableReportInterface, CustomerPortfolioScopedExportInterface, ResourceRestrictedExportInterface, SaleUnitScopedExportInterface
{
    public const FILE_NAME = 'tax_summary';
    public const USE_RANGE_DATE = true;

    /** @var array<string, string> */
    protected array $orderAndAliases = [
        'period' => 'period',
        'rate' => 'rate',
        'taxable_amount' => 'taxable_amount',
        'tax_amount' => 'tax_amount',
        'pieces' => 'pieces',
    ];

    private ExportReport $report;

    public function __construct()
    {
        $this->report = new ExportReport();
    }

    /** The administrator whose customer portfolio bounds the pieces (none: every piece). */
    private ?int $portfolioOfAdminId = null;

    public function requiredResource(): string
    {
        return AdminResources::ORDER;
    }

    public function restrictToPortfolioOf(?int $adminId): void
    {
        $this->portfolioOfAdminId = $adminId;
    }

    /** @var list<int>|null the sale units whose orders bound the file (null: every order) */
    private ?array $saleUnitIds = null;

    public function restrictToSaleUnits(?array $saleUnitIds): void
    {
        $this->saleUnitIds = null === $saleUnitIds ? null : array_values(array_unique(array_map('intval', $saleUnitIds)));
    }

    public function report(): ExportReport
    {
        return $this->report;
    }

    /**
     * The totals of the period, computed again from the orders and the credit notes: the
     * rows of the export are not read.
     *
     * @return list<ReportSummaryLine>
     */
    public function summarize(): array
    {
        $locale = $this->locale();
        $translator = Translator::getInstance();
        $totals = (new SalesJournal($this->portfolioOfAdminId, $this->saleUnitIds))->totals(AccountingChart::fromSettings(), $this->rangeDate['start'] ?? null, $this->rangeDate['end'] ?? null, $locale);

        return [
            ReportSummaryLine::money($translator->trans('Taxable amount', [], 'core', $locale), $totals->taxableCents / 100, $locale),
            ReportSummaryLine::money($translator->trans('Tax collected', [], 'core', $locale), $totals->taxCents / 100, $locale),
            new ReportSummaryLine($translator->trans('Pieces', [], 'core', $locale), (string) $totals->pieces),
        ];
    }

    /**
     * @return list<array<string, string|int>>
     */
    protected function getData(): array|string|ModelCriteria
    {
        $locale = $this->locale();
        $pieces = (new SalesJournal($this->portfolioOfAdminId, $this->saleUnitIds))->pieces(AccountingChart::fromSettings(), $this->rangeDate['start'] ?? null, $this->rangeDate['end'] ?? null, $this->report, $locale);
        $totals = [];

        foreach ($pieces as $piece) {
            $period = $piece->invoiceDate->format('Y-m');

            foreach ($piece->entries as $entry) {
                if (null === $entry->rateKey) {
                    continue;
                }

                $key = $period.'|'.$entry->rateKey;
                $totals[$key] ??= ['period' => $period, 'rate' => $entry->rateKey, 'taxable' => 0, 'tax' => 0, 'pieces' => []];

                // A credit note debits what an invoice credits: it takes its amounts off the month.
                $amount = $entry->creditCents - $entry->debitCents;

                if (AccountingEntry::ROLE_TAX === $entry->role) {
                    $totals[$key]['tax'] += $amount;
                } else {
                    $totals[$key]['taxable'] += $amount;
                }

                $totals[$key]['pieces'][$piece->kind.'|'.$piece->invoiceRef] = true;
            }
        }

        // By month, then the highest rate first, compared as numbers.
        uasort($totals, static fn (array $left, array $right): int => [$left['period'], (float) $right['rate']] <=> [$right['period'], (float) $left['rate']]);

        return array_values(array_map(static fn (array $total): array => [
            'period' => $total['period'],
            'rate' => $total['rate'],
            'taxable_amount' => SalesJournal::amount($total['taxable']),
            'tax_amount' => SalesJournal::amount($total['tax']),
            'pieces' => \count($total['pieces']),
        ], $totals));
    }

    private function locale(): string
    {
        return isset($this->language) ? (string) $this->language->getLocale() : (string) Lang::getDefaultLanguage()->getLocale();
    }
}
