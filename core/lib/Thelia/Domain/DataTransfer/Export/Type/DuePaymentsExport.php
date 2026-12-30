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
use Thelia\Domain\Credit\DTO\AgeingBracket;
use Thelia\Domain\Credit\DTO\DuePayment;
use Thelia\Domain\Credit\DTO\DuePaymentsFilter;
use Thelia\Domain\Credit\Service\DuePaymentsReader;
use Thelia\Domain\Credit\Service\OutstandingCalculator;
use Thelia\Domain\DataTransfer\Export\ArrayAbstractExport;
use Thelia\Domain\DataTransfer\Export\CustomerPortfolioScopedExportInterface;
use Thelia\Domain\DataTransfer\Export\FilterableExportInterface;
use Thelia\Domain\DataTransfer\Export\ResourceRestrictedExportInterface;
use Thelia\Domain\DataTransfer\Export\SaleUnitScopedExportInterface;
use Thelia\Domain\DataTransfer\Export\SpreadsheetFormulaGuard;

/**
 * One row per order still to be settled, the oldest due date first: the list of the due payments
 * the shop handles with its own tools. The amounts are in the currency of the order (its code is on
 * the row), the remaining one in the default currency of the shop, as the outstanding counts it.
 * Only an administrator who may view the credit accounts runs it: it lists what customers owe.
 * Launched from the due payments screen it carries the filters of the screen (customer, company,
 * bracket of lateness) and lists the same orders; launched without any, it lists them all.
 */
class DuePaymentsExport extends ArrayAbstractExport implements ResourceRestrictedExportInterface, FilterableExportInterface, CustomerPortfolioScopedExportInterface, SaleUnitScopedExportInterface
{
    public const FILE_NAME = 'due_payments';

    public const FILTER_CUSTOMER = 'customer_id';

    public const FILTER_COMPANY = 'company_id';

    public const FILTER_BRACKET = 'bracket';

    private ?DuePaymentsFilter $filter = null;

    /** The administrator whose customer portfolio bounds the orders listed (none: every order). */
    private ?int $portfolioOfAdminId = null;

    /** @var array<string, string> */
    protected array $orderAndAliases = [
        'order_ref' => 'order_ref',
        'ordered_at' => 'ordered_at',
        'customer' => 'customer',
        'company' => 'company',
        'due_date' => 'due_date',
        'days_overdue' => 'days_overdue',
        'currency' => 'currency',
        'total' => 'total',
        'settled' => 'settled',
        'balance' => 'balance',
        'remaining' => 'remaining_default_currency',
    ];

    public function requiredResource(): string
    {
        return AdminResources::CUSTOMER_CREDIT;
    }

    /**
     * The filters of the due payments screen: a customer, a company, a bracket of lateness. A value
     * that is not one of them is left out, as the screen leaves it out.
     */
    public function filterWith(array $filters): void
    {
        $customerId = (int) ($filters[self::FILTER_CUSTOMER] ?? 0);
        $companyId = (int) ($filters[self::FILTER_COMPANY] ?? 0);

        $this->filter = new DuePaymentsFilter(
            $customerId > 0 ? $customerId : null,
            $companyId > 0 ? $companyId : null,
            AgeingBracket::tryFrom((string) ($filters[self::FILTER_BRACKET] ?? '')),
        );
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

    public function beforeSerialize(array $data): array
    {
        // Names typed by customers: a value that starts like a formula is not run by a spreadsheet.
        return SpreadsheetFormulaGuard::neutralizeColumns(parent::beforeSerialize($data), ['customer', 'company']);
    }

    protected function getData(): array|string|ModelCriteria
    {
        $rows = [];

        $filter = $this->filter ?? new DuePaymentsFilter();
        $filter = new DuePaymentsFilter($filter->customerId, $filter->companyId, $filter->bracket, $this->portfolioOfAdminId, $this->saleUnitIds);

        foreach ((new DuePaymentsReader(new OutstandingCalculator()))->each($filter) as $due) {
            $rows[] = self::row($due);
        }

        return $rows;
    }

    /**
     * @return array<string, string|int|null>
     */
    private static function row(DuePayment $due): array
    {
        return [
            'order_ref' => $due->orderRef,
            'ordered_at' => $due->orderedAt?->format('Y-m-d'),
            'customer' => $due->customerName,
            'company' => $due->companyName,
            'due_date' => $due->dueDate?->format('Y-m-d'),
            'days_overdue' => $due->daysOverdue,
            'currency' => $due->currencyCode,
            'total' => self::amount($due->total),
            'settled' => self::amount($due->settled),
            'balance' => self::amount($due->balance),
            'remaining' => self::amount($due->remaining),
        ];
    }

    /**
     * The exact amount, two decimals at least and no trailing zero beyond them.
     */
    private static function amount(string $decimal): string
    {
        $trimmed = rtrim(rtrim($decimal, '0'), '.');
        [$whole, $fraction] = array_pad(explode('.', $trimmed, 2), 2, '');

        return $whole.'.'.str_pad($fraction, 2, '0');
    }
}
