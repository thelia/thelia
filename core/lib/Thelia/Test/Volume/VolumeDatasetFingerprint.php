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

namespace Thelia\Test\Volume;

use Propel\Runtime\Connection\ConnectionInterface;

/**
 * A digest of every row a volume dataset wrote, table by table in a fixed order, each table sorted
 * by its key. Two datasets with the same digest hold the same rows: it is how two generations with
 * the same options are shown to be identical, and how a report names the dataset it measured. The
 * digest of each table says which tables differ when two datasets do.
 *
 * A dataset is written after the rows the shop already holds, so its identifiers depend on them:
 * a visitor who opened a cart since the last generation moves every cart of the next one. The digest
 * reads an identifier of the dataset as its position in the range the dataset wrote, never as is.
 */
final readonly class VolumeDatasetFingerprint
{
    /**
     * Columns holding the identifier of a module. An install numbers its modules in the order it
     * finds them, so two fresh installs give a module two identifiers: the digest reads its code.
     */
    private const array MODULE_COLUMNS = ['order' => ['payment_module_id', 'delivery_module_id']];

    /**
     * Columns that point at another row without a foreign key in the schema, and the table of
     * that row. The foreign keys of the schema are read from the database.
     */
    private const array UNDECLARED_REFERENCES = [
        'category' => ['parent' => 'category', 'default_template_id' => 'template'],
        'order' => ['cart_id' => 'cart'],
        'order_product' => ['parent' => 'order_product', 'product_sale_elements_id' => 'product_sale_elements'],
    ];

    /** The row a URL rewrites is named by its view and its view_id. */
    private const array VIEW_TABLES = ['product' => 'product', 'category' => 'category'];

    /**
     * @param array<string, int>    $rows   rows read, per table
     * @param array<string, string> $tables digest of the rows of each table
     */
    public function __construct(
        public string $digest,
        public array $rows,
        public array $tables = [],
    ) {
    }

    public static function of(ConnectionInterface $connection): self
    {
        $manifest = VolumeDatasetManifest::load()
            ?? throw new \RuntimeException('No volume dataset in this database.');

        $moduleCodes = self::moduleCodes($connection);
        $references = self::references($connection);
        $ranges = $manifest->ranges();
        $context = hash_init('sha256');
        $rows = [];
        $tables = [];
        foreach (VolumeDatasetTables::TABLES as $table => [$keyColumn, $rangeTable, $orderBy]) {
            $condition = VolumeDatasetTables::condition($manifest, $table);
            if (null === $condition) {
                continue;
            }

            $columns = [$keyColumn => $rangeTable] + (self::UNDECLARED_REFERENCES[$table] ?? []) + ($references[$table] ?? []);
            $statement = $connection->prepare(\sprintf('SELECT * FROM `%s` WHERE %s ORDER BY %s', $table, $condition[0], $orderBy));
            $statement->execute($condition[1]);
            $count = 0;
            $tableContext = hash_init('sha256');
            hash_update($context, $table."\n");
            while (false !== $row = $statement->fetch(\PDO::FETCH_ASSOC)) {
                foreach (self::MODULE_COLUMNS[$table] ?? [] as $column) {
                    if (null !== $row[$column]) {
                        $row[$column] = $moduleCodes[(int) $row[$column]] ?? $row[$column];
                    }
                }
                foreach ($columns as $column => $target) {
                    $row[$column] = self::position($row[$column], $ranges[$target] ?? null);
                }
                if (isset($row['view'], $row['view_id'], self::VIEW_TABLES[$row['view']])) {
                    $row['view_id'] = self::position($row['view_id'], $ranges[self::VIEW_TABLES[$row['view']]] ?? null);
                }
                $line = json_encode(array_values($row), \JSON_THROW_ON_ERROR)."\n";
                hash_update($context, $line);
                hash_update($tableContext, $line);
                ++$count;
            }
            $rows[$table] = $count;
            $tables[$table] = hash_final($tableContext);
        }

        return new self(hash_final($context), $rows, $tables);
    }

    /**
     * An identifier the dataset wrote, read as its position in the range of its table; any other
     * value, a row of the shop or a missing one, as it is.
     *
     * @param array{0: int, 1: int}|null $range
     */
    private static function position(mixed $value, ?array $range): mixed
    {
        if (null === $range || null === $value || !is_numeric($value)) {
            return $value;
        }

        $identifier = (int) $value;

        return $identifier >= $range[0] && $identifier <= $range[1] ? '#'.($identifier - $range[0]) : $value;
    }

    /**
     * The foreign keys of the schema: per table, each column and the table it points at.
     *
     * @return array<string, array<string, string>>
     */
    private static function references(ConnectionInterface $connection): array
    {
        $statement = $connection->prepare(
            'SELECT TABLE_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME FROM information_schema.KEY_COLUMN_USAGE'
            .' WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL',
        );
        $statement->execute();
        $references = [];
        while (false !== $row = $statement->fetch(\PDO::FETCH_NUM)) {
            $references[(string) $row[0]][(string) $row[1]] = (string) $row[2];
        }

        return $references;
    }

    /**
     * @return array<int, string>
     */
    private static function moduleCodes(ConnectionInterface $connection): array
    {
        $statement = $connection->prepare('SELECT id, code FROM module');
        $statement->execute();
        $codes = [];
        while (false !== $row = $statement->fetch(\PDO::FETCH_NUM)) {
            $codes[(int) $row[0]] = (string) $row[1];
        }

        return $codes;
    }
}
