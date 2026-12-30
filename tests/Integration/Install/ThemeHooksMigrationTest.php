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

use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;
use Thelia\Model\Map\HookTableMap;
use Thelia\Test\IntegrationTestCase;

/**
 * The hooks the back-office and the PDF themes call, declared by the 3.5.0 update script: a shop
 * updated without them gets the rows and the titles of a fresh install, and what a module or a
 * merchant already wrote on one of them stays.
 */
final class ThemeHooksMigrationTest extends IntegrationTestCase
{
    private const string HOOKS = "((`hook`.`type` = 2 AND `hook`.`code` REGEXP '^(background-jobs|customer-group|customer-group-edit|sale-unit|sale-unit-edit)[.]|^supplier[.]delete-form$')"
        ." OR (`hook`.`type` = 3 AND `hook`.`code` REGEXP '^(quote|supplier_order|order-return|credit-note)[.]'))";

    private const array BLOCKS = [
        '-- PDF hooks of the quote, supplier order, return and credit note templates',
        '-- Back-office hooks the theme calls',
    ];

    public function testAnUpdatedShopHasTheHooksOfAFreshInstall(): void
    {
        $fresh = $this->hooks();
        self::assertCount(47, $fresh);
        self::assertSame(1, $fresh['3 credit-note.information']['block'], 'the theme reads this one as a list of fragments');

        $this->connection()->exec('DELETE FROM `hook` WHERE '.self::HOOKS);
        self::assertSame([], $this->hooks());

        $this->runBlocks();
        $this->runBlocks();

        self::assertSame($fresh, $this->hooks());
    }

    public function testAHookDeclaredBeforeTheUpdateIsLeftAsItIs(): void
    {
        $this->connection()->exec("UPDATE `hook` SET `activate` = 0, `native` = 0, `position` = 7 WHERE `code` = 'sale-unit.top'");
        $this->connection()->exec("UPDATE `hook_i18n` INNER JOIN `hook` ON `hook`.`id` = `hook_i18n`.`id` SET `title` = 'Mine' WHERE `hook`.`code` = 'sale-unit.top' AND `locale` = 'en_US'");
        $before = $this->hooks();

        $this->runBlocks();

        self::assertSame($before, $this->hooks());
        self::assertSame('Mine', $before['2 sale-unit.top']['titles']['en_US']);
    }

    /**
     * @return array<string, array<string, mixed>> by type and code
     */
    private function hooks(): array
    {
        $hooks = [];

        foreach ($this->connection()->query('SELECT `hook`.*, `hook_i18n`.`locale`, `hook_i18n`.`title` FROM `hook` LEFT JOIN `hook_i18n` ON `hook_i18n`.`id` = `hook`.`id` WHERE '.self::HOOKS.' ORDER BY `hook`.`type`, `hook`.`code`, `hook_i18n`.`locale`')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $key = $row['type'].' '.$row['code'];
            self::assertSame($row['id'], $hooks[$key]['id'] ?? $row['id'], $key.' is declared once');

            $hooks[$key] ??= ['id' => $row['id'], 'titles' => []]
                + array_map(intval(...), array_intersect_key($row, array_flip(['by_module', 'block', 'native', 'activate', 'position'])));

            if (null !== $row['title']) {
                $hooks[$key]['titles'][$row['locale']] = $row['title'];
            }
        }

        return array_map(static fn (array $hook): array => array_diff_key($hook, ['id' => true]), $hooks);
    }

    private function runBlocks(): void
    {
        $script = (string) file_get_contents(THELIA_SETUP_DIRECTORY.'update'.\DIRECTORY_SEPARATOR.'sql'.\DIRECTORY_SEPARATOR.'3.5.0.sql');

        foreach (self::BLOCKS as $title) {
            $start = strpos($script, $title."\n");
            self::assertIsInt($start, 'The update script has no such block: '.$title);

            preg_match_all('/^INSERT INTO `hook(?:_i18n)?`.*?;$/ms', $this->blockFrom($script, $start), $statements);
            self::assertCount(2, $statements[0], $title);

            foreach ($statements[0] as $statement) {
                $this->connection()->exec($statement);
            }
        }
    }

    /**
     * A block runs from its first statement to the header of the next one.
     */
    private function blockFrom(string $script, int $start): string
    {
        $firstStatement = strpos($script, "\nINSERT INTO", $start);
        self::assertIsInt($firstStatement);
        $end = strpos($script, "\n-- ----", $firstStatement);

        return substr($script, $firstStatement, false === $end ? null : $end - $firstStatement);
    }

    private function connection(): ConnectionInterface
    {
        return Propel::getWriteConnection(HookTableMap::DATABASE_NAME);
    }
}
