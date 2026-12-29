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
use Symfony\Component\Translation\TranslatableMessage;
use Thelia\Domain\DataTransfer\Export\AbstractExport;
use Thelia\Domain\DataTransfer\Export\Type\ProductPricesExport;
use Thelia\Domain\DataTransfer\Export\Type\ProductTaxedPricesExport;
use Thelia\Domain\DataTransfer\Import\Type\ProductPricesImport;
use Thelia\Model\Lang;
use Thelia\Model\LangQuery;
use Thelia\Model\ProductPrice;
use Thelia\Model\ProductPriceQuery;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\TaxRuleI18nQuery;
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

    /**
     * @param class-string<AbstractExport> $exportClass
     */
    #[DataProvider('priceExports')]
    public function testAPriceThatFollowsTheDefaultCurrencyIsExportedAsItIsSold(string $exportClass): void
    {
        [$combination] = $this->followedPrice();
        $line = $this->lineOf(new $exportClass(), $combination, 'XTS');

        // The tax rule of the fixtures is 20 %.
        $tax = ProductTaxedPricesExport::class === $exportClass ? 1.2 : 1.0;

        self::assertEqualsWithDelta(11.0 * $tax, (float) $line['price'], 0.000001);
        self::assertEqualsWithDelta(8.8 * $tax, (float) $line['promo_price'], 0.000001);
    }

    public function testALineLeftAsExportedKeepsFollowingTheDefaultCurrencyWhateverTheRateIsSince(): void
    {
        [$combination, $currency] = $this->followedPrice();
        $line = $this->lineOf(new ProductPricesExport(), $combination, 'XTS');
        $currency->setRate(1.3)->save($this->getPropelConnection());

        $this->import([$line]);

        self::assertEqualsWithDelta(13.0, $combination->getPricesByCurrency($currency)->getPrice(), 0.000001);
    }

    public function testALineLeftAsExportedKeepsFollowingWhenItsConvertedPriceEndsHalfwayBetweenTwoDecimals(): void
    {
        $combination = $this->combination();
        $this->storePrice($combination, $this->factory->currency(), '9.990018');
        $currency = $this->factory->currency(['code' => 'XTS', 'rate' => 1.25]);
        $this->storePrice($combination, $currency, '0.000000', '0.000000', true);
        $line = $this->lineOf(new ProductPricesExport(), $combination, 'XTS');
        self::assertSame('12.487523', $line['price'], 'Rounded up by the database, from 12.4875225.');
        // Rounded from a float, the same amount gives one or the other.
        $this->import([$line]);
        $line['price'] = '12.487522';

        $this->import([$line]);
        $currency->setRate(2.0)->save($this->getPropelConnection());

        self::assertEqualsWithDelta(19.980036, $combination->getPricesByCurrency($currency)->getPrice(), 0.000001);
    }

    public function testAPriceChangedOnTheLineOfACurrencyThatFollowsIsSold(): void
    {
        [$combination, $currency] = $this->followedPrice();
        $line = $this->lineOf(new ProductPricesExport(), $combination, 'XTS');
        $line['price'] = '15';

        $this->import([$line]);

        $sold = $combination->getPricesByCurrency($currency);
        self::assertSame(15.0, $sold->getPrice());
        self::assertEqualsWithDelta(8.8, $sold->getPromoPrice(), 0.000001);
    }

    public function testAnExportedPriceOfItsOwnIsImportedBackAsItIs(): void
    {
        $combination = $this->combination();
        $this->storePrice($combination, $this->factory->currency(), '8.325000', '4.165000');
        $line = $this->lineOf(new ProductPricesExport(), $combination, (string) $this->factory->currency()->getCode());

        self::assertNull($line['exchange_rate']);
        $this->import([['exchange_rate' => ''] + $line]);

        self::assertSame(['8.325000', '4.165000'], $this->storedPrices($combination));
    }

    public function testThePricesWithTaxAreExportedInALanguageTheTaxRuleHasNoTitleIn(): void
    {
        $taxRule = $this->factory->taxRule();
        TaxRuleI18nQuery::create()->filterById($taxRule->getId())->filterByLocale('fr_FR')->delete($this->getPropelConnection());
        $product = $this->factory->product($this->factory->category(), $taxRule, $this->factory->currency());
        $combination = $this->factory->productSaleElement($product);
        $this->storePrice($combination, $this->factory->currency(), '10.000000');

        $lines = $this->exportedLines(new ProductTaxedPricesExport(), $combination, LangQuery::create()->findOneByLocale('fr_FR'));

        self::assertCount(1, $lines);
        self::assertEqualsWithDelta(12.0, (float) $lines[0]['price'], 0.000001);
        self::assertSame($taxRule->getId(), (int) $lines[0]['tax_id']);
        self::assertNull($lines[0]['tax_title']);
    }

    public function testAProductWithoutTaxRuleDoesNotStopTheExportOfThePricesWithTax(): void
    {
        $combination = $this->combination();
        $this->storePrice($combination, $this->factory->currency(), '10.000000');
        $combination->getProduct()->setTaxRuleId(null)->save($this->getPropelConnection());

        $lines = $this->exportedLines(new ProductTaxedPricesExport(), $combination);

        self::assertEqualsWithDelta(10.0, (float) $lines[0]['price'], 0.000001);
    }

    public function testAPurchasePriceOfTheFileIsSaidNotToBeImportedOnce(): void
    {
        $combination = $this->combination();
        $this->storePrice($combination, $this->factory->currency(), '10.000000');
        $import = new ProductPricesImport();
        $row = ['id' => $combination->getId(), 'price' => '12', 'purchase_price' => ''];

        self::assertNull($import->importData($row));
        $notice = $import->importData(['purchase_price' => '6'] + $row);
        self::assertInstanceOf(TranslatableMessage::class, $notice);
        self::assertStringContainsString('purchase_price', $notice->getMessage());
        self::assertNull($import->importData(['purchase_price' => '6'] + $row));

        self::assertSame(3, $import->getImportedRows());
        self::assertSame('12.000000', $this->storedPrices($combination)[0]);
    }

    /**
     * @return array{ProductSaleElements, \Thelia\Model\Currency} a combination on sale, 10 then 8, and a currency at 1.1 its price follows
     */
    private function followedPrice(): array
    {
        $combination = $this->combination();
        $combination->setPromo(1)->save($this->getPropelConnection());
        $this->storePrice($combination, $this->factory->currency(), '10.000000', '8.000000');
        $currency = $this->factory->currency(['code' => 'XTS', 'rate' => 1.1]);
        $this->storePrice($combination, $currency, '0.000000', '0.000000', true);

        return [$combination, $currency];
    }

    /**
     * @return array<string, mixed>
     */
    private function lineOf(AbstractExport $export, ProductSaleElements $combination, string $currencyCode): array
    {
        foreach ($this->exportedLines($export, $combination) as $line) {
            if ($line['currency'] === $currencyCode) {
                return $line;
            }
        }

        self::fail('No line in '.$currencyCode);
    }

    private function combination(): ProductSaleElements
    {
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), $this->factory->currency());

        return $this->factory->productSaleElement($product);
    }

    private function storePrice(ProductSaleElements $combination, \Thelia\Model\Currency $currency, string $price, string $promoPrice = '0.000000', bool $followsDefault = false): void
    {
        $productPrice = ProductPriceQuery::create()
            ->filterByProductSaleElementsId($combination->getId())
            ->filterByCurrencyId($currency->getId())
            ->findOne($this->getPropelConnection()) ?? (new ProductPrice())
                ->setProductSaleElementsId($combination->getId())
                ->setCurrencyId($currency->getId());

        $productPrice->setPrice($price)->setPromoPrice($promoPrice)->setFromDefaultCurrency($followsDefault ? 1 : 0)->save($this->getPropelConnection());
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
    private function exportedLines(AbstractExport $export, ProductSaleElements $combination, ?Lang $lang = null): array
    {
        $english = Lang::getDefaultLanguage();
        self::assertSame('en_US', $english->getLocale(), 'The fixtures assume an English default language.');
        $export->setLang($lang ?? $english);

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
