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

use PHPUnit\Framework\Attributes\DataProvider;
use Thelia\Model\LangQuery;
use Thelia\Model\Map\LangTableMap;
use Thelia\Test\IntegrationTestCase;

/**
 * The seeded time formats of en_US, es_ES and it_IT are valid 24-hour formats (a 12-hour
 * "h" without AM/PM loses every afternoon time), and the 3.5.0 update fixes the installs
 * still holding the old seeded values, without touching a format a merchant chose.
 */
final class LangDateTimeFormatMigrationTest extends IntegrationTestCase
{
    /** @return iterable<string, array{string, string, string}> */
    public static function seededFormats(): iterable
    {
        yield 'en_US' => ['en_US', 'H:i:s', 'm-d-Y H:i:s'];
        yield 'es_ES' => ['es_ES', 'H:i:s', 'm-d-Y H:i:s'];
        yield 'it_IT' => ['it_IT', 'H:i:s', 'd/m/Y H:i:s'];
    }

    #[DataProvider('seededFormats')]
    public function testAFreshInstallSeedsA24HourFormat(string $locale, string $time, string $datetime): void
    {
        $lang = LangQuery::create()->findOneByLocale($locale);

        self::assertNotNull($lang);
        self::assertSame($time, $lang->getTimeFormat());
        self::assertSame($datetime, $lang->getDatetimeFormat());
    }

    public function testTheUpdateFixesTheOldSeededValuesOnlyAndCanBeReplayed(): void
    {
        $connection = $this->getPropelConnection();
        $connection->exec("UPDATE `lang` SET `time_format` = 'h:i:s', `datetime_format` = 'm-d-Y h:i:s' WHERE `locale` = 'en_US'");
        $connection->exec("UPDATE `lang` SET `time_format` = 'h:i:s', `datetime_format` = 'd-m-Y h:i A' WHERE `locale` = 'es_ES'");
        $connection->exec("UPDATE `lang` SET `datetime_format` = 'd/m/y H:i:s' WHERE `locale` = 'it_IT'");

        foreach ($this->updateStatements() as $statement) {
            $connection->exec($statement);
            $connection->exec($statement);
        }
        LangTableMap::clearInstancePool();

        $enUs = LangQuery::create()->findOneByLocale('en_US');
        self::assertSame('H:i:s', $enUs?->getTimeFormat());
        self::assertSame('m-d-Y H:i:s', $enUs?->getDatetimeFormat());

        $esEs = LangQuery::create()->findOneByLocale('es_ES');
        self::assertSame('H:i:s', $esEs?->getTimeFormat());
        self::assertSame('d-m-Y h:i A', $esEs?->getDatetimeFormat(), 'A format a merchant chose is kept.');

        self::assertSame('d/m/Y H:i:s', LangQuery::create()->findOneByLocale('it_IT')?->getDatetimeFormat());
    }

    /** @return list<string> */
    private function updateStatements(): array
    {
        $script = (string) file_get_contents(THELIA_SETUP_DIRECTORY.'update'.\DIRECTORY_SEPARATOR.'sql'.\DIRECTORY_SEPARATOR.'3.5.0.sql');

        $statements = [];

        foreach (explode(";\n", $script) as $chunk) {
            $sql = trim(preg_replace('/^\s*--.*$/m', '', $chunk) ?? '');

            if (preg_match('/^UPDATE\s+`lang`\s+SET\s+`(?:date)?time_format`/i', $sql)) {
                $statements[] = $sql;
            }
        }

        self::assertNotEmpty($statements, 'The 3.5.0 script does not fix the seeded date and time formats.');

        return $statements;
    }
}
