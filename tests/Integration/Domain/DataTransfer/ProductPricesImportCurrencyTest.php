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
use Symfony\Component\Translation\TranslatableMessage;
use Thelia\Core\Translation\StoredMessage;
use Thelia\Domain\DataTransfer\Import\Type\ProductPricesImport;
use Thelia\Model\Currency;
use Thelia\Model\Map\ProductPriceTableMap;
use Thelia\Model\Map\ProductSaleElementsTableMap;
use Thelia\Model\ProductPrice;
use Thelia\Model\ProductPriceQuery;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Test\IntegrationTestCase;

/**
 * The price import writes in the currency its row names. A code the shop does not have
 * refuses the row instead of writing the price in the default currency, and the promo
 * flag is switched only by a value that says so.
 */
final class ProductPricesImportCurrencyTest extends IntegrationTestCase
{
    private ProductSaleElements $combination;

    protected function setUp(): void
    {
        parent::setUp();

        $factory = $this->createFixtureFactory();
        $product = $factory->product($factory->category(), $factory->taxRule(), $factory->currency());
        $this->combination = $factory->productSaleElement($product, ['quantity' => 5]);

        $this->import(['price' => '10', 'promo' => '1']);
    }

    public function testAnUnknownCurrencyRefusesTheRowAndChangesNoPrice(): void
    {
        $error = $this->import(['price' => '99', 'currency' => 'USDD']);

        self::assertNotNull($error);
        self::assertStringContainsString('USDD', $error);
        self::assertSame(10.0, $this->defaultCurrencyPrice());
    }

