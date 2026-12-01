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
use Thelia\Domain\Credit\DTO\DuePayment;
use Thelia\Domain\Credit\DTO\DuePaymentsFilter;
use Thelia\Domain\Credit\Service\DuePaymentsReader;
use Thelia\Domain\Credit\Service\OutstandingCalculator;
use Thelia\Domain\DataTransfer\Export\ArrayAbstractExport;
use Thelia\Domain\DataTransfer\Export\ResourceRestrictedExportInterface;
use Thelia\Domain\DataTransfer\Export\SpreadsheetFormulaGuard;

/**
 * One row per order still to be settled, the oldest due date first: the list of the due payments
 * the shop handles with its own tools. The amounts are in the currency of the order (its code is on
 * the row), the remaining one in the default currency of the shop, as the outstanding counts it.
 * Only an administrator who may view the credit accounts runs it: it lists what customers owe.
 */
class DuePaymentsExport extends ArrayAbstractExport implements ResourceRestrictedExportInterface
{
    public const FILE_NAME = 'due_payments';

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

    public function beforeSerialize(array $data): array
    {
        // Names typed by customers: a value that starts like a formula is not run by a spreadsheet.
        return SpreadsheetFormulaGuard::neutralizeColumns(parent::beforeSerialize($data), ['customer', 'company']);
    }

    protected function getData(): array|string|ModelCriteria
    {
        $rows = [];

        foreach ((new DuePaymentsReader(new OutstandingCalculator()))->each(new DuePaymentsFilter()) as $due) {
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
