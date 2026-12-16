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

use Symfony\Component\Translation\TranslatableMessage;
use Thelia\Core\Translation\StoredMessage;
use Thelia\Domain\DataTransfer\Import\Type\ProductPricesImport;
use Thelia\Domain\DataTransfer\Import\Type\ProductStockImport;
use Thelia\Model\Currency;
use Thelia\Model\ProductPriceQuery;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Test\IntegrationTestCase;

/**
 * A spreadsheet hands every cell over as text, a JSON file hands numbers: the stock
 * and price imports read either, and refuse a row whose cell is not a number with the
 * reason instead of failing the whole import.
 */
final class ImportNumericValuesTest extends IntegrationTestCase
{
    private ProductSaleElements $combination;

    protected function setUp(): void
    {
        parent::setUp();

        $factory = $this->createFixtureFactory();
        $product = $factory->product($factory->category(), $factory->taxRule(), $factory->currency());
        $this->combination = $factory->productSaleElement($product, ['quantity' => 5]);
    }

    public function testAStockGivenAsTextIsWritten(): void
    {
        self::assertNull((new ProductStockImport())->importData(['id' => $this->combination->getId(), 'stock' => '12']));

        self::assertSame(12.0, (float) ProductSaleElementsQuery::create()->findPk($this->combination->getId())?->getQuantity());
    }

    public function testAStockThatIsNotANumberRefusesTheRowAndSaysWhy(): void
    {
        $error = (new ProductStockImport())->importData(['id' => $this->combination->getId(), 'stock' => 'twelve']);

        self::assertInstanceOf(TranslatableMessage::class, $error);
        self::assertStringContainsString('twelve', StoredMessage::translate($error));
        self::assertSame(5.0, (float) ProductSaleElementsQuery::create()->findPk($this->combination->getId())?->getQuantity());
    }

    /**
     * A JSON file may give a list where a number is expected: the row is refused with
     * its reason instead of a stock read as "Array".
     */
    public function testAStructuredStockRefusesTheRow(): void
    {
        $error = (new ProductStockImport())->importData(['id' => $this->combination->getId(), 'stock' => [12]]);

        self::assertInstanceOf(TranslatableMessage::class, $error);
        self::assertStringNotContainsString('Array', StoredMessage::translate($error));
    }

    /**
     * A number the column cannot hold would fail the whole import at the database: the
     * row alone is refused.
     */
    public function testANumberTheColumnCannotHoldRefusesTheRow(): void
    {
        self::assertNotNull((new ProductStockImport())->importData(['id' => $this->combination->getId(), 'stock' => '1e999']));

        foreach (['1e999', '1e12', '-1e12'] as $price) {
            self::assertNotNull((new ProductPricesImport())->importData(['id' => $this->combination->getId(), 'price' => $price]), $price);
            self::assertNotNull((new ProductPricesImport())->importData(['id' => $this->combination->getId(), 'price' => 10, 'promo_price' => $price]), $price);
        }
    }

    public function testAPriceGivenAsANumberIsWritten(): void
    {
        self::assertNull((new ProductPricesImport())->importData(['id' => $this->combination->getId(), 'price' => 19.5, 'promo_price' => 15]));

        $price = ProductPriceQuery::create()
            ->filterByProductSaleElementsId($this->combination->getId())
            ->findOneByCurrencyId(Currency::getDefaultCurrency()->getId());

        self::assertNotNull($price);
        self::assertSame(19.5, (float) $price->getPrice());
        self::assertSame(15.0, (float) $price->getPromoPrice());
    }

    public function testAPriceThatIsNotANumberRefusesTheRow(): void
    {
        $error = (new ProductPricesImport())->importData(['id' => $this->combination->getId(), 'price' => 'free']);

        self::assertInstanceOf(TranslatableMessage::class, $error);
        self::assertStringContainsString('price', StoredMessage::translate($error));
    }

    /**
     * A JSON file may give a null price, or a list: the row is refused with its reason
     * rather than written as an empty price the database refuses.
     */
    public function testAMissingOrStructuredPriceRefusesTheRow(): void
    {
        foreach ([null, [1, 2], ['amount' => 3]] as $price) {
            $error = (new ProductPricesImport())->importData(['id' => $this->combination->getId(), 'price' => $price]);

            self::assertInstanceOf(TranslatableMessage::class, $error, json_encode($price, \JSON_THROW_ON_ERROR));
            self::assertStringContainsString('price', StoredMessage::translate($error));
        }
    }

    /**
     * A row refused for its price leaves nothing on the combination: in a request the
     * combination is pooled, and a price left on it would be saved at 0 with the next
     * row of the same combination.
     */
    public function testARefusedPriceLeavesNoPriceBehind(): void
    {
        $other = $this->createFixtureFactory()->currency(['code' => 'XTS', 'symbol' => 'X', 'byDefault' => 0]);
        $pooling = \Propel\Runtime\Propel::isInstancePoolingEnabled();
        \Propel\Runtime\Propel::enableInstancePooling();

        try {
            $import = new ProductPricesImport();
            self::assertNotNull($import->importData(['id' => $this->combination->getId(), 'currency' => 'XTS', 'price' => '12,50']));
            self::assertNull($import->importData(['id' => $this->combination->getId(), 'price' => '9.90', 'promo' => 1]));
        } finally {
            $pooling ? \Propel\Runtime\Propel::enableInstancePooling() : \Propel\Runtime\Propel::disableInstancePooling();
        }

        self::assertNull(ProductPriceQuery::create()->filterByProductSaleElementsId($this->combination->getId())->findOneByCurrencyId($other->getId()));
    }
}
