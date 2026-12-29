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

namespace Thelia\Tests\Integration\Install;

use Thelia\Model\ConfigI18nQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Test\IntegrationTestCase;

/**
 * A new shop is installed with the rounding of sums, the mode under which an order always charges
 * what the cart shows. A shop updated to 3.5.0 keeps the mode it runs, and the update tells it how
 * to switch: a mode written by the update would restate the orders already invoiced.
 */
final class OrderRoundingModeSeedTest extends IntegrationTestCase
{
    public function testAFreshInstallSeedsTheRoundingOfSumsAndItsLabels(): void
    {
        $config = ConfigQuery::create()->findOneByName('order_rounding_mode');

        self::assertNotNull($config);
        self::assertSame((string) ConfigQuery::ROUNDING_MODE_ROUNDING_OF_SUMS, $config->getValue());

        foreach (['de_DE', 'en_US', 'es_ES', 'fr_FR', 'it_IT', 'nl_NL', 'ru_RU'] as $locale) {
            self::assertNotEmpty(ConfigI18nQuery::create()->filterById($config->getId())->findOneByLocale($locale)?->getTitle(), $locale);
        }
    }

    public function testTheUpdateLeavesTheModeAloneAndNamesTheCommandThatChangesIt(): void
    {
        self::assertStringNotContainsString('order_rounding_mode', (string) file_get_contents(THELIA_SETUP_DIRECTORY.'update/sql/3.5.0.sql'));
        self::assertStringContainsString('thelia:order:rounding-mode rounding-of-sums', (string) file_get_contents(THELIA_SETUP_DIRECTORY.'update/instruction/3.5.0.md'));
    }
}
