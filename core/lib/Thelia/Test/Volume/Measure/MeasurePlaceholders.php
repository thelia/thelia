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
use Thelia\Test\Volume\VolumeDatasetGenerator;
use Thelia\Test\Volume\VolumeDatasetManifest;

/**
 * The values a measure plan names in braces, read from the dataset: the newest product and order,
 * the category holding the most products, the customer with the most orders, and the last page of
 * each back-office list.
 */
final readonly class MeasurePlaceholders
{
    /**
     * @param int $backOfficePageSize rows per page of the back-office lists of the theme measured; 0 leaves out
     *                                the last-page placeholders
     *
     * @return array<string, string|int>
     */
    public static function of(ConnectionInterface $connection, VolumeDatasetManifest $manifest, int $backOfficePageSize): array
    {
        $product = $manifest->range('product') ?? [0, 0];
        $category = $manifest->range('category') ?? [0, 0];
        $order = $manifest->range('order') ?? [0, 0];
        $customer = $manifest->range('customer') ?? [0, 0];
        $locale = (string) self::scalar($connection, 'SELECT locale FROM lang ORDER BY by_default DESC, id LIMIT 1');

        $categoryId = (int) self::scalar(
            $connection,
            'SELECT category_id FROM product_category WHERE category_id BETWEEN ? AND ? GROUP BY category_id ORDER BY COUNT(*) DESC, category_id LIMIT 1',
            $category,
        );
        $customerId = (int) self::scalar(
            $connection,
            'SELECT customer_id FROM `order` WHERE id BETWEEN ? AND ? GROUP BY customer_id ORDER BY COUNT(*) DESC, customer_id LIMIT 1',
            $order,
        );
        if (0 === $customerId) {
            $customerId = $customer[1];
        }

        $placeholders = [
            'locale' => $locale,
            'product_id' => $product[1],
            'product_url' => self::url($connection, 'product', $product[1], $locale),
            'category_id' => $categoryId,
            'category_url' => self::url($connection, 'category', $categoryId, $locale),
            'category_products' => (int) self::scalar($connection, 'SELECT COUNT(*) FROM product_category WHERE category_id = ?', [$categoryId]),
            'order_id' => $order[1],
            'customer_id' => $customerId,
            'customer_email' => (string) self::scalar($connection, 'SELECT email FROM customer WHERE id = ?', [$customerId]),
            'customer_password' => VolumeDatasetGenerator::CUSTOMER_PASSWORD,
        ];

        if ($backOfficePageSize > 0) {
            foreach (['products' => 'product', 'orders' => 'order', 'customers' => 'customer'] as $list => $table) {
                $rows = (int) self::scalar($connection, \sprintf('SELECT COUNT(*) FROM `%s`', $table));
                $placeholders['admin_'.$list.'_last_page'] = max(1, (int) ceil($rows / $backOfficePageSize));
            }
        }

        return $placeholders;
    }

    private static function url(ConnectionInterface $connection, string $view, int $id, string $locale): string
    {
        $url = self::scalar($connection, 'SELECT url FROM rewriting_url WHERE view = ? AND view_id = ? AND view_locale = ? AND redirected IS NULL ORDER BY id DESC LIMIT 1', [$view, (string) $id, $locale]);

        return '/'.((string) $url);
    }

    /**
     * @param list<int|string> $parameters
     */
    private static function scalar(ConnectionInterface $connection, string $sql, array $parameters = []): string|int|null
    {
        $statement = $connection->prepare($sql);
        $statement->execute($parameters);
        $row = $statement->fetch(\PDO::FETCH_NUM);

        return \is_array($row) ? $row[0] : null;
    }
}
