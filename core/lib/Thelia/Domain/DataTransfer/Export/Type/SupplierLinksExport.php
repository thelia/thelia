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
use Propel\Runtime\Propel;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\DataTransfer\Export\JsonFileAbstractExport;
use Thelia\Domain\DataTransfer\Export\ResourceRestrictedExportInterface;
use Thelia\Domain\DataTransfer\Export\SpreadsheetFormulaGuard;

/**
 * The suppliers of every product sale element, one row per link, keyed by the reference of
 * the sale element and the id of the supplier: the file the supplier links import reads
 * back. It holds the purchase prices, so only an administrator who may see them gets it.
 */
class SupplierLinksExport extends JsonFileAbstractExport implements ResourceRestrictedExportInterface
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
        $statement = Propel::getConnection()->prepare('
            SELECT
                product_sale_elements.ref AS "ref",
                product.ref AS "product_ref",
                link.supplier_id AS "supplier_id",
                supplier.name AS "supplier",
                link.supplier_ref AS "supplier_ref",
                link.price AS "price",
                currency.code AS "currency",
                link.pack_quantity AS "pack_quantity",
                link.minimum_quantity AS "minimum_quantity",
                link.lead_time_days AS "lead_time_days",
                link.is_main AS "is_main",
                link.do_not_reorder AS "do_not_reorder"
            FROM product_sale_elements_supplier link
            INNER JOIN supplier ON supplier.id = link.supplier_id
            INNER JOIN currency ON currency.id = supplier.currency_id
            INNER JOIN product_sale_elements ON product_sale_elements.id = link.product_sale_elements_id
            INNER JOIN product ON product.id = product_sale_elements.product_id
            ORDER BY link.product_sale_elements_id, link.position, link.id
        ');
        $statement->execute();

        return $this->getDataJsonCache($statement, self::FILE_NAME);
    }
}
