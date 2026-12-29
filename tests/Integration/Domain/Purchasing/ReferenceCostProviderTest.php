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

use PHPUnit\Framework\Attributes\DataProvider;
use Propel\Runtime\Propel;
use Thelia\Domain\Pricing\CurrencyConverter;
use Thelia\Domain\Purchasing\Cost\ReferenceCostProvider;
use Thelia\Model\Currency;
use Thelia\Test\IntegrationTestCase;

final class ReferenceCostProviderTest extends IntegrationTestCase
{
    use PurchasingFixtures;

    public function testThePriceOfTheMainSupplierInTheDefaultCurrencyIsTheCost(): void
    {
        [$saleElements] = $this->saleElements($this->createFixtureFactory());
        $this->link($this->supplier(), $saleElements, ['price' => '99.000000', 'position' => 0]);
        $this->link($this->supplier(), $saleElements, ['price' => '12.345678', 'isMain' => 1, 'position' => 1]);

        self::assertSame('12.345678', $this->provider()->forSaleElement($saleElements->getId()));
    }

    public function testThePriceOfAMainSupplierInAnotherCurrencyIsConvertedAtTheRatesOfTheShop(): void
    {
        $factory = $this->createFixtureFactory();
        [$saleElements] = $this->saleElements($factory);
        $dollar = $factory->currency(['code' => 'QQQ', 'symbol' => 'Q', 'rate' => 2.0 * (float) Currency::getDefaultCurrency()->getRate(), 'byDefault' => 0]);
        $this->link($this->supplier(['currencyId' => $dollar->getId()]), $saleElements, ['price' => '30.000000', 'isMain' => 1]);

        self::assertSame('15.000000', $this->provider()->forSaleElement($saleElements->getId()));
    }

    public function testWithoutPriceTheCostIsUnknownNotZero(): void
    {
        [$priceless, $unlinked] = $this->saleElements($this->createFixtureFactory(), 2);
        $this->link($this->supplier(), $priceless, ['isMain' => 1]);

        $costs = $this->provider()->forSaleElements([$priceless->getId(), $unlinked->getId()]);

        self::assertSame([$priceless->getId() => null, $unlinked->getId() => null], $costs);
    }

    public function testThePurchasePriceOfTheSaleElementWinsWhenTheShopRecordsOne(): void
    {
        [$withPurchasePrice, $withoutPurchasePrice, $withAZeroCost] = $this->saleElements($this->createFixtureFactory(), 3);
        $supplier = $this->supplier();
        $this->link($supplier, $withPurchasePrice, ['price' => '7.000000', 'isMain' => 1]);
        $this->link($supplier, $withoutPurchasePrice, ['price' => '8.000000', 'isMain' => 1]);
        $this->link($supplier, $withAZeroCost, ['price' => '9.000000', 'isMain' => 1]);
        $withPurchasePrice->setPurchasePrice('4.250000')->save();
        $withAZeroCost->setPurchasePrice('0')->save();

        $costs = $this->provider()->forSaleElements([$withPurchasePrice->getId(), $withoutPurchasePrice->getId(), $withAZeroCost->getId()]);

        self::assertSame('4.250000', $costs[$withPurchasePrice->getId()]);
        self::assertSame('8.000000', $costs[$withoutPurchasePrice->getId()], 'no purchase price: the main supplier');
        self::assertSame('0.000000', $costs[$withAZeroCost->getId()], 'a purchase price of zero is a cost, not a missing one');
    }

    public function testTheSqlExpressionReadsTheSameCostAsTheProvider(): void
    {
        $factory = $this->createFixtureFactory();
        [$purchased, $supplied, $foreign, $none, $otherSupplierOnly] = $this->saleElements($factory, 5);
        $purchased->setPurchasePrice('4.250000')->save();
        $this->link($this->supplier(), $purchased, ['price' => '7.000000', 'isMain' => 1]);
        $this->link($this->supplier(), $supplied, ['price' => '8.000000', 'isMain' => 1]);
        $dollar = $factory->currency(['code' => 'QQR', 'symbol' => 'Q', 'rate' => 2.0 * (float) Currency::getDefaultCurrency()->getRate(), 'byDefault' => 0]);
        $this->link($this->supplier(['currencyId' => $dollar->getId()]), $foreign, ['price' => '30.000000', 'isMain' => 1]);
        $this->link($this->supplier(), $otherSupplierOnly, ['price' => '9.000000', 'isMain' => 0]);
        $ids = [$purchased->getId(), $supplied->getId(), $foreign->getId(), $none->getId(), $otherSupplierOnly->getId()];

        $statement = Propel::getConnection()->prepare(\sprintf(
            'SELECT pse.id, ROUND(%s, 6) FROM product_sale_elements pse WHERE pse.id IN (%s)',
            ReferenceCostProvider::sqlExpression('pse'),
            implode(', ', $ids),
        ));
        $statement->execute();
        $inSql = [];

        foreach ($statement->fetchAll(\PDO::FETCH_NUM) as [$id, $cost]) {
            $inSql[(int) $id] = null === $cost ? null : number_format((float) $cost, 6, '.', '');
        }

        self::assertSame($this->provider()->forSaleElements($ids), array_replace(array_fill_keys($ids, null), $inSql));
        self::assertSame('15.000000', $inSql[$foreign->getId()]);
        self::assertNull($inSql[$none->getId()]);
        self::assertNull($inSql[$otherSupplierOnly->getId()], 'only the main supplier gives a cost');
    }

    /**
     * @return iterable<string, array{float, float}> the rate of the shop currency, the one of the supplier's
     */
    public static function exchangeRates(): iterable
    {
        yield 'a very weak rate' => [1.0, 0.0000351];
        yield 'a weak rate of five digits' => [1.0, 0.0061234];
        yield 'a strong rate' => [1.0, 16543.21];
        yield 'a weak shop currency' => [0.0000351, 1.0];
    }

    #[DataProvider('exchangeRates')]
    public function testTheSqlExpressionConvertsAtTheWholeRate(float $defaultRate, float $rate): void
    {
        Currency::getDefaultCurrency()->setRate($defaultRate)->save($this->getPropelConnection());
        $factory = $this->createFixtureFactory();
        [$foreign] = $this->saleElements($factory, 1);
        $currency = $factory->currency(['code' => 'QQS', 'symbol' => 'Q', 'rate' => $rate, 'byDefault' => 0]);
        $this->link($this->supplier(['currencyId' => $currency->getId()]), $foreign, ['price' => '1000.000000', 'isMain' => 1]);

        $statement = Propel::getConnection()->prepare(\sprintf(
            'SELECT ROUND(%s, 6) FROM product_sale_elements pse WHERE pse.id = %d',
            ReferenceCostProvider::sqlExpression('pse'),
            $foreign->getId(),
        ));
        $statement->execute();

        self::assertEqualsWithDelta(
            (float) $this->provider()->forSaleElements([$foreign->getId()])[$foreign->getId()],
            (float) $statement->fetchColumn(),
            0.00001,
        );
    }

    public function testThePurchasePriceColumnIsAlwaysThere(): void
    {
        self::assertTrue($this->provider()->hasPurchasePriceColumn(), 'a theme still asks before offering the purchase price');
    }

    public function testTheSqlExpressionRefusesWhatIsNotAnAlias(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ReferenceCostProvider::sqlExpression('pse; DROP TABLE x');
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

    private function provider(): ReferenceCostProvider
    {
        return new ReferenceCostProvider(new CurrencyConverter());
    }
}
