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

namespace Thelia\Tests\Unit\Domain\Admin;

use PHPUnit\Framework\TestCase;

/**
 * The administration log is declared in two places a fresh install and the model read
 * separately, and its indexes reach an existing shop through an update script: nothing
 * regenerates `setup/thelia.sql` for the core. The history of an order and the purge by
 * date rely on these indexes, so all three must carry them.
 */
final class AdminLogIndexesTest extends TestCase
{
    private const array EXPECTED = [
        'idx_admin_log_created_at' => ['created_at'],
        'idx_admin_log_resource_resource_id' => ['resource', 'resource_id'],
    ];

    public function testTheModelDeclaresTheIndexes(): void
    {
        $schema = (string) file_get_contents(self::root().'/local/config/schema.xml');
        self::assertSame(1, preg_match('#<table name="admin_log".*?</table>#s', $schema, $table));
        preg_match_all('#<index name="([^"]+)">(.*?)</index>#s', $table[0], $indexes, \PREG_SET_ORDER);

        $declared = [];
        foreach ($indexes as [, $name, $body]) {
            preg_match_all('#<index-column name="([^"]+)"#', $body, $columns);
            $declared[$name] = $columns[1];
        }
        ksort($declared);

        self::assertSame(self::EXPECTED, $declared);
    }

    public function testTheFreshInstallCreatesTheIndexes(): void
    {
        $sql = (string) file_get_contents(self::root().'/setup/thelia.sql');
        $from = strpos($sql, 'CREATE TABLE `admin_log`');
        self::assertNotFalse($from);
        $definition = substr($sql, $from, (int) strpos($sql, 'ENGINE=', $from) - $from);

        preg_match_all('#INDEX `([^`]+)` \(([^)]+)\)#', $definition, $indexes, \PREG_SET_ORDER);
        $declared = [];
        foreach ($indexes as [, $name, $columns]) {
            $declared[$name] = array_map(static fn (string $column): string => trim($column, ' `'), explode(',', $columns));
        }
        ksort($declared);

        self::assertSame(self::EXPECTED, $declared);
    }

    public function testAnUpdateScriptAddsEachIndexOnlyWhenItIsMissing(): void
    {
        foreach (self::EXPECTED as $name => $columns) {
            $scripts = array_filter(
                glob(self::root().'/setup/update/sql/*.sql') ?: [],
                static fn (string $path): bool => str_contains((string) file_get_contents($path), \sprintf('ADD INDEX `%s`', $name)),
            );
            self::assertCount(1, $scripts, \sprintf('Exactly one update script adds %s.', $name));

            $sql = (string) file_get_contents((string) reset($scripts));
            self::assertStringContainsString(
                \sprintf("`TABLE_NAME` = 'admin_log' AND `INDEX_NAME` = '%s'", $name),
                $sql,
                \sprintf('%s is guarded on information_schema, so the script can be replayed.', $name),
            );
            self::assertStringContainsString(
                \sprintf('ADD INDEX `%s` (%s)', $name, implode(', ', array_map(static fn (string $column): string => '`'.$column.'`', $columns))),
                $sql,
            );
        }
    }

    private static function root(): string
    {
        return \dirname(__DIR__, 4);
    }
}
