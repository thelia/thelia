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
use Thelia\Domain\DataTransfer\Export\FilterableExportInterface;
use Thelia\Domain\DataTransfer\Export\OverstockCalculatorAwareInterface;
use Thelia\Domain\DataTransfer\Export\PurchasePriceScopedExportInterface;
use Thelia\Domain\DataTransfer\Export\ReportSummaryLine;
use Thelia\Domain\DataTransfer\Export\SpreadsheetFormulaGuard;
use Thelia\Domain\Pricing\CurrencyConverter;
use Thelia\Domain\Purchasing\Cost\ReferenceCostProvider;
use Thelia\Domain\Purchasing\Forecast\ConfiguredSalesForecast;
use Thelia\Domain\Purchasing\Forecast\SeasonalSalesForecast;
use Thelia\Domain\Purchasing\Forecast\SimpleSalesForecast;
use Thelia\Domain\Purchasing\Forecast\SoldQuantityReader;
use Thelia\Domain\Purchasing\Margin\MarginDecimal;
use Thelia\Domain\Purchasing\Replenishment\OverstockCalculator;
use Thelia\Domain\Purchasing\Replenishment\OverstockCandidateReader;
use Thelia\Domain\Purchasing\Replenishment\OverstockOpenOrder;
use Thelia\Domain\Purchasing\Replenishment\OverstockRow;
use Thelia\Domain\Purchasing\Replenishment\ReplenishmentSettings;
use Thelia\Domain\Purchasing\SupplierOrder\ExpectedQuantityReader;
use Thelia\Domain\Purchasing\SupplierOrder\OpenSupplierOrderReader;

/**
 * The items whose stock, plus what the sent supplier orders still expect, covers more days of
 * forecast sales than the days allowed: for each, the days covered, the quantity beyond the days
 * allowed, the value of that surplus at the reference cost and the supplier orders still expecting
 * it. The same rows as the overstock screen.
 *
 * Without a date range: the report is about the stock of today. The days allowed are the ones of the
 * screen it is launched from, else the setting `overstock_coverage_days` of the shop. The unit
 * cost and the value of the surplus are written only for an administrator who holds the right on the
 * purchase prices and margins; a report scheduled by e-mail, which has no administrator behind it,
 * leaves them out. An item whose cost is unknown has an empty value, never zero.
 */
class OverstockExport extends AbstractSalesReportExport implements FilterableExportInterface, OverstockCalculatorAwareInterface, PurchasePriceScopedExportInterface
{
    public const FILE_NAME = 'overstock';

    public const USE_RANGE_DATE = false;

    public const FILTER_COVERAGE_DAYS = 'coverage_days';

    /** @var array<string, string> */
    protected array $orderAndAliases = [
        'reference' => 'Reference',
        'label' => 'Label',
        'stock' => 'Stock',
        'expected' => 'On order',
        'in_draft' => 'In draft',
        'per_day' => 'Forecast sales per day',
        'coverage_days' => 'Days of coverage',
        'surplus' => 'Surplus quantity',
        'unit_cost' => 'Unit cost',
        'surplus_value' => 'Value of the surplus',
        'open_orders' => 'Supplier orders in progress',
    ];

    private const array COST_COLUMNS = ['unit_cost', 'surplus_value'];

    private ?int $coverageDays = null;

    private bool $purchasePrices = false;

    private ?OverstockCalculator $overstock = null;

    /** @var list<OverstockRow>|null */
    private ?array $rows = null;

    /**
     * The calculator the container wires, which follows the sales forecast the shop chose.
     */
    public function useCalculator(OverstockCalculator $calculator): void
    {
        $this->overstock = $calculator;
    }

    public function filterWith(array $filters): void
    {
        $days = (string) ($filters[self::FILTER_COVERAGE_DAYS] ?? '');

        $this->coverageDays = ctype_digit($days) && (int) $days >= 1 && (int) $days <= ReplenishmentSettings::MAXIMUM_DAYS ? (int) $days : null;
        $this->rows = null;
    }

    public function allowPurchasePrices(bool $allowed): void
    {
        $this->purchasePrices = $allowed;
    }

