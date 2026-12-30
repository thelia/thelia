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
use Thelia\Domain\DataTransfer\Export\ReportSummaryLine;
use Thelia\Domain\DataTransfer\Export\ResourceRestrictedExportInterface;
use Thelia\Domain\DataTransfer\Export\SpreadsheetFormulaGuard;
use Thelia\Domain\Purchasing\Enum\MarginGrouping;
use Thelia\Domain\Purchasing\Margin\MarginCalculator;
use Thelia\Domain\Purchasing\Margin\MarginReportRow;

/**
 * The margin of the orders created in the period, excluding taxes, in the default currency,
 * only the paid orders counted and postage left out, with the share of the revenue sold without a known
 * cost. It shows what the shop pays for its goods: listing it, running it and scheduling it
 * need the right on the purchase prices and margins, on top of the right on the exports.
 */
abstract class AbstractMarginReportExport extends AbstractSalesReportExport implements ResourceRestrictedExportInterface
{
    /** @var array<string, string> */
    protected array $orderAndAliases = [
        'reference' => 'Reference',
        'label' => 'Label',
        'quantity' => 'Quantity',
        'revenue' => 'Revenue excl. tax with a known cost',
        'cost' => 'Cost',
        'margin' => 'Margin',
        'markup_rate' => 'Markup rate (%)',
        'coefficient' => 'Coefficient',
        'revenue_without_cost' => 'Revenue excl. tax without cost',
        'share_without_cost' => 'Share of the revenue without cost (%)',
    ];

    /** @var array{string, list<MarginReportRow>}|null the rows of the last computation, with the key of what they were computed for */
    private ?array $computed = null;

    abstract protected function grouping(): MarginGrouping;

    public function requiredResource(): string
    {
        return AdminResources::PURCHASE_PRICE;
    }

    /**
     * The references and the labels are typed by people (a product title, the name of a supplier): a value that starts like a formula is not run by a spreadsheet.
     */
    public function beforeSerialize(array $data): array
    {
        return SpreadsheetFormulaGuard::neutralizeColumns(parent::beforeSerialize($data), ['reference', 'label']);
    }

    /**
     * @return list<array<string, string|float|null>>
     */
    protected function getData(): array|string|ModelCriteria
    {
        $reportRows = $this->rows();
        $rows = [];

        foreach ($reportRows as $row) {
            $rows[] = $this->line($row, $row->reference, $row->label ?? $this->label(MarginGrouping::Product === $this->grouping() ? 'Unknown product' : 'None'));
        }

        if ([] === $rows) {
            throw self::noData();
        }

        $rows[] = $this->line(MarginCalculator::totalOf($reportRows, $this->grouping()), null, $this->label('Total'));

        return $rows;
    }

    /**
     * The margin of the period, its markup rate and the share of the revenue without cost.
     *
     * @return list<ReportSummaryLine>
     */
    public function summarize(): array
    {
        $total = MarginCalculator::totalOf($this->rows(), $this->grouping());
        $lines = [];

        if (null !== $total->margin) {
            $lines[] = new ReportSummaryLine($this->label('Margin excl. tax'), $this->money((float) $total->margin->amount));

            if (null !== $total->margin->markupRate) {
                $lines[] = new ReportSummaryLine($this->label('Markup rate (%)'), $this->decimal($total->margin->markupRate).' %');
            }
        }

        $share = $total->shareWithoutCost();

        if (null !== $share) {
            $lines[] = new ReportSummaryLine($this->label('Share of the revenue without cost (%)'), $this->decimal($share).' %');
        }

        return $lines;
    }

    /**
     * The rows of the report, computed once for the same period, sale units, portfolio and language: the file and
     * the summary of an e-mailed report read them both.
     *
     * @return list<MarginReportRow>
     */
    private function rows(): array
    {
        $criteria = $this->criteria();
        $key = serialize([$criteria->from->format('Y-m-d H:i:s'), $criteria->to->format('Y-m-d H:i:s'), $criteria->saleUnitIds, $criteria->portfolioOfAdminId, $this->grouping(), $this->locale()]);

        if (null === $this->computed || $this->computed[0] !== $key) {
            $this->computed = [$key, (new MarginCalculator())->report($criteria->from, $criteria->to, $this->grouping(), $criteria->saleUnitIds, $this->locale(), $criteria->portfolioOfAdminId)];
        }

        return $this->computed[1];
    }

    /**
     * @return array<string, string|float|null>
     */
    private function line(MarginReportRow $row, ?string $reference, ?string $label): array
    {
        return [
            'reference' => $reference,
            'label' => $label,
            'quantity' => $row->quantity,
            'revenue' => self::amount((float) $row->revenue),
            'cost' => null === $row->margin ? null : self::amount((float) $row->cost),
            'margin' => null === $row->margin ? null : self::amount((float) $row->margin->amount),
            'markup_rate' => null === $row->margin?->markupRate ? null : (float) $row->margin->markupRate,
            'coefficient' => null === $row->margin?->coefficient ? null : (float) $row->margin->coefficient,
            'revenue_without_cost' => self::amount((float) $row->revenueWithoutCost),
            'share_without_cost' => null === $row->shareWithoutCost() ? null : (float) $row->shareWithoutCost(),
        ];
    }

    private function decimal(string $value): string
    {
        return str_replace('.', (string) $this->language->getDecimalSeparator(), $value);
    }
}