    #[DataProvider('absentCurrencies')]
    public function testAnAbsentOrEmptyCurrencyKeepsTheDefaultCurrency(mixed $currency): void
    {
        self::assertNull($this->import(['price' => '99', 'currency' => $currency]));
        self::assertSame(99.0, $this->defaultCurrencyPrice());
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function absentCurrencies(): iterable
    {
        yield 'empty cell' => [''];
        yield 'blank cell' => ['  '];
        yield 'null' => [null];
    }

    public function testAKnownCurrencyIsWrittenInThatCurrencyOnly(): void
    {
        $other = $this->createFixtureFactory()->currency(['code' => 'ZZQ', 'symbol' => 'Q', 'rate' => 2.0]);

        self::assertNull($this->import(['price' => '55', 'currency' => 'ZZQ']));

        $written = ProductPriceQuery::create()
            ->filterByProductSaleElementsId($this->combination->getId())
            ->findOneByCurrencyId($other->getId());

        self::assertNotNull($written);
        self::assertSame(55.0, (float) $written->getPrice());
        self::assertSame(10.0, $this->defaultCurrencyPrice());
    }

    public function testAPriceImportedInAnotherCurrencyAlsoPricesACombinationWithNoneInTheDefaultOne(): void
    {
        $other = $this->createFixtureFactory()->currency(['code' => 'ZZQ', 'symbol' => 'Q', 'rate' => 2.0]);
        ProductPriceQuery::create()->filterByProductSaleElementsId($this->combination->getId())->delete();

        self::assertNull($this->import(['price' => '55', 'currency' => 'ZZQ']));

        self::assertSame(55.0, (float) $this->priceIn($other)->getPrice());
        self::assertSame(27.5, $this->defaultCurrencyPrice());
    }

    public function testAPriceGivenInAnotherCurrencyIsTheOneSoldAndNoLongerTheConvertedOne(): void
    {
        $other = $this->createFixtureFactory()->currency(['code' => 'ZZQ', 'symbol' => 'Q', 'rate' => 2.0]);

        self::assertNull($this->import(['price' => '55', 'currency' => 'ZZQ']));
        self::assertSame(55.0, $this->soldPrice($other), 'A currency without a price yet.');

        $this->follow($other, '20.000000');
        self::assertSame(20.0, $this->soldPrice($other), 'Converted from the default currency.');

        self::assertNull($this->import(['price' => '20', 'currency' => 'ZZQ']));
        self::assertSame(1, (int) $this->priceIn($other)->getFromDefaultCurrency(), 'A line left as exported keeps following the default currency.');

        self::assertNull($this->import(['price' => '33', 'currency' => 'ZZQ']));
        self::assertSame(33.0, $this->soldPrice($other));

        $this->follow($other, '33.000000');
        self::assertNull($this->import(['price' => '33', 'promo_price' => '30', 'currency' => 'ZZQ']));
        self::assertSame(0, (int) $this->priceIn($other)->getFromDefaultCurrency(), 'A promo price of its own counts as well.');
    }

    /**
     * @param array<string, string> $row
     */
    #[DataProvider('rowsWithoutAPromoPriceOfTheirOwn')]
    public function testAProductOnSaleIsNeverSoldAtZeroInTheImportedCurrency(array $row, bool $withStoredPrice): void
    {
        $other = $this->createFixtureFactory()->currency(['code' => 'ZZQ', 'symbol' => 'Q', 'rate' => 2.0]);
        self::assertNull($this->import(['price' => '10', 'promo_price' => '8', 'promo' => '1']));

        if ($withStoredPrice) {
            $this->storeFollowing($other);
        }

        self::assertNull($this->import(['price' => '25', 'currency' => 'ZZQ'] + $row));

        self::assertSame(25.0, $this->soldPrice($other));
        self::assertSame(16.0, $this->soldPromoPrice($other), 'The promo price the file does not give is the converted one.');
    }

    /**
     * @return iterable<string, array{array<string, string>, bool}>
     */
    public static function rowsWithoutAPromoPriceOfTheirOwn(): iterable
    {
        yield 'no promo price, the price followed the default currency' => [[], true];
        yield 'no promo price, no price in the currency' => [[], false];
        yield 'the zero stored by a price that follows' => [['promo_price' => '0.000000', 'promo' => '1'], true];
    }

    /**
     * @param array<string, string> $row
     */
    #[DataProvider('rowsWithoutAPromoPriceInTheDefaultCurrency')]
    public function testAProductPutOnSaleIsNeverSoldAtZeroInTheDefaultCurrency(array $row, ?string $storedPromoPrice): void
    {
        $default = $this->createFixtureFactory()->currency();
        $this->reloaded()->setPromo(0)->save();
        $stored = $this->priceIn($default);
        null === $storedPromoPrice ? $stored->delete() : $stored->setPromoPrice($storedPromoPrice)->save();

        self::assertNull($this->import(['price' => '12', 'promo' => '1'] + $row));

        self::assertTrue((bool) $this->reloaded()->getPromo());
        self::assertSame(12.0, $this->soldPromoPrice($default));
    }

    /**
     * @return iterable<string, array{array<string, string>, string|null}>
     */
    public static function rowsWithoutAPromoPriceInTheDefaultCurrency(): iterable
    {
        yield 'no promo price, none stored' => [[], '0.000000'];
        yield 'no promo price, no price stored' => [[], null];
        yield 'zero, none stored' => [['promo_price' => '0.000000'], '0.000000'];
        yield 'zero, a promo price stored' => [['promo_price' => '0'], '8.000000'];
        yield 'zero, no price stored' => [['promo_price' => '0'], null];
    }

    public function testACombinationGivenAwayByAnOperationStaysSoWhenItsExportedLineIsImported(): void
    {
        $default = $this->createFixtureFactory()->currency();
        $this->reloaded()->setPromo(1)->save();
        $this->priceIn($default)->setPromoPrice('0.000000')->save();

        self::assertNull($this->import(['price' => '10.000000', 'promo_price' => '0.000000', 'promo' => '1']));

        self::assertSame(0.0, $this->soldPromoPrice($default));
    }

    public function testACombinationNotOnSaleKeepsItsStoredZeroWhenItsExportedLineIsImported(): void
    {
        $default = $this->createFixtureFactory()->currency();
        $this->reloaded()->setPromo(0)->save();
        $this->priceIn($default)->setPromoPrice('0.000000')->save();

        self::assertNull($this->import(['price' => '10.000000', 'promo_price' => '0.000000', 'promo' => '0']));

        self::assertSame(0.0, (float) $this->priceIn($default)->getPromoPrice());
    }

    /**
     * The row of the first currency puts the combination on sale: the one of the second must not
     * take it for a combination that was already given away.
     */
    public function testACombinationPutOnSaleInTwoCurrenciesIsSoldAtZeroInNeither(): void
    {
        $default = $this->createFixtureFactory()->currency();
        $other = $this->createFixtureFactory()->currency(['code' => 'ZZQ', 'symbol' => 'Q', 'rate' => 2.0]);
        $this->reloaded()->setPromo(0)->save();
        $this->importInOneFile([['price' => '24', 'currency' => 'ZZQ', 'promo' => '0']]);
        $this->priceIn($default)->setPromoPrice('0.000000')->save();
        $this->priceIn($other)->setPromoPrice('0.000000')->save();

        $this->importInOneFile([
            ['price' => '12', 'promo_price' => '0', 'promo' => '1'],
            ['price' => '24', 'promo_price' => '0', 'promo' => '1', 'currency' => 'ZZQ'],
        ]);

        self::assertSame([12.0, 24.0], [$this->soldPromoPrice($default), $this->soldPromoPrice($other)]);
    }

    public function testAPromoPriceAloneKeepsTheConvertedPrice(): void
    {
        $other = $this->createFixtureFactory()->currency(['code' => 'ZZQ', 'symbol' => 'Q', 'rate' => 2.0]);
        self::assertNull($this->import(['price' => '10', 'promo_price' => '8']));
        $this->storeFollowing($other);

        self::assertNull($this->import(['price' => '0.000000', 'promo_price' => '15', 'currency' => 'ZZQ']));

        self::assertSame(20.0, $this->soldPrice($other));
        self::assertSame(15.0, $this->soldPromoPrice($other));
    }

    public function testAPriceStoredWithoutEffectByAnEarlierImportIsSoldOnceImportedAgain(): void
    {
        $other = $this->createFixtureFactory()->currency(['code' => 'ZZQ', 'symbol' => 'Q', 'rate' => 2.0]);
        $this->storeFollowing($other);
        $this->follow($other, '33.000000');
        self::assertSame(20.0, $this->soldPrice($other));

        self::assertNull($this->import(['price' => '33', 'currency' => 'ZZQ']));

        self::assertSame(33.0, $this->soldPrice($other));
    }

    public function testAPriceRaisedInTheDefaultCurrencyIsStillFollowedByTheLinesLeftAsTheyWere(): void
    {
        $other = $this->createFixtureFactory()->currency(['code' => 'ZZQ', 'symbol' => 'Q', 'rate' => 2.0]);
        $this->storeFollowing($other);

        $this->importInOneFile([['price' => '12'], ['price' => '20', 'currency' => 'ZZQ', 'exchange_rate' => '2']]);

        self::assertSame(24.0, $this->soldPrice($other));
    }

    public function testAPriceGivenWithoutARateIsSoldAsGivenWhenTheSameFileRaisesTheDefaultOne(): void
    {
        $other = $this->createFixtureFactory()->currency(['code' => 'ZZQ', 'symbol' => 'Q', 'rate' => 2.0]);
        $this->storeFollowing($other);

        $this->importInOneFile([['price' => '12'], ['price' => '20', 'currency' => 'ZZQ']]);

        self::assertSame(20.0, $this->soldPrice($other));
        self::assertSame(12.0, $this->defaultCurrencyPrice());
    }

    /**
     * @param list<array<string, string>> $rows
     */
    private function importInOneFile(array $rows): void
    {
        $import = new ProductPricesImport();

        foreach ($rows as $row) {
            self::assertNull($import->importData(['id' => $this->combination->getId()] + $row));
        }
    }

    #[DataProvider('promoSwitches')]
    public function testAPromoFlagThatSaysYesOrNoIsApplied(mixed $cell, bool $expected): void
    {
        self::assertNull($this->import(['price' => '10', 'promo' => $cell]));
        self::assertSame($expected, (bool) $this->reloaded()->getPromo());
    }

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function promoSwitches(): iterable
    {
        yield 'zero' => ['0', false];
        yield 'one' => ['1', true];
        yield 'int zero' => [0, false];
        yield 'int one' => [1, true];
        yield 'false' => ['false', false];
        yield 'true' => ['true', true];
    }

    #[DataProvider('promoRefused')]
    public function testAPromoFlagThatIsNeitherYesNorNoRefusesTheRow(mixed $cell): void
    {
        $error = $this->import(['price' => '77', 'promo' => $cell]);

        self::assertNotNull($error);
        self::assertStringContainsString('promo', $error);
        self::assertTrue((bool) $this->reloaded()->getPromo(), 'The flag is left as it was.');
        self::assertSame(10.0, $this->defaultCurrencyPrice(), 'The refused row writes nothing.');
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function promoRefused(): iterable
    {
        yield 'yes' => ['yes'];
        yield 'oui' => ['oui'];
        yield 'two' => ['2'];
        yield 'list' => [[1]];
    }

    public function testAnEmptyPromoCellLeavesTheFlagUntouched(): void
    {
        self::assertNull($this->import(['price' => '12', 'promo' => '']));

        self::assertTrue((bool) $this->reloaded()->getPromo());
        self::assertSame(12.0, $this->defaultCurrencyPrice());
    }

    /**
     * @param array<string, mixed> $row
     */
    private function import(array $row): ?string
    {
        $error = (new ProductPricesImport())->importData(['id' => $this->combination->getId()] + $row);

        return $error instanceof TranslatableMessage ? StoredMessage::translate($error) : $error;
    }

    private function reloaded(): ProductSaleElements
    {
        ProductSaleElementsTableMap::clearInstancePool();

        return ProductSaleElementsQuery::create()->findPk($this->combination->getId());
    }

    /**
     * Makes the price of the currency follow the default one again, whatever amount the row holds.
     */
    private function follow(Currency $currency, string $amount): void
    {
        $this->priceIn($currency)->setPrice($amount)->setFromDefaultCurrency(1)->save();
    }

    /**
     * The row the product sheet stores for a price that follows the default currency.
     */
    private function storeFollowing(Currency $currency): void
    {
        (new ProductPrice())
            ->setProductSaleElementsId($this->combination->getId())
            ->setCurrencyId($currency->getId())
            ->setPrice('0')
            ->setPromoPrice('0')
            ->setFromDefaultCurrency(1)
            ->save();
    }

    private function soldPromoPrice(Currency $currency): float
    {
        ProductPriceTableMap::clearInstancePool();

        return (float) $this->reloaded()->getPricesByCurrency($currency)->getPromoPrice();
    }

    private function priceIn(Currency $currency): ProductPrice
    {
        ProductPriceTableMap::clearInstancePool();

        return ProductPriceQuery::create()
            ->filterByProductSaleElementsId($this->combination->getId())
            ->findOneByCurrencyId($currency->getId()) ?? self::fail('No price in this currency.');
    }

    private function soldPrice(Currency $currency): float
    {
        ProductPriceTableMap::clearInstancePool();

        return (float) $this->reloaded()->getPricesByCurrency($currency)->getPrice();
    }

    private function defaultCurrencyPrice(): float
    {
        ProductPriceTableMap::clearInstancePool();

        $price = ProductPriceQuery::create()
            ->filterByProductSaleElementsId($this->combination->getId())
            ->findOneByCurrencyId(Currency::getDefaultCurrency()->getId());

        self::assertNotNull($price);

        return (float) $price->getPrice();
    }
}
