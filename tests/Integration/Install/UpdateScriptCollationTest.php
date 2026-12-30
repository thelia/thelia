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
use PHPUnit\Framework\TestCase;

/**
 * The tables of a shop may have another collation than the ones an update script creates, because
 * its host converted them, or another character set, because it comes from Thelia 2: the settings it seeds through a temporary table still
 * get their titles, instead of stopping the update on an "illegal mix of collations".
 *
 * Played on real tables of its own: MySQL reads a temporary one only once per statement.
 */
final class UpdateScriptCollationTest extends TestCase
{
    private string $table;
    private \PDO $pdo;

    protected function setUp(): void
    {
        $this->table = 'collation_'.bin2hex(random_bytes(4));
        $this->pdo = new \PDO(
            \sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $_SERVER['DATABASE_HOST'], $_SERVER['DATABASE_PORT'] ?? '3306', $_SERVER['DATABASE_NAME']),
            (string) $_SERVER['DATABASE_USER'],
            (string) $_SERVER['DATABASE_PASSWORD'],
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
    }

    protected function tearDown(): void
    {
        $this->execute('DROP TABLE IF EXISTS `config`, `config_i18n`');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function tablesOfAShop(): iterable
    {
        yield 'a fresh install' => ['utf8mb4', 'utf8mb4_general_ci'];
        yield 'converted by its host' => ['utf8mb4', 'utf8mb4_unicode_ci'];
        yield 'created by Thelia 2' => ['utf8mb3', 'utf8mb3_general_ci'];
        yield 'created by Thelia 2, converted by its host' => ['utf8mb3', 'utf8mb3_unicode_ci'];
    }

    #[DataProvider('tablesOfAShop')]
    public function testTheTitlesAreSeededWhateverTheTablesOfTheShop(string $charset, string $collation): void
    {
        $options = \sprintf('CHARACTER SET %s COLLATE %s', $charset, $collation);
        $this->execute('CREATE TABLE `config` (`id` INTEGER NOT NULL AUTO_INCREMENT PRIMARY KEY, `name` VARCHAR(255) NOT NULL) '.$options);
        $this->execute('CREATE TABLE `config_i18n` (`id` INTEGER NOT NULL, `locale` VARCHAR(5) NOT NULL, `title` VARCHAR(255), `chapo` TEXT, `description` TEXT, `postscriptum` TEXT, PRIMARY KEY (`id`, `locale`)) '.$options);
        $sql = (string) file_get_contents(THELIA_SETUP_DIRECTORY.'update/sql/3.5.0.sql');
        preg_match_all('/CREATE TEMPORARY TABLE `config_title_seed`.*?DROP TEMPORARY TABLE (?:IF EXISTS )?`config_title_seed`;/s', $sql, $blocks);
        self::assertNotEmpty($blocks[0]);

        foreach ($blocks[0] as $block) {
            preg_match_all("/^\\s*\\('([a-z0-9_]+)', '[a-z]{2}_[A-Z]{2}',/m", $block, $seeded);

            foreach (array_unique($seeded[1]) as $name) {
                $this->execute(\sprintf('INSERT INTO `config` (`name`) VALUES (%s)', $this->pdo->quote($name)));
            }

            foreach (preg_split('/;\s*(?:\n|$)/', $block, flags: \PREG_SPLIT_NO_EMPTY) as $statement) {
                $this->execute($statement);
            }
        }

        self::assertGreaterThan(0, (int) $this->execute('SELECT COUNT(*) FROM `config`')->fetchColumn());
        $untitled = $this->execute("SELECT `name` FROM `config` WHERE `id` NOT IN (SELECT `id` FROM `config_i18n` WHERE `locale` = 'en_US' AND `title` <> '')");
        self::assertSame([], $untitled->fetchAll(\PDO::FETCH_COLUMN));
    }

    /** The statement of the shop, on the tables of this test. */
    private function execute(string $statement): \PDOStatement
    {
        return $this->pdo->query(str_replace(['`config`', '`config_i18n`'], [\sprintf('`%s`', $this->table), \sprintf('`%s_i18n`', $this->table)], $statement));
    }
}
