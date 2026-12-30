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

use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Translation\TranslatableMessage;
use Thelia\Core\Event\ImportEvent;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Core\Security\SecurityContext;
use Thelia\Core\Serializer\Serializer\CSVSerializer;
use Thelia\Core\Translation\StoredMessage;
use Thelia\Domain\DataTransfer\Exception\JobRefusedException;
use Thelia\Domain\DataTransfer\Export\Type\SupplierLinksExport;
use Thelia\Domain\DataTransfer\Import\Type\SupplierLinksImport;
use Thelia\Domain\DataTransfer\ImportHandler;
use Thelia\Domain\Purchasing\Supplier\ImportedSupplierLinksAnnouncer;
use Thelia\Model\ImportJob;
use Thelia\Model\ImportQuery;
use Thelia\Model\Lang;
use Thelia\Model\LangQuery;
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

    public function testTheExportDoesNotHoldEveryLinkInMemory(): void
    {
        [$supplier, $sizes] = $this->tShirt();
        $productId = (int) $sizes[0]->getProductId();
        $connection = $this->getPropelConnection();
        $connection->exec('INSERT INTO product_sale_elements (product_id, ref, quantity) VALUES '.implode(', ', array_map(
            static fn (int $number): string => \sprintf("(%d, 'MANY-%d', 1)", $productId, $number),
            range(1, 2000),
        )));
        $connection->exec(\sprintf("INSERT INTO product_sale_elements_supplier (product_sale_elements_id, supplier_id, price) SELECT id, %d, 1.5 FROM product_sale_elements WHERE ref LIKE 'MANY-%%'", $supplier->getId()));

        $export = new SupplierLinksExport();
        $export->setLang(Lang::getDefaultLanguage());
        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $rows = 0;

        foreach ($export as $row) {
            $rows += (int) ($row['supplier_id'] ?? 0) === (int) $supplier->getId() ? 1 : 0;
        }

        self::assertSame(2003, $rows);
        self::assertLessThan(10_000_000, memory_get_peak_usage() - $before, 'The memory of the export does not follow the number of links.');
    }

    public function testExportingThenImportingTheSameFileChangesNothing(): void
    {
        [$supplier, $sizes] = $this->tShirt();
        $before = $this->linkValues($supplier);

        $import = $this->import();
        foreach ($this->exportedRows($supplier) as $row) {
            self::assertNull($import->importData($row));
        }

        self::assertSame($before, $this->linkValues($supplier));
        self::assertSame(0, $import->getImportedRows(), 'Rows that change nothing are not counted.');
        self::assertSame([], $import->changedSaleElementsIds());
        self::assertCount(3, $sizes);
    }

    public function testReferencesThatStartLikeAFormulaComeBackAsTheyWereExported(): void
    {
        [$supplier, $sizes] = $this->tShirt();
        $sizes[0]->setRef('-TS-'.$sizes[0]->getId())->save($this->getPropelConnection());

        foreach (['-A12', '=B7', "'quoted"] as $index => $supplierRef) {
            ProductSaleElementsSupplierQuery::create()->filterBySupplierId($supplier->getId())->filterByProductSaleElementsId($sizes[$index]->getId())->update(['SupplierRef' => $supplierRef]);
        }

        $before = $this->linkValues($supplier);
        $rows = $this->exportedRows($supplier);
        self::assertContains("'-A12", array_column($rows, 'supplier_ref'), 'the export keeps a spreadsheet from running the reference');
        self::assertContains("'-TS-".$sizes[0]->getId(), array_column($rows, 'ref'));

        $import = $this->import();
        foreach ($rows as $row) {
            self::assertNull($import->importData($row));
        }

        self::assertSame($before, $this->linkValues($supplier), 'the apostrophe of the export is taken off, the one of a reference kept');
        self::assertSame(0, $import->getImportedRows());
    }

    public function testChangingTwoPricesInTheFileChangesOnlyThoseTwo(): void
    {
        [$supplier, $sizes] = $this->tShirt();
        $before = $this->linkValues($supplier);
        $rows = $this->exportedRows($supplier);
        $rows[0]['price'] = '5.10';
        $rows[2]['price'] = '6,20';

        $import = $this->import();
        foreach ($rows as $row) {
            self::assertNull($import->importData($row));
        }

        $after = $this->linkValues($supplier);
        $expected = $before;
        $expected[$sizes[0]->getRef()]['price'] = '5.100000';
        $expected[$sizes[2]->getRef()]['price'] = '6.200000';
        self::assertSame($expected, $after);
        self::assertSame(2, $import->getImportedRows(), 'Only the two rows that changed are counted.');
        self::assertCount(2, $import->changedSaleElementsIds());
    }

    public function testAnUnknownReferenceIsRefusedWithItsReasonAndTheOtherRowsGoThrough(): void
    {
        [$supplier, $sizes] = $this->tShirt();
        $import = $this->import();

        $refusal = $import->importData(['ref' => 'NO-SUCH-REF', 'supplier_id' => $supplier->getId(), 'price' => '1']);
        $accepted = $import->importData(['ref' => $sizes[1]->getRef(), 'supplier_id' => $supplier->getId(), 'price' => '7']);

        self::assertInstanceOf(TranslatableMessage::class, $refusal);
        self::assertStringContainsString('NO-SUCH-REF', StoredMessage::translate($refusal));
        self::assertNull($accepted);
        self::assertSame('7.000000', $this->linkValues($supplier)[$sizes[1]->getRef()]['price']);
        self::assertSame([$sizes[1]->getId()], $import->changedSaleElementsIds());
    }

    public function testARowLinkingAnInactiveSupplierIsRefusedWithItsReason(): void
    {
        [, $sizes] = $this->tShirt();
        $inactive = $this->supplier(['name' => 'Asleep', 'active' => 0]);

        $refusal = $this->import()->importData(['ref' => $sizes[0]->getRef(), 'supplier_id' => $inactive->getId(), 'supplier_ref' => 'Z']);

        self::assertInstanceOf(TranslatableMessage::class, $refusal);
        self::assertStringContainsString('inactive supplier', StoredMessage::translate($refusal));
        self::assertSame(0, ProductSaleElementsSupplierQuery::create()->filterBySupplierId($inactive->getId())->count());
    }

    public function testAPriceThatIsNotANumberRefusesTheRow(): void
    {
        [$supplier, $sizes] = $this->tShirt();

        $refusal = $this->import()->importData(['ref' => $sizes[0]->getRef(), 'supplier_id' => $supplier->getId(), 'price' => 'cheap']);

        self::assertInstanceOf(TranslatableMessage::class, $refusal);
        self::assertStringContainsString('cheap', StoredMessage::translate($refusal));
    }

    public function testALeadTimeLongerThanTenYearsRefusesTheRow(): void
    {
        [$supplier, $sizes] = $this->tShirt();
        $before = $this->linkValues($supplier);

        $refusal = $this->import()->importData(['ref' => $sizes[0]->getRef(), 'supplier_id' => $supplier->getId(), 'lead_time_days' => '2000000000']);

        self::assertInstanceOf(TranslatableMessage::class, $refusal);
        self::assertStringContainsString('3650', StoredMessage::translate($refusal));
        self::assertSame($before, $this->linkValues($supplier));
    }

    public function testARowForASaleElementNotYetLinkedLinksIt(): void
    {
        [$supplier, $sizes] = $this->tShirt();
        $other = $this->supplier(['name' => 'Second']);

        self::assertNull($this->import()->importData(['ref' => $sizes[0]->getRef(), 'supplier_id' => $other->getId(), 'supplier_ref' => 'B-1', 'price' => '3']));

        $link = ProductSaleElementsSupplierQuery::create()->filterBySupplierId($other->getId())->findOneByProductSaleElementsId($sizes[0]->getId());
        self::assertSame('B-1', $link?->getSupplierRef());
        self::assertSame(0, (int) $link?->getIsMain());
    }

    public function testTheConsoleMayWriteThePrices(): void
    {
        [$supplier, $sizes] = $this->tShirt();
        $import = new SupplierLinksImport();
        $import->setAdmin(null);
        $this->announcer()->onImportBegin($this->event($import));

        self::assertNull($import->importData(['ref' => $sizes[0]->getRef(), 'supplier_id' => $supplier->getId(), 'price' => '9']));

        self::assertSame('9.000000', $this->linkValues($supplier)[$sizes[0]->getRef()]['price']);
    }

    public function testWithTheRightOnThePurchasePricesThePricesAreWritten(): void
    {
        [$supplier, $sizes] = $this->tShirt();
        $import = new SupplierLinksImport();
        $import->setAdmin($this->createFixtureFactory()->restrictedAdmin([AdminResources::PURCHASE_PRICE => [AccessManager::VIEW, AccessManager::UPDATE]]));
        $this->announcer()->onImportBegin($this->event($import));

        self::assertNull($import->importData(['ref' => $sizes[0]->getRef(), 'supplier_id' => $supplier->getId(), 'price' => '9']));

        self::assertSame('9.000000', $this->linkValues($supplier)[$sizes[0]->getRef()]['price']);
    }

    public function testWithoutTheRightOnThePurchasePricesThePricesOfTheFileAreIgnoredAndSaidOnce(): void
    {
        [$supplier, $sizes] = $this->tShirt();
        $before = $this->linkValues($supplier);
        $import = new SupplierLinksImport();
        // Seeing the prices is not writing them.
        $import->setAdmin($this->createFixtureFactory()->restrictedAdmin([AdminResources::SUPPLIER => [AccessManager::VIEW, AccessManager::UPDATE], AdminResources::PURCHASE_PRICE => [AccessManager::VIEW]]));
        $event = $this->event($import);
        $this->announcer()->onImportBegin($event);

        foreach ($sizes as $size) {
            self::assertNull($import->importData(['ref' => $size->getRef(), 'supplier_id' => $supplier->getId(), 'supplier_ref' => 'NEW', 'price' => '0.01']));
        }
        $event->setErrors([]);
        $this->announcer()->onImportFinished($event);

        $after = $this->linkValues($supplier);
        foreach ($sizes as $size) {
            self::assertSame($before[$size->getRef()]['price'], $after[$size->getRef()]['price'], 'The price of the file is never written.');
            self::assertSame('NEW', $after[$size->getRef()]['supplier_ref'], 'The other columns are.');
        }
        self::assertSame(3, $import->getImportedRows());
        self::assertCount(1, $event->getErrors(), 'One line for the file, not one per row.');
        self::assertStringContainsString('purchase prices', $event->getErrors()[0]);
    }

    public function testTheImportHandlerHandsTheAdministratorWhoLaunchedIt(): void
    {
        [$supplier, $sizes] = $this->tShirt();
        $before = $this->linkValues($supplier);
        $file = sys_get_temp_dir().'/supplier_links_'.uniqid('', false).'.csv';
        $rows = "ref,supplier_id,supplier_ref,price\n";
        foreach ($sizes as $size) {
            $rows .= $size->getRef().','.$supplier->getId().",HANDLED,0.01\n";
        }
        file_put_contents($file, $rows);
        $admin = $this->createFixtureFactory()->restrictedAdmin([AdminResources::SUPPLIER => [AccessManager::VIEW, AccessManager::UPDATE]]);

        try {
            /** @var ImportHandler $handler */
            $handler = $this->getService('thelia.import.handler');
            $event = $handler->import(ImportQuery::create()->findOneByRef('thelia.import.supplier_links') ?? throw new \LogicException('The import is not declared.'), new File($file), null, null, $admin);
        } finally {
            @unlink($file);
        }

        $after = $this->linkValues($supplier);
        self::assertSame('HANDLED', $after[$sizes[0]->getRef()]['supplier_ref']);
        self::assertSame($before[$sizes[0]->getRef()]['price'], $after[$sizes[0]->getRef()]['price']);
        self::assertCount(1, $event->getErrors());
    }

    public function testThePricesFollowTheSignedInAdministratorWhenTheCallerNamesNobody(): void
    {
        [$supplier, $sizes] = $this->tShirt();
        $before = $this->linkValues($supplier)[$sizes[0]->getRef()]['price'];
        $security = $this->getService(SecurityContext::class);
        $security->setAdminUser($this->createFixtureFactory()->restrictedAdmin([AdminResources::SUPPLIER => [AccessManager::VIEW, AccessManager::UPDATE]]));

        try {
            $import = new SupplierLinksImport();
            $this->announcer()->onImportBegin($this->event($import));
            self::assertNull($import->importData(['ref' => $sizes[0]->getRef(), 'supplier_id' => $supplier->getId(), 'price' => '9']));
        } finally {
            $security->clearAdminUser();
        }

        self::assertSame($before, $this->linkValues($supplier)[$sizes[0]->getRef()]['price']);
    }

    /**
     * The line saying the prices were left out is kept as a message with the refused rows,
     * and read in the language of whoever reads the result, not of the run.
     */
    public function testTheIgnoredPricesLineIsReadInTheLanguageOfTheReader(): void
    {
        [$supplier, $sizes] = $this->tShirt();
        $file = sys_get_temp_dir().'/supplier_links_'.uniqid('', false).'.csv';
        file_put_contents($file, "ref,supplier_id,supplier_ref,price\n".$sizes[0]->getRef().','.$supplier->getId().",HANDLED,0.01\nNO-SUCH-REF,".$supplier->getId().",X,1\n");
        $admin = $this->createFixtureFactory()->restrictedAdmin([AdminResources::SUPPLIER => [AccessManager::VIEW, AccessManager::UPDATE]]);
        $session = $this->getService(RequestStack::class)->getMainRequest()?->getSession();
        self::assertInstanceOf(Session::class, $session);
        $runLanguage = $session->getLang();
        $session->setLang(LangQuery::create()->findOneByLocale('fr_FR') ?? self::fail('The test shop has no French.'));

        try {
            /** @var ImportHandler $handler */
            $handler = $this->getService('thelia.import.handler');
            $event = $handler->import(ImportQuery::create()->findOneByRef('thelia.import.supplier_links') ?? throw new \LogicException('The import is not declared.'), new File($file), null, null, $admin);
        } finally {
            $session->setLang($runLanguage);
            @unlink($file);
        }

        $job = (new ImportJob())->setRowErrorList(array_values($event->getErrorMessages()));

        self::assertSame([
            'The product sale element reference "NO-SUCH-REF" does not exist',
            'The purchase prices of the file were not imported: writing them needs the right on the purchase prices. The other columns were.',
        ], $job->getRowErrorList('en_US'));
        self::assertSame([
            'La référence de déclinaison « NO-SUCH-REF » n\'existe pas',
            'Les prix d\'achat du fichier n\'ont pas été importés : les écrire demande le droit sur les prix d\'achat. Les autres colonnes l\'ont été.',
        ], $job->getRowErrorList('fr_FR'));
    }

    public function testWithoutTheRightToUpdateTheSuppliersTheImportIsRefusedBeforeItsFirstRow(): void
    {
        [$supplier, $sizes] = $this->tShirt();
        $before = $this->linkValues($supplier);
        $file = sys_get_temp_dir().'/supplier_links_'.uniqid('', false).'.csv';
        file_put_contents($file, "ref,supplier_id,supplier_ref\n".$sizes[0]->getRef().','.$supplier->getId().",REFUSED\n");
        $admin = $this->createFixtureFactory()->restrictedAdmin([AdminResources::IMPORT => [AccessManager::VIEW, AccessManager::UPDATE], AdminResources::SUPPLIER => [AccessManager::VIEW]]);

        try {
            /** @var ImportHandler $handler */
            $handler = $this->getService('thelia.import.handler');
            $handler->import(ImportQuery::create()->findOneByRef('thelia.import.supplier_links') ?? throw new \LogicException('The import is not declared.'), new File($file), null, null, $admin);
            self::fail('The import should be refused.');
        } catch (JobRefusedException $refusal) {
            self::assertStringContainsString(AdminResources::SUPPLIER, $refusal->getMessage());
        } finally {
            @unlink($file);
        }

        self::assertSame($before, $this->linkValues($supplier));
        self::assertSame(AdminResources::SUPPLIER, (new SupplierLinksImport())->requiredResource());
    }

    public function testAFileWithoutPricesSaysNothingAboutThem(): void
    {
        [$supplier, $sizes] = $this->tShirt();
        $import = new SupplierLinksImport();
        $import->setAdmin($this->createFixtureFactory()->restrictedAdmin([AdminResources::SUPPLIER => [AccessManager::VIEW]]));
        $event = $this->event($import);
        $this->announcer()->onImportBegin($event);

        self::assertNull($import->importData(['ref' => $sizes[0]->getRef(), 'supplier_id' => $supplier->getId(), 'supplier_ref' => 'X']));
        $event->setErrors([]);
        $this->announcer()->onImportFinished($event);

        self::assertSame([], $event->getErrors());
    }

    /**
     * An import as the console runs it: the prices may be written.
     */
    private function import(): SupplierLinksImport
    {
        $import = new SupplierLinksImport();
        $import->allowPrices(true);

        return $import;
    }

    private function announcer(): ImportedSupplierLinksAnnouncer
    {
        return new ImportedSupplierLinksAnnouncer(new EventDispatcher(), $this->getService(SecurityContext::class));
    }

    private function event(SupplierLinksImport $import): ImportEvent
    {
        return new ImportEvent($import, new CSVSerializer());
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
