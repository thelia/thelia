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
