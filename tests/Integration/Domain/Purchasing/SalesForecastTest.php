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
use Thelia\Domain\Purchasing\Exception\InvalidReplenishmentSettingException;
use Thelia\Domain\Purchasing\Forecast\SalesForecastInterface;
use Thelia\Domain\Purchasing\Replenishment\ReplenishmentSettings;
use Thelia\Model\ConfigQuery;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderStatus;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\SaleUnitProductSaleElements;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;

final class SalesForecastTest extends IntegrationTestCase
{
    use PurchasingFixtures;

    private FixtureFactory $factory;

    private \DateTimeImmutable $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->factory = $this->createFixtureFactory();
        $this->today = new \DateTimeImmutable('today');
        ConfigQuery::write('replenishment_forecast_days', '90');
    }

    protected function tearDown(): void
    {
        ConfigQuery::resetCache();

        parent::tearDown();
    }

    public function testTheSimpleForecastAveragesThePaidSalesOfThePeriod(): void
    {
        [$item, $component, $unsold] = $this->saleElements($this->factory, 3);
        $this->sold($item, 90.0, 10);
        $this->sold($item, 45.0, 89, OrderStatus::CODE_SENT);
        $this->sold($item, 1000.0, 91);
        $this->sold($item, 1000.0, 5, OrderStatus::CODE_CANCELED);
        $this->sold($item, 1000.0, 5, OrderStatus::CODE_NOT_PAID);
        $this->sold($item, 1000.0, 5, OrderStatus::CODE_PAID, OrderProduct::LINE_TYPE_BUNDLE);
        $this->sold($component, 9.0, 1, OrderStatus::CODE_PAID, OrderProduct::LINE_TYPE_BUNDLE_COMPONENT);

        $forecasts = $this->getService(SalesForecastInterface::class)->forecast([$item->getId() => 50, $component->getId() => 1, $unsold->getId() => 30], $this->today);

        self::assertEqualsWithDelta(1.5, $forecasts[$item->getId()]->perDay, 0.000001, '135 paid over 90 days; older, cancelled, unpaid and bundle lines left out');
        self::assertSame(SalesForecastMode::Simple, $forecasts[$item->getId()]->method);
        self::assertNull($forecasts[$item->getId()]->fallbackReason);
        self::assertEqualsWithDelta(0.1, $forecasts[$component->getId()]->perDay, 0.000001, 'a component sold in a bundle took its stock');
        self::assertSame(0.0, $forecasts[$unsold->getId()]->perDay);

        ConfigQuery::write('replenishment_forecast_days', '30');

        self::assertEqualsWithDelta(3.0, $this->getService(SalesForecastInterface::class)->forecast([$item->getId() => 1], $this->today)[$item->getId()]->perDay, 0.000001, 'the period follows the setting');
    }

    public function testTheSalesOfASaleUnitWithItsOwnStockAreNotPartOfTheGeneralStockForecast(): void
    {
        [$item, $other] = $this->saleElements($this->factory, 2);
        $ownStock = $this->factory->saleUnit();
        $sharedStock = $this->factory->saleUnit();
        (new SaleUnitProductSaleElements())
            ->setSaleUnitId($ownStock->getId())
            ->setProductSaleElementsId($item->getId())
            ->setQuantity('10')
            ->save($this->getPropelConnection());

        $this->sold($item, 90.0, 10);
        $this->sold($item, 900.0, 10, saleUnitId: $ownStock->getId());
        $this->sold($item, 45.0, 10, saleUnitId: $sharedStock->getId());
        $this->sold($other, 9.0, 10, saleUnitId: $ownStock->getId());

        $forecasts = $this->getService(SalesForecastInterface::class)->forecast([$item->getId() => 30, $other->getId() => 30], $this->today);

        self::assertEqualsWithDelta(1.5, $forecasts[$item->getId()]->perDay, 0.000001, '90 national and 45 from a unit selling the general stock; the 900 took the own stock of their unit');
        self::assertEqualsWithDelta(0.1, $forecasts[$other->getId()]->perDay, 0.000001, 'a unit without a stock of its own for this element sells the general one');
    }

    public function testADurationOutOfOneToTenYearsIsRefusedAndReadsAsTheDefault(): void
    {
        $settings = $this->getService(ReplenishmentSettings::class);

        foreach ([[0, 30], [90, -1], [ReplenishmentSettings::MAXIMUM_DAYS + 1, 30], [90, ReplenishmentSettings::MAXIMUM_DAYS + 1]] as [$forecastDays, $coverageDays]) {
            try {
                $settings->save($forecastDays, $coverageDays);
                self::fail(\sprintf('%d and %d are refused', $forecastDays, $coverageDays));
            } catch (InvalidReplenishmentSettingException $exception) {
                self::assertSame(90 !== $forecastDays ? ReplenishmentSettings::FORECAST_DAYS : ReplenishmentSettings::COVERAGE_DAYS, $exception->getSetting());
            }
        }

        self::assertSame(90, $settings->forecastDays(), 'nothing written');

        $settings->save(60, 15);
        self::assertSame([60, 15], [$settings->forecastDays(), $settings->coverageDays()]);
        $settings->save(1, ReplenishmentSettings::MAXIMUM_DAYS);
        self::assertSame([1, ReplenishmentSettings::MAXIMUM_DAYS], [$settings->forecastDays(), $settings->coverageDays()], 'both bounds taken');

        ConfigQuery::write(ReplenishmentSettings::FORECAST_DAYS, '3651');
        self::assertSame(ReplenishmentSettings::DEFAULT_FORECAST_DAYS, $settings->forecastDays(), 'over the maximum, written through the configuration API: the default');

        ConfigQuery::write(ReplenishmentSettings::COVERAGE_DAYS, '0');
        self::assertSame(ReplenishmentSettings::DEFAULT_COVERAGE_DAYS, $settings->coverageDays(), 'a zero written by hand reads as the default');
    }

    public function testTheDefaultLeadTimeTakesZeroToTenYearsAndIsLeftAsItIsWhenNotGiven(): void
    {
        $settings = $this->getService(ReplenishmentSettings::class);

        self::assertSame(ReplenishmentSettings::STANDARD_DEFAULT_LEAD_TIME_DAYS, $settings->defaultLeadTimeDays(), 'seeded at installation');

        foreach ([-1, ReplenishmentSettings::MAXIMUM_DAYS + 1] as $days) {
            try {
                $settings->save(60, 15, $days);
                self::fail(\sprintf('%d days are refused', $days));
            } catch (InvalidReplenishmentSettingException $exception) {
                self::assertSame(ReplenishmentSettings::DEFAULT_LEAD_TIME_DAYS, $exception->getSetting());
            }
        }

        self::assertSame([90, 30, 7], [$settings->forecastDays(), $settings->coverageDays(), $settings->defaultLeadTimeDays()], 'nothing written, the durations neither');

        $settings->save(60, 15, 0);
        self::assertSame(0, $settings->defaultLeadTimeDays(), 'zero: the delivery the same day');
        $settings->save(60, 15);
        self::assertSame(0, $settings->defaultLeadTimeDays(), 'not given: left as it is');
        $settings->save(60, 15, ReplenishmentSettings::MAXIMUM_DAYS);
        self::assertSame(ReplenishmentSettings::MAXIMUM_DAYS, $settings->defaultLeadTimeDays());

        foreach (['-1', 'soon', '3651', '2.5'] as $stored) {
            ConfigQuery::write(ReplenishmentSettings::DEFAULT_LEAD_TIME_DAYS, $stored);
            self::assertSame(ReplenishmentSettings::STANDARD_DEFAULT_LEAD_TIME_DAYS, $settings->defaultLeadTimeDays(), \sprintf('"%s" written by hand reads as the standard default', $stored));
        }
    }

    private function sold(ProductSaleElements $item, float $quantity, int $daysAgo, string $status = OrderStatus::CODE_PAID, string $lineType = OrderProduct::LINE_TYPE_PRODUCT, ?int $saleUnitId = null): void
    {
        $order = $this->factory->order(null, ['statusCode' => $status]);
        $order
            ->setCreatedAt($this->today->modify(\sprintf('-%d days', $daysAgo))->setTime(12, 0))
            ->setSaleUnitId($saleUnitId)
            ->save($this->getPropelConnection());
        $this->factory->orderProduct($order, ['productSaleElementsId' => $item->getId(), 'quantity' => $quantity, 'lineType' => $lineType]);
    }
}
