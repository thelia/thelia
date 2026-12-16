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

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\File\File;
use Thelia\Domain\DataTransfer\ImportHandler;
use Thelia\Model\ImportQuery;
use Thelia\Model\Map\ProductSaleElementsTableMap;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Test\IntegrationTestCase;

/**
 * A spreadsheet saves a CSV file with a byte order mark ("CSV UTF-8") and, set to a
 * European locale, with semicolons. The import reads both, and says which line it
 * refused instead of skipping it.
 */
final class ImportCsvFormatTest extends IntegrationTestCase
{
    private ProductSaleElements $combination;
    private ProductSaleElements $other;

    protected function setUp(): void
    {
        parent::setUp();

        $factory = $this->createFixtureFactory();
        $product = $factory->product($factory->category(), $factory->taxRule(), $factory->currency());
        $this->combination = $factory->productSaleElement($product, ['quantity' => 5]);
        $this->other = $factory->productSaleElement($product, ['quantity' => 5]);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function readableFiles(): iterable
    {
        yield 'comma' => [',', ''];
        yield 'semicolon' => [';', ''];
        yield 'comma with a byte order mark' => [',', "\xEF\xBB\xBF"];
        yield 'semicolon with a byte order mark' => [';', "\xEF\xBB\xBF"];
    }

    #[DataProvider('readableFiles')]
    public function testTheFileIsReadWhateverItsSeparatorAndItsByteOrderMark(string $separator, string $bom): void
    {
        $errors = $this->import($bom."id{$separator}stock\n".$this->combination->getId()."{$separator}12\n".$this->other->getId()."{$separator}7\n\n");

        self::assertSame([], $errors);
        self::assertSame(12.0, $this->quantityOf($this->combination));
        self::assertSame(7.0, $this->quantityOf($this->other));
    }

    public function testAQuotedCellHoldingTheOtherSeparatorIsNotSplit(): void
    {
        $errors = $this->import("id;stock;ean\n".$this->combination->getId().";12;\"4006381333931,\"\n");

        self::assertCount(1, $errors, 'The comma belongs to the EAN cell, which is refused as a whole.');
        self::assertSame(5.0, $this->quantityOf($this->combination));
    }

    public function testALineWithTheWrongNumberOfCellsIsRefusedWithItsNumber(): void
    {
        $errors = $this->import("id,stock\n".$this->combination->getId().",12\n".$this->other->getId().",7,x\n");

        self::assertCount(1, $errors);
        self::assertStringContainsString('Line 3', $errors[0]);
        self::assertSame(12.0, $this->quantityOf($this->combination));
        self::assertSame(5.0, $this->quantityOf($this->other), 'The refused line writes nothing.');
    }

    public function testALineWithAMissingCellIsRefusedToo(): void
    {
        $errors = $this->import("id,stock\n".$this->combination->getId()."\n");

        self::assertCount(1, $errors);
        self::assertStringContainsString('Line 2', $errors[0]);
    }

    /**
     * @return list<string>
     */
    private function import(string $content): array
    {
        $path = sys_get_temp_dir().'/import-csv-format-'.uniqid('', true).'.csv';
        file_put_contents($path, $content);
        $import = ImportQuery::create()->findOneByRef('thelia.import.stock');
        self::assertNotNull($import);

        try {
            $event = $this->getService(ImportHandler::class)->import($import, new File($path));
        } finally {
            unlink($path);
        }

        return array_values($event->getErrors());
    }

    private function quantityOf(ProductSaleElements $combination): float
    {
        ProductSaleElementsTableMap::clearInstancePool();

        return (float) ProductSaleElementsQuery::create()->findPk($combination->getId())?->getQuantity();
    }
}
