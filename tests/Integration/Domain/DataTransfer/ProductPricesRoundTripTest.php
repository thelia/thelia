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
use Symfony\Component\Filesystem\Filesystem;
use Thelia\Domain\DataTransfer\Export\AbstractExport;
use Thelia\Domain\DataTransfer\Export\Type\ProductPricesExport;
use Thelia\Domain\DataTransfer\Export\Type\ProductTaxedPricesExport;
use Thelia\Domain\DataTransfer\Import\Type\ProductPricesImport;
use Thelia\Model\Lang;
use Thelia\Model\ProductPrice;
use Thelia\Model\ProductPriceQuery;
use Thelia\Model\ProductSaleElements;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;

/**
 * The prices export is the file the prices import reads back: one line per combination and
 * currency, and a line left as exported changes no price.
 */
final class ProductPricesRoundTripTest extends IntegrationTestCase
{
    private FixtureFactory $factory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->factory = $this->createFixtureFactory();

        // getDataJsonCache() writes its row cache there without creating it.
        (new Filesystem())->mkdir(THELIA_CACHE_DIR.'export');
    }

    /**
     * @param class-string<AbstractExport> $exportClass
     */
    #[DataProvider('priceExports')]
    public function testACombinationWithSeveralAttributesIsOneLinePerCurrency(string $exportClass): void
    {
        $combination = $this->combination();
        $this->storePrice($combination, $this->factory->currency(), '10.000000');
        $this->storePrice($combination, $this->factory->currency(['code' => 'XTS']), '11.000000');

        // Linked in the reverse of their position, which gives the order of the titles.
        $second = $this->factory->attributeCombination($combination, $this->factory->attributeAv($this->factory->attribute(), ['title' => 'Large']));
        $first = $this->factory->attributeCombination($combination, $this->factory->attributeAv($this->factory->attribute(), ['title' => 'Red']));
        $first->setPosition(1)->save($this->getPropelConnection());
        $second->setPosition(2)->save($this->getPropelConnection());

        $lines = $this->exportedLines(new $exportClass(), $combination);

        self::assertCount(2, $lines, 'One line per currency, whatever the number of attributes.');
        self::assertSame(['Red, Large', 'Red, Large'], array_column($lines, 'attributes'));
    }

    /**
     * @return iterable<string, array{class-string<AbstractExport>}>
     */
    public static function priceExports(): iterable
    {
        yield 'prices without tax' => [ProductPricesExport::class];
        yield 'prices with tax' => [ProductTaxedPricesExport::class];
    }

    public function testAPriceChangedOnTheLineOfACombinationWithTwoAttributesIsStored(): void
    {
        $combination = $this->combination();
        $this->factory->attributeCombination($combination, $this->factory->attributeAv($this->factory->attribute()));
        $this->factory->attributeCombination($combination, $this->factory->attributeAv($this->factory->attribute()));
        $this->storePrice($combination, $this->factory->currency(), '10.000000');

        $lines = $this->exportedLines(new ProductPricesExport(), $combination);
        self::assertNotSame([], $lines);
        $lines[0]['price'] = '12.50';
        $this->import($lines);

        self::assertSame('12.500000', $this->storedPrices($combination)[0]);
    }

    public function testALineLeftAsExportedKeepsTheDecimalsOfItsPrices(): void
    {
        $combination = $this->combination();
        // 8.325 with a 20 % tax is sold 9.99: rounded to 8.33, it would be sold 10.00.
        $this->storePrice($combination, $this->factory->currency(), '8.325000', '4.165000');

        $this->import($this->exportedLines(new ProductPricesExport(), $combination));

        self::assertSame(['8.325000', '4.165000'], $this->storedPrices($combination));
    }

    private function combination(): ProductSaleElements
    {
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), $this->factory->currency());

        return $this->factory->productSaleElement($product);
    }

    private function storePrice(ProductSaleElements $combination, \Thelia\Model\Currency $currency, string $price, string $promoPrice = '0.000000'): void
    {
        $productPrice = ProductPriceQuery::create()
            ->filterByProductSaleElementsId($combination->getId())
            ->filterByCurrencyId($currency->getId())
            ->findOne($this->getPropelConnection()) ?? (new ProductPrice())
                ->setProductSaleElementsId($combination->getId())
                ->setCurrencyId($currency->getId());

        $productPrice->setPrice($price)->setPromoPrice($promoPrice)->save($this->getPropelConnection());
    }

    /**
     * @return array{string, string} price and promo price in the default currency of the factory
     */
    private function storedPrices(ProductSaleElements $combination): array
    {
        $price = ProductPriceQuery::create()
            ->filterByProductSaleElementsId($combination->getId())
            ->filterByCurrencyId($this->factory->currency()->getId())
            ->findOne($this->getPropelConnection());
        self::assertNotNull($price);
        $price->reload(false, $this->getPropelConnection());

        return [
            number_format((float) $price->getPrice(), 6, '.', ''),
            number_format((float) $price->getPromoPrice(), 6, '.', ''),
        ];
    }

    /**
     * @return list<array<string, mixed>> the lines of an export for one combination, as its file gives them
     */
    private function exportedLines(AbstractExport $export, ProductSaleElements $combination): array
    {
        $english = Lang::getDefaultLanguage();
        self::assertSame('en_US', $english->getLocale(), 'The fixtures assume an English default language.');
        $export->setLang($english);

        $lines = [];
        foreach ($export as $row) {
            $line = $export->applyOrderAndAliases($export->beforeSerialize($row));
            if ((int) ($line['id'] ?? 0) === $combination->getId()) {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    /**
     * @param list<array<string, mixed>> $lines
     */
    private function import(array $lines): void
    {
        $import = new ProductPricesImport();
        $import->setLang(Lang::getDefaultLanguage());

        foreach ($lines as $line) {
            self::assertNull($import->importData($line));
        }
    }
}
