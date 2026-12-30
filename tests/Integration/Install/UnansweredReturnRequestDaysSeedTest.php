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

use Propel\Runtime\Propel;
use Thelia\Domain\OrderReturn\Service\ReturnEligibilityChecker;
use Thelia\Model\ConfigI18nQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Map\ConfigTableMap;
use Thelia\Test\IntegrationTestCase;

/**
 * The delay after which an unanswered return request expires is seeded and labelled on a fresh
 * install, at 30, and on a shop updated from 3.4.x, at 0: that shop left every request open and
 * keeps doing so until its merchant sets a delay. 3.4.0 is published: a shop already on it never
 * replays 3.4.0.sql, so the setting arrives with 3.5.0.sql.
 */
final class UnansweredReturnRequestDaysSeedTest extends IntegrationTestCase
{
    private const KEY = ReturnEligibilityChecker::UNANSWERED_REQUEST_DAYS_CONFIG_KEY;

    public function testAFreshInstallSeedsTheDelayAtThirtyAndLabelled(): void
    {
        $this->assertSeededAt('30');
    }

    public function testTheUpdateFromThePublished340SeedsItOffOnAShopThatHasNoneAndCanBeReplayed(): void
    {
        self::assertStringNotContainsString(self::KEY, $this->updateScript('3.4.0.sql'), '3.4.0.sql is published: a shop already on 3.4.0 never runs it again.');

        ConfigQuery::create()->filterByName(self::KEY)->delete($this->getPropelConnection());
        ConfigTableMap::clearInstancePool();
        self::assertNull(ConfigQuery::create()->findOneByName(self::KEY));

        $this->runTheBlockOf350();
        $this->runTheBlockOf350();

        $this->assertSeededAt('0');
    }

    public function testTheUpdateKeepsTheDelayAMerchantAlreadySet(): void
    {
        ConfigQuery::write(self::KEY, '60');

        $this->runTheBlockOf350();

        ConfigTableMap::clearInstancePool();
        self::assertSame('60', ConfigQuery::create()->findOneByName(self::KEY)?->getValue());
    }

    protected function tearDown(): void
    {
        ConfigQuery::resetCache();

        parent::tearDown();
    }

    private function assertSeededAt(string $days): void
    {
        ConfigTableMap::clearInstancePool();
        ConfigQuery::resetCache();
        $config = ConfigQuery::create()->findOneByName(self::KEY);

        self::assertNotNull($config);
        self::assertSame($days, $config->getValue());

        $titles = [];
        foreach (ConfigI18nQuery::create()->filterById($config->getId())->find() as $translation) {
            $titles[$translation->getLocale()] = $translation->getTitle();
        }

        foreach (['de_DE', 'en_US', 'es_ES', 'fr_FR', 'it_IT', 'nl_NL', 'ru_RU'] as $locale) {
            self::assertNotEmpty($titles[$locale] ?? null, \sprintf('No %s label for %s.', $locale, self::KEY));
        }
    }

    private function updateScript(string $name): string
    {
        return (string) file_get_contents(THELIA_SETUP_DIRECTORY.'update'.\DIRECTORY_SEPARATOR.'sql'.\DIRECTORY_SEPARATOR.$name);
    }

    private function runTheBlockOf350(): void
    {
        $sql = $this->updateScript('3.5.0.sql');
        $start = strpos($sql, '-- Unanswered return requests');
        self::assertNotFalse($start, '3.5.0.sql does not hold the unanswered return requests block.');

        // The statements follow the comments of the header; the block ends where the next
        // section of the script starts, or where the foreign key checks come back on.
        $firstStatement = strpos($sql, "\nINSERT", $start);
        self::assertNotFalse($firstStatement);
        $ends = array_filter([strpos($sql, "\n-- ---", $firstStatement), strpos($sql, 'SET FOREIGN_KEY_CHECKS = 1;', $firstStatement)], is_int(...));
        self::assertNotSame([], $ends);
        $end = min($ends);

        $connection = Propel::getWriteConnection(ConfigTableMap::DATABASE_NAME);
        $run = 0;

        foreach (explode(';', substr($sql, $start, $end - $start)) as $chunk) {
            $statement = trim(preg_replace('/^\s*--.*$/m', '', $chunk) ?? '');

            if ('' !== $statement) {
                $connection->exec($statement);
                ++$run;
            }
        }

        self::assertSame(3, $run);
    }
}
