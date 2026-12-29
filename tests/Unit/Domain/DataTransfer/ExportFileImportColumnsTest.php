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

namespace Thelia\Tests\Unit\Domain\DataTransfer;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Thelia\Domain\DataTransfer\Export\AbstractExport;
use Thelia\Domain\DataTransfer\Import\AbstractImport;
use Thelia\Domain\DataTransfer\Import\ExportFileImportInterface;

/**
 * An import of the core that reads back the file of an export names an export declared by the
 * core, whose columns cover every column the import requires. Read from the declarations and the
 * classes alone: no database.
 */
final class ExportFileImportColumnsTest extends TestCase
{
    private const RESOURCES = __DIR__.'/../../../../core/lib/Thelia/Config/Resources/';

    public function testTheCoreDeclaresThePricesAndTheSupplierLinksPairs(): void
    {
        self::assertSame(
            [
                'thelia.import.price' => 'thelia.export.prices',
                'thelia.import.supplier_links' => 'thelia.export.supplier_links',
            ],
            array_map(static fn (array $pair): string => $pair[0]->exportRef(), self::pairs()),
        );
    }

    #[DataProvider('pairs')]
    public function testTheExportGivesEveryColumnTheImportRequires(AbstractImport&ExportFileImportInterface $import, ?string $exportClass): void
    {
        self::assertNotNull($exportClass, \sprintf('%s reads the export %s, which the core does not declare.', $import::class, $import->exportRef()));
        self::assertTrue(is_subclass_of($exportClass, AbstractExport::class), \sprintf('The export %s is not an export.', $import->exportRef()));

        self::assertSame(
            [],
            array_values(array_diff($import->getMandatoryColumns(), self::columnsOf($exportClass))),
            \sprintf('The export %s lacks columns %s requires.', $import->exportRef(), $import::class),
        );
    }

    /**
     * @return array<string, array{AbstractImport&ExportFileImportInterface, ?string}> by import ref: the import, the class of the export it reads
     */
    public static function pairs(): array
    {
        $exportClasses = self::declaredClasses('export.xml', 'export');
        $pairs = [];

        foreach (self::declaredClasses('import.xml', 'import') as $ref => $class) {
            if (!is_subclass_of($class, ExportFileImportInterface::class)) {
                continue;
            }

            /** @var AbstractImport&ExportFileImportInterface $import */
            $import = new $class();
            $pairs[$ref] = [$import, $exportClasses[$import->exportRef()] ?? null];
        }

        ksort($pairs);

        return $pairs;
    }

    /**
     * The columns of the file, as the export names them before any translation.
     *
     * @param class-string<AbstractExport> $exportClass
     *
     * @return list<string>
     */
    private static function columnsOf(string $exportClass): array
    {
        $orderAndAliases = (new \ReflectionProperty($exportClass, 'orderAndAliases'))->getDefaultValue();

        return array_values(array_map(strval(...), $orderAndAliases));
    }

    /**
     * @return array<string, string> class by id of the imports or exports a file of the core declares
     */
    private static function declaredClasses(string $file, string $element): array
    {
        $xml = simplexml_load_file(self::RESOURCES.$file);
        self::assertNotFalse($xml);
        $xml->registerXPathNamespace('config', 'http://thelia.net/schema/dic/config');

        $classes = [];
        foreach ($xml->xpath('//config:'.$element) ?: [] as $node) {
            $classes[(string) $node['id']] = ltrim((string) $node['class'], '\\');
        }

        return $classes;
    }
}
