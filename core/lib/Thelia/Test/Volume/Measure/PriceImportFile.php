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

namespace Thelia\Test\Volume\Measure;

use Propel\Runtime\Connection\ConnectionInterface;
use Thelia\Test\Volume\VolumeDatasetManifest;

/**
 * The file the price import of a measure campaign reads: every price of the dataset, in every
 * currency, as the dataset holds it. The import reads, checks and compares each row as it would a
 * merchant's file, and finds nothing to write, so the dataset measured stays the same.
 */
final readonly class PriceImportFile
{
    /**
     * @return int rows written, header left out
     */
    public static function write(ConnectionInterface $connection, VolumeDatasetManifest $manifest, string $file): int
    {
        $range = $manifest->range('product_sale_elements')
            ?? throw new \RuntimeException('The volume dataset holds no combination to import prices for.');

        $handle = fopen($file, 'w');
        if (false === $handle) {
            throw new \RuntimeException(\sprintf('Cannot write the price import file %s.', $file));
        }

        try {
            fputcsv($handle, ['id', 'price', 'promo_price', 'currency'], escape: '');
            $statement = $connection->prepare(
                'SELECT pp.product_sale_elements_id, pp.price, pp.promo_price, c.code FROM product_price pp JOIN currency c ON c.id = pp.currency_id WHERE pp.product_sale_elements_id BETWEEN ? AND ? ORDER BY pp.product_sale_elements_id, c.code',
            );
            $statement->execute($range);
            $rows = 0;
            while (false !== $row = $statement->fetch(\PDO::FETCH_NUM)) {
                fputcsv($handle, $row, escape: '');
                ++$rows;
            }
        } finally {
            fclose($handle);
        }

        return $rows;
    }
}
