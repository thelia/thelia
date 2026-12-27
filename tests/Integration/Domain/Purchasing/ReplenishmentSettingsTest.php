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

use Thelia\Domain\Purchasing\Exception\InvalidReplenishmentSettingException;
use Thelia\Domain\Purchasing\Replenishment\ReplenishmentSettings;
use Thelia\Model\ConfigQuery;
use Thelia\Test\IntegrationTestCase;

final class ReplenishmentSettingsTest extends IntegrationTestCase
{
    protected function tearDown(): void
    {
        ConfigQuery::resetCache();

        parent::tearDown();
    }

    public function testSafetyDaysReadsAsZeroOutOfZeroToTenYears(): void
    {
        $settings = $this->settingsWithSafetyDays();

        foreach (['0' => 0, '12' => 12, '3650' => 3650, '3651' => 0, '-1' => 0, '2.5' => 0, 'abc' => 0, '' => 0] as $stored => $expected) {
            ConfigQuery::write(ReplenishmentSettings::SAFETY_DAYS, (string) $stored);

            self::assertSame($expected, $settings->safetyDays(), \sprintf('"%s" stored', $stored));
        }
    }

    public function testSafetyDaysSavedFromZeroToTenYears(): void
    {
        $settings = $this->settingsWithSafetyDays();

        foreach ([ReplenishmentSettings::MAXIMUM_DAYS, 0, 5] as $days) {
            $settings->save(60, 15, null, $days);

            self::assertSame($days, $settings->safetyDays());
        }
    }

    public function testSafetyDaysAreLeftAsTheyAreWhenNotGiven(): void
    {
        $settings = $this->settingsWithSafetyDays();
        $settings->save(60, 15, 7, 5);

        $settings->save(30, 10);
        $settings->save(30, 10, 3);

        self::assertSame(5, $settings->safetyDays());
    }

    public function testSafetyDaysOutOfBoundsAreRefusedAndNothingIsWritten(): void
    {
        $settings = $this->settingsWithSafetyDays();
        $settings->save(60, 15, 7, 5);

        foreach ([-1, ReplenishmentSettings::MAXIMUM_DAYS + 1] as $days) {
            try {
                $settings->save(30, 10, 3, $days);
                self::fail(\sprintf('%d days are refused', $days));
            } catch (InvalidReplenishmentSettingException $exception) {
                self::assertSame(ReplenishmentSettings::SAFETY_DAYS, $exception->getSetting());
            }

            self::assertSame([60, 15, 7, 5], [$settings->forecastDays(), $settings->coverageDays(), $settings->defaultLeadTimeDays(), $settings->safetyDays()]);
        }
    }

    /** Asserted first: a missing member would otherwise end the test on a PHP error. */
    private function settingsWithSafetyDays(): ReplenishmentSettings
    {
        self::assertTrue(\defined(ReplenishmentSettings::class.'::SAFETY_DAYS'), 'the SAFETY_DAYS setting');
        self::assertTrue(method_exists(ReplenishmentSettings::class, 'safetyDays'), 'safetyDays()');
        self::assertSame(4, (new \ReflectionMethod(ReplenishmentSettings::class, 'save'))->getNumberOfParameters(), 'save() takes the safety days');

        return $this->getService(ReplenishmentSettings::class);
    }
}
