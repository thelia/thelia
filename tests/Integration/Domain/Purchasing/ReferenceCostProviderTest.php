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

use Propel\Runtime\Propel;
use Thelia\Domain\Pricing\CurrencyConverter;
use Thelia\Domain\Purchasing\Cost\ReferenceCostProvider;
use Thelia\Model\Currency;
use Thelia\Model\Map\ProductSaleElementsTableMap;
use Thelia\Test\IntegrationTestCase;

final class ReferenceCostProviderTest extends IntegrationTestCase
{
    use PurchasingFixtures;

    public function testThePriceOfTheMainSupplierInTheDefaultCurrencyIsTheCost(): void
    {
        [$saleElements] = $this->saleElements($this->createFixtureFactory());
        $this->link($this->supplier(), $saleElements, ['price' => '99.000000', 'position' => 0]);
        $this->link($this->supplier(), $saleElements, ['price' => '12.345678', 'isMain' => 1, 'position' => 1]);

        self::assertSame('12.345678', $this->provider(false)->forSaleElement($saleElements->getId()));
    }

    public function testThePriceOfAMainSupplierInAnotherCurrencyIsConvertedAtTheRatesOfTheShop(): void
    {
        $factory = $this->createFixtureFactory();
        [$saleElements] = $this->saleElements($factory);
        $dollar = $factory->currency(['code' => 'QQQ', 'symbol' => 'Q', 'rate' => 2.0 * (float) Currency::getDefaultCurrency()->getRate(), 'byDefault' => 0]);
        $this->link($this->supplier(['currencyId' => $dollar->getId()]), $saleElements, ['price' => '30.000000', 'isMain' => 1]);

        self::assertSame('15.000000', $this->provider(false)->forSaleElement($saleElements->getId()));
    }

    public function testWithoutPriceTheCostIsUnknownNotZero(): void
    {
        [$priceless, $unlinked] = $this->saleElements($this->createFixtureFactory(), 2);
        $this->link($this->supplier(), $priceless, ['isMain' => 1]);

        $costs = $this->provider(false)->forSaleElements([$priceless->getId(), $unlinked->getId()]);

        self::assertSame([$priceless->getId() => null, $unlinked->getId() => null], $costs);
    }

    public function testTheTableMapSaysWhetherThePurchasePriceExists(): void
    {
        [$saleElements] = $this->saleElements($this->createFixtureFactory());
        $this->link($this->supplier(), $saleElements, ['price' => '7.000000', 'isMain' => 1]);
        $withColumn = ProductSaleElementsTableMap::getTableMap()->hasColumn('purchase_price');

        // Without the column the provider must not query it: the SQL would fail.
        if (!$withColumn) {
            self::assertSame('7.000000', $this->provider()->forSaleElement($saleElements->getId()));
        } else {
            self::assertNotNull($this->provider()->forSaleElement($saleElements->getId()));
        }
    }

    public function testThePurchasePriceOfTheSaleElementWinsWhenTheShopRecordsOne(): void
    {
        [$withPurchasePrice, $withoutPurchasePrice] = $this->saleElements($this->createFixtureFactory(), 2);
        $supplier = $this->supplier();
        $this->link($supplier, $withPurchasePrice, ['price' => '7.000000', 'isMain' => 1]);
        $this->link($supplier, $withoutPurchasePrice, ['price' => '8.000000', 'isMain' => 1]);

        // A temporary table shadows product_sale_elements for this connection only, with
        // the purchase price column a shop gets once it records one: no DDL is committed.
        $connection = Propel::getServiceContainer()->getWriteConnection(ProductSaleElementsTableMap::DATABASE_NAME);
        $connection->exec('CREATE TEMPORARY TABLE `product_sale_elements` (`id` INTEGER NOT NULL PRIMARY KEY, `purchase_price` DECIMAL(16,6))');

        try {
            $connection->exec(\sprintf(
                'INSERT INTO `product_sale_elements` (`id`, `purchase_price`) VALUES (%d, 4.250000), (%d, NULL)',
                $withPurchasePrice->getId(),
                $withoutPurchasePrice->getId(),
            ));

            $costs = $this->provider(true)->forSaleElements([$withPurchasePrice->getId(), $withoutPurchasePrice->getId()]);
        } finally {
            $connection->exec('DROP TEMPORARY TABLE `product_sale_elements`');
        }

        self::assertSame('4.250000', $costs[$withPurchasePrice->getId()]);
        self::assertSame('8.000000', $costs[$withoutPurchasePrice->getId()]);
    }

    public function testCurrencyConversionBackToTheDefaultCurrencyReversesTheForwardOne(): void
    {
        $other = $this->createFixtureFactory()->currency(['code' => 'QQQ', 'symbol' => 'Q', 'rate' => 3.0 * (float) Currency::getDefaultCurrency()->getRate(), 'byDefault' => 0]);
        $converter = new CurrencyConverter();

        self::assertEqualsWithDelta(10.0, $converter->toDefaultCurrency(30.0, $other), 0.0000001);
        self::assertEqualsWithDelta(42.0, $converter->toDefaultCurrency((float) $converter->fromDefaultCurrency(42.0, $other), $other), 0.0000001);

        $rateless = $this->createFixtureFactory()->currency(['code' => 'ZZZ', 'symbol' => 'Z', 'rate' => 0.0, 'byDefault' => 0]);
        self::assertNull($converter->toDefaultCurrency(30.0, $rateless));
    }

    private function provider(?bool $purchasePriceColumn = null): ReferenceCostProvider
    {
        return new ReferenceCostProvider(new CurrencyConverter(), $purchasePriceColumn);
    }
}
