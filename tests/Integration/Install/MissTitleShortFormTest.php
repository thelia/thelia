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

use Thelia\Test\IntegrationTestCase;

/**
 * The short form of the title "Miss" was shipped as its translation key.
 */
final class MissTitleShortFormTest extends IntegrationTestCase
{
    public function testNoTitleIsSeededAsItsTranslationKey(): void
    {
        self::assertSame('Miss', $this->shortForm('en_US'));
        self::assertSame(0, (int) $this->getPropelConnection()->query("SELECT COUNT(*) FROM `customer_title_i18n` WHERE `short` LIKE '%\\_short'")->fetchColumn());
    }

    public function testTheUpdateReplacesTheKeyInEveryLanguageAndKeepsAWordingOfTheShop(): void
    {
        $connection = $this->getPropelConnection();
        $connection->exec("UPDATE `customer_title_i18n` SET `short` = 'Miss_short' WHERE `id` = 3 AND `locale` IN ('en_US', 'cs_CZ')");
        $connection->exec("UPDATE `customer_title_i18n` SET `short` = 'Ms' WHERE `id` = 2 AND `locale` = 'en_US'");

        $this->runTheUpdate();
        $this->runTheUpdate();

        self::assertSame('Miss', $this->shortForm('en_US'));
        self::assertSame('Miss', $this->shortForm('cs_CZ'));
        self::assertSame('Ms', $this->shortForm('en_US', 2));
        self::assertSame('Mlle', $this->shortForm('fr_FR'));
    }

    private function shortForm(string $locale, int $id = 3): ?string
    {
        $statement = $this->getPropelConnection()->prepare('SELECT `short` FROM `customer_title_i18n` WHERE `id` = ? AND `locale` = ?');
        $statement->execute([$id, $locale]);

        return $statement->fetchColumn() ?: null;
    }

    private function runTheUpdate(): void
    {
        $sql = (string) file_get_contents(THELIA_SETUP_DIRECTORY.'update/sql/3.5.0.sql');
        self::assertSame(1, preg_match("/^UPDATE `customer_title_i18n` [^;]*'Miss_short'[^;]*;/m", $sql, $matches));

        $this->getPropelConnection()->exec($matches[0]);
    }
}
