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

namespace Thelia\Domain\DataTransfer\Import\Type;

use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Translation\TranslatableMessage;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\DataTransfer\Export\SpreadsheetFormulaGuard;
use Thelia\Domain\DataTransfer\Import\AbstractImport;
use Thelia\Domain\DataTransfer\Import\AdminScopedImportInterface;
use Thelia\Domain\DataTransfer\Import\ExportFileImportInterface;
use Thelia\Domain\DataTransfer\Import\ResourceRestrictedImportInterface;
use Thelia\Domain\Purchasing\Exception\InvalidSupplierDataException;
use Thelia\Domain\Purchasing\Supplier\SupplierAmount;
use Thelia\Domain\Purchasing\Supplier\SupplierLinkData;
use Thelia\Domain\Purchasing\Supplier\SupplierLinkService;
use Thelia\Model\Admin;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Model\ProductSaleElementsSupplier;
use Thelia\Model\ProductSaleElementsSupplierQuery;
use Thelia\Model\SupplierQuery;

/**
 * Updates the supplier references and prices of the product sale elements from the file of
 * the supplier links export: a row is found by the reference of the sale element and the
 * id of the supplier, and links them when they are not yet. Only the columns of the file
 * change; a row with an unknown reference is refused with its reason, the others go through.
 */
class SupplierLinksImport extends AbstractImport implements AdminScopedImportInterface, ResourceRestrictedImportInterface, ExportFileImportInterface
{
    /** The columns that hold a purchase price: read only with the right on the purchase prices. */
    public const PRICE_COLUMNS = ['price'];

    /** The columns read back that the export keeps a spreadsheet from running as a formula. */
    private const array FORMULA_GUARDED_COLUMNS = ['ref', 'supplier_ref'];

    protected array $mandatoryColumns = [
        'ref',
        'supplier_id',
    ];

    protected array $optionalColumns = [
        'supplier_ref',
        'price',
        'pack_quantity',
        'minimum_quantity',
        'lead_time_days',
        'do_not_reorder',
    ];

    /** @var array<int, true> by sale element id, the ones a row wrote */
    private array $changedSaleElements = [];

    private ?Admin $admin = null;

    /** Closed until the right is checked: a price is only written by who may write it. */
    private bool $mayWritePrices = false;

    private bool $pricesIgnored = false;

    /**
     * Linking combinations to suppliers is updating the suppliers: the right to run imports is not enough.
     */
    public function requiredResource(): string
    {
        return AdminResources::SUPPLIER;
    }

    public function exportRef(): string
    {
        return 'thelia.export.supplier_links';
    }

    public function setAdmin(?Admin $admin): void
    {
        $this->admin = $admin;
    }

    public function getAdmin(): ?Admin
    {
        return $this->admin;
    }

    /**
     * Whether the price columns of the file are written. Decided when the import begins, from
     * the rights of the administrator who launched it; the console may.
     */
    public function allowPrices(bool $mayWritePrices): void
    {
        $this->mayWritePrices = $mayWritePrices;
    }

    /**
     * Whether the file carried prices the import left out, to say it once in its report.
     */
    public function pricesWereIgnored(): bool
    {
        return $this->pricesIgnored;
    }

    /**
     * The sale elements whose links the rows written so far changed, for the listeners told at
     * the end of the import.
     *
     * @return list<int>
     */
    public function changedSaleElementsIds(): array
    {
        return array_keys($this->changedSaleElements);
    }

