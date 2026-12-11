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

namespace Thelia\Tests\Integration\Domain\Purchasing;

use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\DataTransfer\Export\Type\SupplierLinksExport;
use Thelia\Domain\DataTransfer\Import\Type\SupplierLinksImport;
use Thelia\Model\Lang;
use Thelia\Model\Map\ProductSaleElementsSupplierTableMap;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsSupplierQuery;
use Thelia\Model\Supplier;
use Thelia\Test\IntegrationTestCase;

final class SupplierLinksDataTransferTest extends IntegrationTestCase
{
    use PurchasingFixtures;

    public function testTheExportNeedsTheRightOnThePurchasePrices(): void
    {
        self::assertSame(AdminResources::PURCHASE_PRICE, (new SupplierLinksExport())->requiredResource());
    }

    public function testExportingThenImportingTheSameFileChangesNothing(): void
    {
        [$supplier, $sizes] = $this->tShirt();
        $before = $this->linkValues($supplier);

        $import = new SupplierLinksImport();
        foreach ($this->exportedRows($supplier) as $row) {
            self::assertNull($import->importData($row));
        }

        self::assertSame($before, $this->linkValues($supplier));
        self::assertSame(3, $import->getImportedRows());
        self::assertCount(3, $import->changedSaleElementsIds());
        self::assertCount(3, $sizes);
    }

    public function testChangingTwoPricesInTheFileChangesOnlyThoseTwo(): void
    {
        [$supplier, $sizes] = $this->tShirt();
        $before = $this->linkValues($supplier);
        $rows = $this->exportedRows($supplier);
        $rows[0]['price'] = '5.10';
        $rows[2]['price'] = '6,20';

        $import = new SupplierLinksImport();
        foreach ($rows as $row) {
            self::assertNull($import->importData($row));
        }

        $after = $this->linkValues($supplier);
        $expected = $before;
        $expected[$sizes[0]->getRef()]['price'] = '5.100000';
        $expected[$sizes[2]->getRef()]['price'] = '6.200000';
        self::assertSame($expected, $after);
    }

    public function testAnUnknownReferenceIsRefusedWithItsReasonAndTheOtherRowsGoThrough(): void
    {
        [$supplier, $sizes] = $this->tShirt();
        $import = new SupplierLinksImport();

        $refusal = $import->importData(['ref' => 'NO-SUCH-REF', 'supplier_id' => $supplier->getId(), 'price' => '1']);
        $accepted = $import->importData(['ref' => $sizes[1]->getRef(), 'supplier_id' => $supplier->getId(), 'price' => '7']);

        self::assertNotNull($refusal);
        self::assertStringContainsString('NO-SUCH-REF', $refusal);
        self::assertNull($accepted);
        self::assertSame('7.000000', $this->linkValues($supplier)[$sizes[1]->getRef()]['price']);
        self::assertSame([$sizes[1]->getId()], $import->changedSaleElementsIds());
    }

    public function testAPriceThatIsNotANumberRefusesTheRow(): void
    {
        [$supplier, $sizes] = $this->tShirt();

        $refusal = (new SupplierLinksImport())->importData(['ref' => $sizes[0]->getRef(), 'supplier_id' => $supplier->getId(), 'price' => 'cheap']);

        self::assertNotNull($refusal);
        self::assertStringContainsString('cheap', $refusal);
    }

    public function testARowForASaleElementNotYetLinkedLinksIt(): void
    {
        [$supplier, $sizes] = $this->tShirt();
        $other = $this->supplier(['name' => 'Second']);

        self::assertNull((new SupplierLinksImport())->importData(['ref' => $sizes[0]->getRef(), 'supplier_id' => $other->getId(), 'supplier_ref' => 'B-1', 'price' => '3']));

        $link = ProductSaleElementsSupplierQuery::create()->filterBySupplierId($other->getId())->findOneByProductSaleElementsId($sizes[0]->getId());
        self::assertSame('B-1', $link?->getSupplierRef());
        self::assertSame(0, (int) $link?->getIsMain());
    }

    /**
     * @return array{Supplier, list<ProductSaleElements>}
     */
    private function tShirt(): array
    {
        $sizes = $this->saleElements($this->createFixtureFactory(), 3);
        $supplier = $this->supplier(['name' => 'Martin']);

        foreach ($sizes as $index => $size) {
            $this->link($supplier, $size, ['price' => \sprintf('%d.500000', $index + 4), 'isMain' => 1, 'leadTimeDays' => $index]);
        }

        ProductSaleElementsSupplierQuery::create()->filterBySupplierId($supplier->getId())->update(['SupplierRef' => 'TS', 'PackQuantity' => 6]);
        ProductSaleElementsSupplierTableMap::clearInstancePool();

        return [$supplier, $sizes];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function exportedRows(Supplier $supplier): array
    {
        $export = new SupplierLinksExport();
        $export->setLang(Lang::getDefaultLanguage());

        $rows = [];
        foreach ($export as $row) {
            $row = $export->applyOrderAndAliases($export->beforeSerialize($row));

            if ((int) $row['supplier_id'] === (int) $supplier->getId()) {
                // A spreadsheet gives every cell back as text.
                $rows[] = array_map(static fn (mixed $value): string => (string) $value, $row);
            }
        }

        return $rows;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function linkValues(Supplier $supplier): array
    {
        ProductSaleElementsSupplierTableMap::clearInstancePool();
        $values = [];

        foreach (ProductSaleElementsSupplierQuery::create()->filterBySupplierId($supplier->getId())->joinWithProductSaleElements()->find() as $link) {
            $values[(string) $link->getProductSaleElements()?->getRef()] = [
                'supplier_ref' => $link->getSupplierRef(),
                'price' => $link->getPrice(),
                'pack_quantity' => $link->getPackQuantity(),
                'minimum_quantity' => $link->getMinimumQuantity(),
                'lead_time_days' => $link->getLeadTimeDays(),
                'is_main' => $link->getIsMain(),
                'do_not_reorder' => $link->getDoNotReorder(),
            ];
        }

        ksort($values);

        return $values;
    }
}