    /**
     * The cost columns are not in the file of an administrator without the right on the purchase prices.
     */
    public function applyOrderAndAliases(array $data): array
    {
        $line = parent::applyOrderAndAliases($data);

        if (!$this->purchasePrices) {
            foreach (self::COST_COLUMNS as $column) {
                unset($line[$this->orderAndAliases[$column]]);
            }
        }

        return $line;
    }

    public function beforeSerialize(array $data): array
    {
        // Titles, references and supplier names are typed by people: a value that starts like a formula is not run by a spreadsheet.
        return SpreadsheetFormulaGuard::neutralizeColumns(parent::beforeSerialize($data), ['reference', 'label', 'open_orders']);
    }

    /**
     * @return list<array<string, string|float|null>>
     */
    protected function getData(): array|string|ModelCriteria
    {
        $rows = [];

        foreach ($this->rows() as $row) {
            $line = [
                'reference' => $row->reference,
                'label' => $row->title,
                'stock' => round($row->stock, 3),
                'expected' => round($row->expected, 3),
                'in_draft' => round($row->inDraft, 3),
                'per_day' => round($row->perDay, 4),
                'coverage_days' => round($row->coverageDays, 1),
                'surplus' => round($row->surplus, 3),
                'open_orders' => implode(' ; ', array_map(self::orderText(...), $row->openOrders)),
            ];

            if ($this->purchasePrices) {
                $line['unit_cost'] = null === $row->cost ? null : round((float) $row->cost, 4);
                $line['surplus_value'] = null === $row->surplusValue ? null : self::amount((float) $row->surplusValue);
            }

            $rows[] = $line;
        }

        if ([] === $rows) {
            throw self::noData();
        }

        return $rows;
    }

    /**
     * @return list<ReportSummaryLine>
     */
    public function summarize(): array
    {
        $rows = $this->rows();
        $lines = [
            new ReportSummaryLine($this->label('Items in overstock'), (string) \count($rows)),
            new ReportSummaryLine($this->label('Days of coverage allowed'), (string) $this->days()),
        ];

        if ($this->purchasePrices) {
            $micro = 0;
            $unknown = 0;

            foreach ($rows as $row) {
                if (null === $row->surplusValue) {
                    ++$unknown;

                    continue;
                }

                $micro += MarginDecimal::toMicro($row->surplusValue);
            }

            $lines[] = new ReportSummaryLine($this->label('Value of the surplus'), $this->money((float) MarginDecimal::fromMicro($micro)));

            if ($unknown > 0) {
                $lines[] = new ReportSummaryLine($this->label('Items without a known cost'), (string) $unknown);
            }
        }

        return $lines;
    }

    private function days(): int
    {
        return $this->coverageDays ?? (new ReplenishmentSettings())->overstockCoverageDays();
    }

    /**
     * @return list<OverstockRow>
     */
    private function rows(): array
    {
        if (null !== $this->rows) {
            return $this->rows;
        }

        $rows = $this->overstockCalculator()->compute($this->days(), $this->restrictedSaleUnitIds(), $this->locale());

        // The calculator puts the largest value first: the order of the values is a figure of its own, kept from
        // an administrator who may not read the costs, who gets the longest coverage first.
        if (!$this->purchasePrices) {
            usort($rows, static fn (OverstockRow $a, OverstockRow $b): int => $b->coverageDays <=> $a->coverageDays ?: $a->productSaleElementsId <=> $b->productSaleElementsId);
        }

        return $this->rows = $rows;
    }

    private function overstockCalculator(): OverstockCalculator
    {
        if (null !== $this->overstock) {
            return $this->overstock;
        }

        $settings = new ReplenishmentSettings();
        $sold = new SoldQuantityReader();

        return $this->overstock = new OverstockCalculator(
            new OverstockCandidateReader(),
            new ExpectedQuantityReader(),
            new OpenSupplierOrderReader(),
            new ConfiguredSalesForecast($settings, new SimpleSalesForecast($settings, $sold), new SeasonalSalesForecast($settings, $sold)),
            new ReferenceCostProvider(new CurrencyConverter()),
        );
    }

    private static function orderText(OverstockOpenOrder $order): string
    {
        return \sprintf('%s (%s, %s)', $order->reference, $order->supplierName, rtrim(rtrim(number_format($order->quantity, 3, '.', ''), '0'), '.'));
    }
}