    public function importData(array $data): string|TranslatableMessage|null
    {
        if (!$this->mayWritePrices) {
            foreach (self::PRICE_COLUMNS as $column) {
                if (\array_key_exists($column, $data)) {
                    $this->pricesIgnored = true;
                    unset($data[$column]);
                }
            }
        }

        // A reference such as -A12 left the shop as '-A12: it comes back as it was.
        foreach (self::FORMULA_GUARDED_COLUMNS as $column) {
            if (\array_key_exists($column, $data) && \is_string($data[$column])) {
                $data[$column] = SpreadsheetFormulaGuard::restore(trim($data[$column]));
            }
        }

        $reference = trim(self::cellText($data['ref']));
        $saleElementsIds = '' === $reference ? [] : ProductSaleElementsQuery::create()->filterByRef($reference)->select(['Id'])->limit(2)->find()->getData();

        if ([] === $saleElementsIds) {
            return new TranslatableMessage('The product sale element reference "%ref" does not exist', ['%ref' => $reference]);
        }

        if (\count($saleElementsIds) > 1) {
            return new TranslatableMessage('Several product sale elements have the reference "%ref": the row cannot tell which one', ['%ref' => $reference]);
        }

        $saleElementsId = (int) $saleElementsIds[0];
        $supplierId = (int) self::cellText($data['supplier_id']);

        if (!SupplierQuery::create()->filterById($supplierId)->exists()) {
            return new TranslatableMessage('The supplier id "%id" does not exist (reference "%ref")', ['%id' => self::cellText($data['supplier_id']), '%ref' => $reference]);
        }

        foreach (['price', 'pack_quantity', 'minimum_quantity', 'lead_time_days'] as $column) {
            if (\array_key_exists($column, $data) && !self::isEmpty($data[$column]) && !self::isStorableNumber(str_replace(',', '.', self::cellText($data[$column])))) {
                return new TranslatableMessage('The value "%value" of the column %column is not a number (reference "%ref")', ['%value' => self::cellText($data[$column]), '%column' => $column, '%ref' => $reference]);
            }
        }

        $link = ProductSaleElementsSupplierQuery::create()
            ->filterByProductSaleElementsId($saleElementsId)
            ->filterBySupplierId($supplierId)
            ->findOne();

        try {
            $linkData = self::merged($link, $data);

            // A row that says what the link already holds changes nothing: it is not counted as imported.
            if (null !== $link && self::holds($link, $linkData)) {
                return null;
            }

            (new SupplierLinkService(new EventDispatcher()))->attachOrUpdate($supplierId, $saleElementsId, $linkData);
        } catch (InvalidSupplierDataException $refusal) {
            return new TranslatableMessage('The row of the reference "%ref" is refused: %reason', ['%ref' => $reference, '%reason' => new TranslatableMessage($refusal->getMessage())]);
        }

        $this->changedSaleElements[$saleElementsId] = true;
        ++$this->importedRows;

        return null;
    }

    /**
     * The values of the link, with those of the columns the file carries.
     *
     * @param array<string, mixed> $data
     */
    private static function merged(?ProductSaleElementsSupplier $link, array $data): SupplierLinkData
    {
        $value = static fn (string $column, mixed $current): mixed => \array_key_exists($column, $data)
            ? (self::isEmpty($data[$column]) ? null : str_replace(',', '.', trim(self::cellText($data[$column]))))
            : $current;

        $supplierRef = \array_key_exists('supplier_ref', $data)
            ? (self::isEmpty($data['supplier_ref']) ? null : trim(self::cellText($data['supplier_ref'])))
            : $link?->getSupplierRef();
        $price = $value('price', $link?->getPrice());
        $packQuantity = $value('pack_quantity', $link?->getPackQuantity());
        $minimumQuantity = $value('minimum_quantity', $link?->getMinimumQuantity());
        $leadTimeDays = $value('lead_time_days', $link?->getLeadTimeDays());
        $doNotReorder = \array_key_exists('do_not_reorder', $data)
            ? \in_array(strtolower(trim(self::cellText($data['do_not_reorder']))), ['1', 'yes', 'true', 'oui'], true)
            : 1 === (int) $link?->getDoNotReorder();

        return new SupplierLinkData(
            supplierRef: $supplierRef,
            price: null === $price ? null : (string) $price,
            packQuantity: null === $packQuantity ? null : (float) $packQuantity,
            minimumQuantity: null === $minimumQuantity ? null : (float) $minimumQuantity,
            leadTimeDays: null === $leadTimeDays ? null : (int) $leadTimeDays,
            doNotReorder: $doNotReorder,
        );
    }

    private static function holds(ProductSaleElementsSupplier $link, SupplierLinkData $data): bool
    {
        $reference = null === $data->supplierRef ? null : trim($data->supplierRef);
        $price = SupplierAmount::normalize($data->price, 'price');

        return ('' === $reference ? null : $reference) === $link->getSupplierRef()
            && (null === $price ? null === $link->getPrice() : null !== $link->getPrice() && $price === number_format((float) $link->getPrice(), 6, '.', ''))
            && self::sameNumber($data->packQuantity, $link->getPackQuantity())
            && self::sameNumber($data->minimumQuantity, $link->getMinimumQuantity())
            && self::sameNumber(null === $data->leadTimeDays ? null : (float) $data->leadTimeDays, null === $link->getLeadTimeDays() ? null : (float) $link->getLeadTimeDays())
            && $data->doNotReorder === (1 === (int) $link->getDoNotReorder());
    }

    private static function sameNumber(?float $wanted, mixed $stored): bool
    {
        return null === $wanted ? null === $stored : null !== $stored && abs($wanted - (float) $stored) < 0.0000005;
    }

    private static function isEmpty(mixed $value): bool
    {
        return null === $value || '' === trim(self::cellText($value));
    }
}
