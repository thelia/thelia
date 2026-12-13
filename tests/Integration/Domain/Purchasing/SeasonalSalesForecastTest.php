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

use Thelia\Domain\Purchasing\Enum\SalesForecastMode;
use Thelia\Domain\Purchasing\Forecast\SalesForecastInterface;
use Thelia\Domain\Purchasing\Forecast\SeasonalSalesForecast;
use Thelia\Domain\Purchasing\Replenishment\ReplenishmentPlanCache;
use Thelia\Domain\Purchasing\Replenishment\ReplenishmentSettings;
use Thelia\Model\ConfigQuery;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderStatus;
use Thelia\Model\ProductSaleElements;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;

final class SeasonalSalesForecastTest extends IntegrationTestCase
{
    use PurchasingFixtures;

    private FixtureFactory $factory;

    private \DateTimeImmutable $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->factory = $this->createFixtureFactory();
        $this->today = new \DateTimeImmutable('2025-06-15');
        ConfigQuery::write(ReplenishmentSettings::FORECAST_DAYS, '90');
        ConfigQuery::write(ReplenishmentSettings::FORECAST_MODE, SalesForecastMode::Seasonal->value);
    }

    protected function tearDown(): void
    {
        ConfigQuery::resetCache();

        parent::tearDown();
    }

    public function testTheSamePeriodLastYearIsScaledByTheTrendKeptBetweenHalfAndDouble(): void
    {
        [$steady, $booming] = $this->saleElements($this->factory, 2);
        $this->createdOn($steady, '2023-01-10');
        $this->createdOn($booming, '2023-01-10');

        foreach ([$steady, $booming] as $item) {
            // 100 over the 50 days of the period, a year earlier (365 days: no 29th of February in between).
            $this->sold($item, 60.0, '2024-06-16');
            $this->sold($item, 40.0, '2024-08-03');
            $this->sold($item, 1000.0, '2024-08-04');
            // 120 over the same 90 days a year earlier.
            $this->sold($item, 70.0, '2024-06-14');
            $this->sold($item, 50.0, '2024-03-18');
            $this->sold($item, 1000.0, '2024-03-17');
            // Cancelled and unpaid orders count on neither year.
            $this->sold($item, 1000.0, '2024-06-20', OrderStatus::CODE_CANCELED);
            $this->sold($item, 1000.0, '2024-06-10', OrderStatus::CODE_NOT_PAID);
            $this->sold($item, 1000.0, '2025-06-01', OrderStatus::CODE_CANCELED);
            $this->sold($item, 1000.0, '2025-06-01', OrderStatus::CODE_NOT_PAID);
        }

        // 180 over the last 90 days against 120: up by half.
        $this->sold($steady, 180.0, '2025-05-01');
        // 480 against 120: four times, kept to the double.
        $this->sold($booming, 480.0, '2025-05-01');

        $forecasts = $this->getService(SalesForecastInterface::class)->forecast([$steady->getId() => 50, $booming->getId() => 50], $this->today);

        self::assertSame(SalesForecastMode::Seasonal, $forecasts[$steady->getId()]->method);
        self::assertNull($forecasts[$steady->getId()]->fallbackReason);
        self::assertEqualsWithDelta(3.0, $forecasts[$steady->getId()]->perDay, 0.000001, '100 / 50 days x 180 / 120');
        self::assertSame(SalesForecastMode::Seasonal, $forecasts[$booming->getId()]->method);
        self::assertEqualsWithDelta(4.0, $forecasts[$booming->getId()]->perDay, 0.000001, '100 / 50 days x 2, the trend of 4 kept to the double');
    }

    public function testTheTrendIsKeptToHalfWhenTheSalesFall(): void
    {
        [$item] = $this->saleElements($this->factory);
        $this->createdOn($item, '2023-01-10');
        $this->sold($item, 100.0, '2024-06-16');
        $this->sold($item, 120.0, '2024-06-14');
        $this->sold($item, 6.0, '2025-05-01');

        $forecast = $this->getService(SalesForecastInterface::class)->forecast([$item->getId() => 50], $this->today)[$item->getId()];

        self::assertEqualsWithDelta(1.0, $forecast->perDay, 0.000001, '100 / 50 days x 0.5, the trend of 0.05 kept to the half');
    }

    public function testAnArticleOfSixMonthsOrWithoutSalesLastYearKeepsTheSimpleForecastWithItsReason(): void
    {
        [$young] = $this->saleElements($this->factory);
        $this->createdOn($young, '2024-12-15');
        [$noSamePeriod, $noTrendPeriod] = $this->saleElements($this->factory, 2);
        $this->createdOn($noSamePeriod, '2023-01-10');
        $this->createdOn($noTrendPeriod, '2023-01-10');

        foreach ([$young, $noSamePeriod, $noTrendPeriod] as $item) {
            $this->sold($item, 90.0, '2025-05-01');
        }

        $this->sold($young, 100.0, '2024-06-16');
        $this->sold($young, 120.0, '2024-06-14');
        $this->sold($noSamePeriod, 120.0, '2024-06-14');
        $this->sold($noTrendPeriod, 100.0, '2024-06-16');

        $forecasts = $this->getService(SalesForecastInterface::class)->forecast([$young->getId() => 50, $noSamePeriod->getId() => 50, $noTrendPeriod->getId() => 50], $this->today);

        foreach ([
            $young->getId() => SeasonalSalesForecast::NEW_ARTICLE,
            $noSamePeriod->getId() => SeasonalSalesForecast::NO_SALES_SAME_PERIOD_LAST_YEAR,
            $noTrendPeriod->getId() => SeasonalSalesForecast::NO_SALES_TREND_PERIOD_LAST_YEAR,
        ] as $id => $reason) {
            self::assertSame(SalesForecastMode::Simple, $forecasts[$id]->method);
            self::assertSame($reason, $forecasts[$id]->fallbackReason);
            self::assertEqualsWithDelta(1.0, $forecasts[$id]->perDay, 0.000001, '90 sold over the last 90 days');
        }
    }

    public function testAnArticleCreatedDuringTheTrendPeriodOfLastYearKeepsTheSimpleForecast(): void
    {
        // A year ago is 2024-06-15; the trend of last year reads the 90 days to it, from 2024-03-18.
        [$item] = $this->saleElements($this->factory);
        [$older] = $this->saleElements($this->factory);
        $this->createdOn($item, '2024-05-01');
        $this->createdOn($older, '2024-03-17');

        foreach ([$item, $older] as $article) {
            // Sold since it exists only: 45 in the trend period of last year, half of what a full period would show.
            $this->sold($article, 45.0, '2024-05-20');
            $this->sold($article, 50.0, '2024-06-20');
            $this->sold($article, 90.0, '2025-05-01');
        }

        $forecasts = $this->getService(SalesForecastInterface::class)->forecast([$item->getId() => 50, $older->getId() => 50], $this->today);

        self::assertSame(SalesForecastMode::Simple, $forecasts[$item->getId()]->method, 'the trend of last year would count days before the article existed');
        self::assertSame(SeasonalSalesForecast::NEW_ARTICLE, $forecasts[$item->getId()]->fallbackReason);
        self::assertEqualsWithDelta(1.0, $forecasts[$item->getId()]->perDay, 0.000001, '90 sold over the last 90 days, not the doubled trend');
        self::assertSame(SalesForecastMode::Seasonal, $forecasts[$older->getId()]->method, 'created before the whole trend period of last year');
    }

    public function testAHorizonBeyondAYearReadsTheYearBeforeAndNoDayToCome(): void
    {
        [$item] = $this->saleElements($this->factory);
        $this->createdOn($item, '2023-01-10');
        $this->sold($item, 365.0, '2024-06-20');
        $this->sold($item, 90.0, '2024-04-01');
        $this->sold($item, 90.0, '2025-05-01');
        $forecast = $this->getService(SalesForecastInterface::class);

        $aYear = $forecast->forecast([$item->getId() => 365], $this->today)[$item->getId()];
        $longer = $forecast->forecast([$item->getId() => 400], $this->today)[$item->getId()];

        self::assertSame(SalesForecastMode::Seasonal, $aYear->method);
        self::assertEqualsWithDelta(455.0 / 365.0, $aYear->perDay, 0.000001, 'the 455 sold over the year to today, the trend at 1');
        self::assertEqualsWithDelta($aYear->perDay, $longer->perDay, 0.000001, 'past a year, the days still to come sold nothing yet: they do not dilute the rate');
    }

    public function testThePeriodOfLastYearStartsOnTheSameDayAcrossThe29thOfFebruary(): void
    {
        [$item, $longer] = $this->saleElements($this->factory, 2);
        $this->createdOn($item, '2023-01-10');
        $today = new \DateTimeImmutable('2025-02-20');

        // 2024-02-20 to 2024-03-10: 20 days, the 29th of February among them.
        $this->sold($item, 1000.0, '2024-02-19');
        $this->sold($item, 5.0, '2024-02-20');
        $this->sold($item, 5.0, '2024-02-29');
        $this->sold($item, 10.0, '2024-03-10');
        $this->sold($item, 1000.0, '2024-03-11');
        // The trend: the 90 days to 2024-02-20 sold 1035 with the three sales above, as many as the last 90 days.
        $this->sold($item, 30.0, '2023-12-01');
        $this->sold($item, 1035.0, '2024-12-01');

        // A longer horizon asked alongside reads later days of last year: they stay out of the shorter one.
        $forecast = $this->getService(SalesForecastInterface::class)->forecast([$item->getId() => 20, $longer->getId() => 60], $today)[$item->getId()];

        self::assertSame(SalesForecastMode::Seasonal, $forecast->method);
        self::assertEqualsWithDelta(1.0, $forecast->perDay, 0.000001, '20 over the 20 days from 2024-02-20');
        self::assertSame(366, SeasonalSalesForecast::daysInTheYearBefore($today));
        self::assertSame(365, SeasonalSalesForecast::daysInTheYearBefore(new \DateTimeImmutable('2025-03-01')));
        self::assertSame(366, SeasonalSalesForecast::daysInTheYearBefore(new \DateTimeImmutable('2024-03-01')));
        self::assertSame(365, SeasonalSalesForecast::daysInTheYearBefore(new \DateTimeImmutable('2024-02-28')));
    }

    public function testBackToTheSimpleModeTheForecastAndTheKeptPlanAreThoseOfBefore(): void
    {
        [$item] = $this->saleElements($this->factory);
        $this->createdOn($item, '2023-01-10');
        $this->sold($item, 100.0, '2024-06-16');
        $this->sold($item, 120.0, '2024-06-14');
        $this->sold($item, 180.0, '2025-05-01');
        $settings = $this->getService(ReplenishmentSettings::class);
        $forecast = $this->getService(SalesForecastInterface::class);

        $settings->saveForecastMode(SalesForecastMode::Simple);
        $before = $forecast->forecast([$item->getId() => 50], $this->today)[$item->getId()];
        self::assertSame(SalesForecastMode::Simple, $before->method);
        self::assertNull($before->fallbackReason);
        self::assertEqualsWithDelta(2.0, $before->perDay, 0.000001, '180 over 90 days');

        $settings->saveForecastMode(SalesForecastMode::Seasonal);
        self::assertEqualsWithDelta(3.0, $forecast->forecast([$item->getId() => 50], $this->today)[$item->getId()]->perDay, 0.000001);

        $settings->saveForecastMode(SalesForecastMode::Simple);
        self::assertEquals($before, $forecast->forecast([$item->getId() => 50], $this->today)[$item->getId()]);

        ConfigQuery::write(ReplenishmentSettings::FORECAST_MODE, 'monthly');
        self::assertSame(SalesForecastMode::Simple, $settings->forecastMode(), 'an unknown mode reads as simple');

        $cache = $this->getService(ReplenishmentPlanCache::class);
        $cache->clear();
        self::assertSame(SalesForecastMode::Simple, $cache->plan($this->today)->forecastMode);
        $settings->saveForecastMode(SalesForecastMode::Seasonal);
        self::assertSame(SalesForecastMode::Seasonal, $cache->plan($this->today)->forecastMode, 'a plan kept for another mode is computed again');
        $cache->clear();
    }

    private function createdOn(ProductSaleElements $item, string $day): void
    {
        $item->getProduct()->setCreatedAt(new \DateTimeImmutable($day.' 09:00'))->save($this->getPropelConnection());
    }

    private function sold(ProductSaleElements $item, float $quantity, string $day, string $status = OrderStatus::CODE_PAID): void
    {
        $order = $this->factory->order(null, ['statusCode' => $status]);
        $order->setCreatedAt(new \DateTimeImmutable($day.' 12:00'))->save($this->getPropelConnection());
        $this->factory->orderProduct($order, ['productSaleElementsId' => $item->getId(), 'quantity' => $quantity, 'lineType' => OrderProduct::LINE_TYPE_PRODUCT]);
    }
}
