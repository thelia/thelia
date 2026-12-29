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

namespace Thelia\Tests\Integration\Action;

use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\Currency\CurrencyCreateEvent;
use Thelia\Core\Event\Currency\CurrencyUpdateEvent;
use Thelia\Core\Event\Currency\CurrencyUpdateRateEvent;
use Thelia\Core\Event\Sale\ProductSaleStatusUpdateEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\CurrencyConverter\Provider\ECBProvider;
use Thelia\Model\Currency;
use Thelia\Model\CurrencyQuery;
use Thelia\Model\CustomerGroupProductPriceQuery;
use Thelia\Model\ProductPrice;
use Thelia\Model\ProductPriceQuery;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\Sale;
use Thelia\Model\SaleUnitProductPriceQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;

final class CurrencyActionTest extends IntegrationTestCase
{
    private EventDispatcherInterface $dispatcher;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dispatcher = $this->getService(EventDispatcherInterface::class);
    }

    public function testCreateCurrencyPersistsWithUppercaseCode(): void
    {
        $event = new CurrencyCreateEvent();
        $event
            ->setCurrencyName('Swiss Franc')
            ->setLocale('en_US')
            ->setSymbol('CHF')
            ->setFormat('#,###.##')
            ->setCode('chf')
            ->setIsocodeNumeric('756')
            ->setRate(0.92);

        $this->dispatcher->dispatch($event, TheliaEvents::CURRENCY_CREATE);

        $currency = $event->getCurrency();
        self::assertNotNull($currency);
        self::assertSame('CHF', $currency->getCode(), 'Code must be uppercased by the listener');
        self::assertSame('756', $currency->getIsocodeNumeric());
        self::assertEqualsWithDelta(0.92, (float) $currency->getRate(), 0.001);
    }

    public function testUpdateCurrencyRate(): void
    {
        $createEvent = new CurrencyCreateEvent();
        $createEvent
            ->setCurrencyName('British Pound')
            ->setLocale('en_US')
            ->setSymbol('£')
            ->setCode('GBP')
            ->setRate(0.85);
        $this->dispatcher->dispatch($createEvent, TheliaEvents::CURRENCY_CREATE);

        $currencyId = $createEvent->getCurrency()->getId();

        $updateEvent = new CurrencyUpdateEvent($currencyId);
        $updateEvent
            ->setCurrencyName('British Pound Sterling')
            ->setLocale('en_US')
            ->setSymbol('£')
            ->setCode('GBP')
            ->setIsocodeNumeric('826')
            ->setRate(0.88);
        $this->dispatcher->dispatch($updateEvent, TheliaEvents::CURRENCY_UPDATE);

        $reloaded = CurrencyQuery::create()->findPk($currencyId);
        self::assertNotNull($reloaded);
        self::assertSame('British Pound Sterling', $reloaded->setLocale('en_US')->getName());
        self::assertSame('826', $reloaded->getIsocodeNumeric());
        self::assertEqualsWithDelta(0.88, (float) $reloaded->getRate(), 0.001);
    }

    public function testUpdateRatesReadsTheFixedExchangeRateFeed(): void
    {
        // The test container builds the ECB provider without its web service
        // (see TestOfflineCurrencyProviderPass): rates come from a fixed feed.
        $this->serveTheFixedExchangeRates();

        CurrencyQuery::create()->deleteAll();
        $ids = [];
        foreach ([['EUR', 1.0], ['USD', 9.0], ['GBP', 9.0], ['XYZ', 9.0]] as [$code, $rate]) {
            $event = new CurrencyCreateEvent();
            $event->setCurrencyName($code)->setLocale('en_US')->setSymbol($code)->setCode($code)->setRate($rate);
            $this->dispatcher->dispatch($event, TheliaEvents::CURRENCY_CREATE);
            $ids[$code] = $event->getCurrency()->getId();
        }

        $rateEvent = new CurrencyUpdateRateEvent();
        $this->dispatcher->dispatch($rateEvent, TheliaEvents::CURRENCY_UPDATE_RATES);

        $rateOf = static fn (string $code): float => (float) CurrencyQuery::create()->findPk($ids[$code])->getRate();

        self::assertEqualsWithDelta(1.0, $rateOf('EUR'), 0.0001);
        self::assertEqualsWithDelta(1.25, $rateOf('USD'), 0.0001);
        self::assertEqualsWithDelta(0.8, $rateOf('GBP'), 0.0001);
        self::assertEqualsWithDelta(9.0, $rateOf('XYZ'), 0.0001, 'A currency missing from the feed keeps its rate');
        self::assertSame([$ids['XYZ']], $rateEvent->getUndefinedRates());
    }

    public function testFirstCurrencyBecomesDefault(): void
    {
        // Remove all currencies first to test the "first = default" behavior
        CurrencyQuery::create()->deleteAll();

        $event = new CurrencyCreateEvent();
        $event
            ->setCurrencyName('Test Default')
            ->setLocale('en_US')
            ->setSymbol('$')
            ->setCode('TST')
            ->setRate(1.0);
        $this->dispatcher->dispatch($event, TheliaEvents::CURRENCY_CREATE);

        self::assertTrue(
            (bool) $event->getCurrency()->getByDefault(),
            'First currency created should be the default'
        );
    }

    public function testTheNewDefaultCurrencyKeepsThePricesTheShopSoldAt(): void
    {
        $this->serveTheFixedExchangeRates();
        $factory = $this->createFixtureFactory();
        $euro = Currency::getDefaultCurrency();
        $dollar = $factory->currency(['code' => 'USD', 'symbol' => '$', 'rate' => 1.5]);
        $unknownToTheProvider = $factory->currency(['code' => 'ZZD', 'symbol' => 'Z', 'rate' => 3.0]);
        $following = $this->saleElementAt($factory, 20.0);
        $withoutRow = $this->saleElementAt($factory, 40.0);
        $typed = $this->saleElementAt($factory, 60.0);
        $this->priceRow($following, $dollar, '0', true);
        $this->priceRow($typed, $dollar, '55', false);
        $saleUnit = $factory->saleUnit();
        $factory->saleUnitProductPrice($saleUnit, $following, $euro, 18.0);
        $group = $factory->customerGroup('pro-default-currency');
        $factory->customerGroupProductPrice($group, $following, $euro, 16.0, 14.0);
        $factory->customerGroupProductPrice($group, $following, $dollar, 23.0);

        $this->makeDefault($dollar);

        try {
            $dollar = CurrencyQuery::create()->findPk($dollar->getId());
            $euro = CurrencyQuery::create()->findPk($euro->getId());
            self::assertTrue((bool) $dollar->getByDefault());
            self::assertEqualsWithDelta(30.0, $following->getPricesByCurrency($dollar)->getPrice(), 0.0001, 'A price that followed the rate.');
            self::assertEqualsWithDelta(60.0, $withoutRow->getPricesByCurrency($dollar)->getPrice(), 0.0001, 'A price with no row in the currency.');
            self::assertEqualsWithDelta(55.0, $typed->getPricesByCurrency($dollar)->getPrice(), 0.0001, 'A price typed in the currency.');
            self::assertEqualsWithDelta(20.0, $following->getPricesByCurrency($euro)->getPrice(), 0.0001, 'A price typed in the previous default currency.');
            self::assertEqualsWithDelta(120.0, $withoutRow->getPricesByCurrency(CurrencyQuery::create()->findPk($unknownToTheProvider->getId()))->getPrice(), 0.001, 'The rate the provider does not know: 3 for 1 euro is 2 for 1 dollar.');

            $unitPrice = SaleUnitProductPriceQuery::create()->filterBySaleUnitId($saleUnit->getId())->filterByCurrencyId($dollar->getId())->findOne();
            self::assertEqualsWithDelta(27.0, (float) $unitPrice?->getPrice(), 0.0001);
            $groupPrice = CustomerGroupProductPriceQuery::create()->filterByCustomerGroupId($group->getId())->filterByCurrencyId($dollar->getId())->findOne();
            self::assertEqualsWithDelta(23.0, (float) $groupPrice?->getPrice(), 0.0001, 'Typed for the group.');
            self::assertEqualsWithDelta(21.0, (float) $groupPrice->getPromoPrice(), 0.0001, 'Left empty for the group: it followed the rate.');
        } finally {
            Currency::resetDefaultCurrencyCache();
        }
    }

    public function testTheNewDefaultCurrencyKeepsTheDiscountsOfTheOperations(): void
    {
        $this->serveTheFixedExchangeRates();
        $factory = $this->createFixtureFactory();
        $euro = Currency::getDefaultCurrency();
        $dollar = $factory->currency(['code' => 'USD', 'symbol' => '$', 'rate' => 1.5]);
        $following = $this->saleElementAt($factory, 20.0);
        $typed = $this->saleElementAt($factory, 40.0);
        $this->priceRow($typed, $dollar, '55', false);
        $amount = $this->saleOn($factory, $following, Sale::OFFSET_TYPE_AMOUNT, [[$euro, 5.0], [$dollar, 0.0]]);
        $percentage = $this->saleOn($factory, $following, Sale::OFFSET_TYPE_PERCENTAGE, [[$euro, 10.0]]);
        $chosen = $this->saleOn($factory, $following, Sale::OFFSET_TYPE_AMOUNT, [[$euro, 5.0], [$dollar, 6.0]]);
        $noneOnATypedPrice = $this->saleOn($factory, $typed, Sale::OFFSET_TYPE_AMOUNT, [[$euro, 5.0], [$dollar, 0.0]]);
        $reserved = $this->saleOn($factory, $following, Sale::OFFSET_TYPE_AMOUNT, [[$euro, 5.0], [$dollar, 0.0]], Sale::AUDIENCE_MODE_CUSTOMERS);

        $amount->setActive(true)->save($this->getPropelConnection());

        $this->makeDefault($dollar);

        try {
            // The next recomputation of the operation reads the discount written for the new default currency.
            $this->dispatcher->dispatch(new ProductSaleStatusUpdateEvent($amount), TheliaEvents::UPDATE_PRODUCT_SALE_STATUS);
            $promoIn = static fn (Currency $currency): float => (float) ProductPriceQuery::create()->filterByProductSaleElementsId($following->getId())->filterByCurrencyId($currency->getId())->findOne()?->getPromoPrice();
            self::assertLessThan(30.0, $promoIn($dollar), 'The operation still discounts in the new default currency.');
            self::assertEqualsWithDelta(1.5 * $promoIn($euro), $promoIn($dollar), 0.001);

            $offsetIn = static fn (Sale $sale): float => (float) ($sale->getPriceOffsets()[$dollar->getId()] ?? 0);

            self::assertEqualsWithDelta(7.5, $offsetIn($amount), 0.001, 'An amount the shop took off at the rate.');
            self::assertEqualsWithDelta(10.0, $offsetIn($percentage), 0.001, 'A percentage is the same in every currency.');
            self::assertEqualsWithDelta(6.0, $offsetIn($chosen), 0.001, 'An amount typed in the currency.');
            self::assertEqualsWithDelta(0.0, $offsetIn($noneOnATypedPrice), 0.001, 'No discount was taken off a price typed in the currency.');
            self::assertEqualsWithDelta(0.0, $offsetIn($reserved), 0.001, 'A reserved operation never followed the rate.');
        } finally {
            Currency::resetDefaultCurrencyCache();
        }
    }

    /**
     * @param list<array{Currency, float}> $offsets
     */
    private function saleOn(FixtureFactory $factory, ProductSaleElements $saleElement, int $offsetType, array $offsets, int $audienceMode = Sale::AUDIENCE_MODE_PUBLIC): Sale
    {
        $sale = $factory->sale(['priceOffsetType' => $offsetType, 'audienceMode' => $audienceMode]);
        $factory->saleProduct($sale, $saleElement->getProduct());

        foreach ($offsets as [$currency, $value]) {
            $factory->saleOffsetCurrency($sale, $currency, $value);
        }

        return $sale;
    }

    private function serveTheFixedExchangeRates(): void
    {
        $provider = $this->getService('currency.converter.ecbProvider');
        self::assertInstanceOf(ECBProvider::class, $provider);
        $provider->loadFromXml((string) file_get_contents(\dirname(__DIR__, 2).'/fixtures/currency/eurofxref-daily.xml'));
    }

    private function saleElementAt(FixtureFactory $factory, float $price): ProductSaleElements
    {
        $product = $factory->product($factory->category(), $factory->taxRule(), Currency::getDefaultCurrency(), ['basePrice' => $price]);

        return $product->getDefaultSaleElements();
    }

    private function priceRow(ProductSaleElements $saleElement, Currency $currency, string $price, bool $followsTheRate): void
    {
        (new ProductPrice())
            ->setProductSaleElementsId($saleElement->getId())
            ->setCurrencyId($currency->getId())
            ->setPrice($price)
            ->setPromoPrice($price)
            ->setFromDefaultCurrency($followsTheRate)
            ->save($this->getPropelConnection());
    }

    private function makeDefault(Currency $currency): void
    {
        $event = new CurrencyUpdateEvent($currency->getId());
        $event->setIsDefault(1)->setVisible(1);
        $this->dispatcher->dispatch($event, TheliaEvents::CURRENCY_SET_DEFAULT);
    }
}
