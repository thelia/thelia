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
use Thelia\Domain\Accounting\SalesJournal;
use Thelia\Domain\DataTransfer\Exception\JobRefusedException;
use Thelia\Domain\DataTransfer\Export\ArrayAbstractExport;
use Thelia\Domain\DataTransfer\Export\ExportReport;
use Thelia\Domain\DataTransfer\Export\ReportingExportInterface;
use Thelia\Domain\DataTransfer\Export\ResourceRestrictedExportInterface;
use Thelia\Domain\DataTransfer\Export\SaleUnitScopedExportInterface;
use Thelia\Domain\DataTransfer\Export\ShopWideExportInterface;
use Thelia\Domain\Taxation\OneStopShop\CountryRateTotal;
use Thelia\Domain\Taxation\OneStopShop\OneStopShopLedger;
use Thelia\Model\Lang;

/**
 * The invoices of a period less their credit notes, one row per country of taxation and per
 * rate: where the sale stands for the VAT return, the amount taxed, the tax, the number of
 * invoices and credit notes, and how many of them were placed before the country of taxation
 * was kept on the order. The rows of the other member states are what the one-stop shop
 * return declares; all rows together are the sales journal to the cent.
 *
 * The shop declares its VAT as a whole: neither a sales representative nor an
 * administrator restricted to some sale units runs it.
 */
class OneStopShopExport extends ArrayAbstractExport implements ReportingExportInterface, ShopWideExportInterface, ResourceRestrictedExportInterface, SaleUnitScopedExportInterface
{
    public const FILE_NAME = 'vat_by_country';
    public const USE_RANGE_DATE = true;

    /** @var array<string, string> */
    protected array $orderAndAliases = [
        'scope' => 'scope',
        'country' => 'country',
        'rate' => 'rate',
        'taxable_amount' => 'taxable_amount',
        'tax_amount' => 'tax_amount',
        'invoices' => 'invoices',
        'credit_notes' => 'credit_notes',
        'reconstituted' => 'reconstituted',
    ];

    private ExportReport $report;

    public function __construct()
    {
        $this->report = new ExportReport();
    }

    public function requiredResource(): string
    {
        return AdminResources::ORDER;
    }

    public function restrictToSaleUnits(?array $saleUnitIds): void
    {
        if (null !== $saleUnitIds) {
            throw new JobRefusedException(Translator::getInstance()->trans('The export "%ref" counts the whole shop: an administrator restricted to some sale units cannot run it.', ['%ref' => 'thelia.export.vat_by_country']));
        }
    }

    public function report(): ExportReport
    {
        return $this->report;
    }

    /**
     * @return list<array<string, string|int>>
     */
    protected function getData(): array|string|ModelCriteria
    {
        $locale = isset($this->language) ? (string) $this->language->getLocale() : (string) Lang::getDefaultLanguage()->getLocale();
        $sales = (new OneStopShopLedger())->read($this->rangeDate['start'] ?? null, $this->rangeDate['end'] ?? null, $locale, $this->report);

        if ($sales->reconstitutedCount > 0) {
            $this->report->addWarning(Translator::getInstance()->trans('%count% piece of the period belongs to an order placed before the country of taxation was kept: its country is its delivery country.|%count% pieces of the period belong to orders placed before the country of taxation was kept: their country is their delivery country.', ['%count%' => $sales->reconstitutedCount], null, $locale));
        }

        return array_map(static fn (CountryRateTotal $total): array => [
            'scope' => $total->scope->value,
            'country' => $total->country,
            'rate' => $total->rate,
            'taxable_amount' => SalesJournal::amount($total->taxableCents),
            'tax_amount' => SalesJournal::amount($total->taxCents),
            'invoices' => $total->invoices,
            'credit_notes' => $total->creditNotes,
            'reconstituted' => $total->reconstituted,
        ], $sales->totals);
    }
}
