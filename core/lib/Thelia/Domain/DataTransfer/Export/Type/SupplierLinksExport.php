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
use Thelia\Domain\DataTransfer\Export\ArrayAbstractExport;
use Thelia\Domain\DataTransfer\Export\ResourceRestrictedExportInterface;
use Thelia\Domain\DataTransfer\Export\SpreadsheetFormulaGuard;
use Thelia\Model\Map\ProductSaleElementsTableMap;
use Thelia\Model\Map\SupplierTableMap;
use Thelia\Model\ProductSaleElementsSupplierQuery;

/**
 * The suppliers of every product sale element, one row per link, keyed by the reference of
 * the sale element and the id of the supplier: the file the supplier links import reads
 * back. It holds the purchase prices, so only an administrator who may see them gets it.
 */
class SupplierLinksExport extends ArrayAbstractExport implements ResourceRestrictedExportInterface
{
    public const FILE_NAME = 'supplier_links';

    protected array $orderAndAliases = [
        'ref' => 'ref',
        'product_ref' => 'product_ref',
        'supplier_id' => 'supplier_id',
        'supplier' => 'supplier',
        'supplier_ref' => 'supplier_ref',
        'price' => 'price',
        'currency' => 'currency',
        'pack_quantity' => 'pack_quantity',
        'minimum_quantity' => 'minimum_quantity',
        'lead_time_days' => 'lead_time_days',
        'is_main' => 'is_main',
        'do_not_reorder' => 'do_not_reorder',
    ];

    public function requiredResource(): string
    {
        return AdminResources::PURCHASE_PRICE;
    }

    public function beforeSerialize(array $data): array
    {
        // References and names are typed by people: a value that starts like a formula is not run by a spreadsheet.
        return SpreadsheetFormulaGuard::neutralizeColumns(parent::beforeSerialize($data), ['ref', 'product_ref', 'supplier', 'supplier_ref']);
    }

    protected function getData(): array|string|ModelCriteria
    {
        $links = ProductSaleElementsSupplierQuery::create()
            ->joinWith(SupplierTableMap::getTableMap()->getPhpName())
            ->joinWith('Supplier.Currency')
            ->joinWith(ProductSaleElementsTableMap::getTableMap()->getPhpName())
            ->joinWith('ProductSaleElements.Product')
            ->orderByProductSaleElementsId()
            ->orderByPosition()
            ->orderById()
            ->find();

        $rows = [];

        foreach ($links as $link) {
            $saleElements = $link->getProductSaleElements();
            $supplier = $link->getSupplier();

            $rows[] = [
                'ref' => $saleElements?->getRef(),
                'product_ref' => $saleElements?->getProduct()?->getRef(),
                'supplier_id' => $link->getSupplierId(),
                'supplier' => $supplier?->getName(),
                'supplier_ref' => $link->getSupplierRef(),
                'price' => $link->getPrice(),
                'currency' => $supplier?->getCurrency()?->getCode(),
                'pack_quantity' => $link->getPackQuantity(),
                'minimum_quantity' => $link->getMinimumQuantity(),
                'lead_time_days' => $link->getLeadTimeDays(),
                'is_main' => (int) $link->getIsMain(),
                'do_not_reorder' => (int) $link->getDoNotReorder(),
            ];
        }

        return $rows;
    }
}
