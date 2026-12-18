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

namespace Thelia\Tests\Integration\Domain\DataTransfer;

use Symfony\Component\Filesystem\Filesystem;
use Thelia\Domain\DataTransfer\Import\AbstractImport;
use Thelia\Domain\DataTransfer\Import\ExportFileImportInterface;
use Thelia\Model\ExportQuery;
use Thelia\Model\ImportQuery;
use Thelia\Model\Lang;
use Thelia\Test\IntegrationTestCase;
use Thelia\Tests\Integration\Domain\Purchasing\PurchasingFixtures;

/**
 * An import declares the export whose file it reads back: the declared export must exist and
 * give every column the import requires.
 */
final class ExportFileImportPairsTest extends IntegrationTestCase
{
    use PurchasingFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        // getDataJsonCache() writes its row cache there without creating it.
        (new Filesystem())->mkdir(THELIA_CACHE_DIR.'export');
    }

    public function testAFreshInstallDeclaresThePricesAndTheSupplierLinksPairs(): void
    {
        $corePairs = array_filter(
            $this->declaredPairs(),
            static fn (AbstractImport $import): bool => str_starts_with($import::class, 'Thelia\\'),
        );

        self::assertSame(
            [
                'thelia.import.price' => 'thelia.export.prices',
                'thelia.import.supplier_links' => 'thelia.export.supplier_links',
            ],
            array_map(static fn (ExportFileImportInterface $import): string => $import->exportRef(), $corePairs),
        );
    }

    public function testEveryDeclaredExportGivesTheColumnsItsImportRequires(): void
    {
        // A combination with a price and a supplier: each export of the core gives at least one row.
        $saleElements = $this->saleElements($this->createFixtureFactory());
        $this->link($this->supplier(), $saleElements[0], ['price' => '4.500000']);

        $pairs = $this->declaredPairs();
        self::assertNotSame([], $pairs);

        foreach ($pairs as $importRef => $import) {
            $export = ExportQuery::create()->findOneByRef($import->exportRef());
            self::assertNotNull($export, \sprintf('The import %s reads the export %s, which is not declared.', $importRef, $import->exportRef()));
            self::assertTrue($export->isHandlerAvailable(), \sprintf('The export %s read by the import %s cannot be loaded.', $import->exportRef(), $importRef));

            $handler = $export->getHandleClassInstance();
            $handler->setLang(Lang::getDefaultLanguage());

            $columns = null;
            foreach ($handler as $row) {
                $columns = array_keys($handler->applyOrderAndAliases($handler->beforeSerialize($row)));
                break;
            }

            self::assertNotNull($columns, \sprintf('The export %s gave no row: give it one in this test.', $import->exportRef()));
            self::assertSame(
                [],
                array_values(array_diff($import->getMandatoryColumns(), $columns)),
                \sprintf('The export %s lacks columns the import %s requires.', $import->exportRef(), $importRef),
            );
        }
    }

    /**
     * @return array<string, AbstractImport&ExportFileImportInterface> by import ref, the imports that read back an export
     */
    private function declaredPairs(): array
    {
        $pairs = [];

        foreach (ImportQuery::create()->orderByRef()->find() as $import) {
            $class = ltrim((string) $import->getHandleClass(), '\\');

            if ($import->isHandlerAvailable() && is_subclass_of($class, ExportFileImportInterface::class)) {
                /** @var AbstractImport&ExportFileImportInterface $handler */
                $handler = new $class();
                $pairs[(string) $import->getRef()] = $handler;
            }
        }

        ksort($pairs);

        return $pairs;
    }
}
