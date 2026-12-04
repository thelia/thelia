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

namespace Thelia\Tests\Integration\Test\Volume;

use Symfony\Component\Filesystem\Filesystem;
use Thelia\Test\IntegrationTestCase;
use Thelia\Test\Volume\Command\GenerateVolumeDatasetCommand;
use Thelia\Test\Volume\Measure\MeasurePlaceholders;
use Thelia\Test\Volume\VolumeDatasetGenerator;
use Thelia\Test\Volume\VolumeDatasetManifest;
use Thelia\Test\Volume\VolumeDatasetOptions;

final class MeasurePlaceholdersTest extends IntegrationTestCase
{
    private string $mediaDirectory;

    private VolumeDatasetManifest $manifest;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mediaDirectory = sys_get_temp_dir().'/volume-dataset-'.bin2hex(random_bytes(4)).'/';
        (new Filesystem())->mkdir($this->mediaDirectory.'images/product');
        $this->manifest = (new VolumeDatasetGenerator($this->getPropelConnection(), $this->mediaDirectory, GenerateVolumeDatasetCommand::IMAGE_SOURCE_DIRECTORY, 7))
            ->generate(new VolumeDatasetOptions(
                products: 40,
                orders: 30,
                customers: 6,
                categoryDepth: 2,
                categoriesPerLevel: 2,
                locales: ['en_US', 'fr_FR'],
                currencyCodes: ['EUR', 'USD'],
                seed: 306,
                images: 3,
            ));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->mediaDirectory);

        parent::tearDown();
    }

    public function testTheNewestProductAndOrderAreNamedWithTheUrlOfTheProductInTheDefaultLocale(): void
    {
        $placeholders = MeasurePlaceholders::of($this->getPropelConnection(), $this->manifest, 25);
        $newestProduct = $this->manifest->range('product')[1] ?? 0;

        self::assertSame($newestProduct, $placeholders['product_id']);
        self::assertSame('VOL-P0000040', $this->text('SELECT ref FROM product WHERE id = ?', [$newestProduct]));
        self::assertSame($this->manifest->range('order')[1] ?? 0, $placeholders['order_id']);
        self::assertSame($this->text('SELECT locale FROM lang WHERE by_default = 1'), $placeholders['locale']);
        self::assertSame(
            '/'.$this->text("SELECT url FROM rewriting_url WHERE view = 'product' AND view_id = ? AND view_locale = ? AND redirected IS NULL", [(string) $newestProduct, $placeholders['locale']]),
            $placeholders['product_url'],
        );
        self::assertSame(VolumeDatasetGenerator::CUSTOMER_PASSWORD, $placeholders['customer_password']);
    }

    public function testTheCategoryWithTheMostProductsAndTheCustomerWithTheMostOrdersAreNamed(): void
    {
        $placeholders = MeasurePlaceholders::of($this->getPropelConnection(), $this->manifest, 25);
        [$firstCategory, $lastCategory] = $this->manifest->range('category') ?? [0, 0];
        [$firstOrder, $lastOrder] = $this->manifest->range('order') ?? [0, 0];

        $largest = $this->number('SELECT MAX(n) FROM (SELECT COUNT(*) n FROM product_category WHERE category_id BETWEEN ? AND ? GROUP BY category_id) c', [$firstCategory, $lastCategory]);
        self::assertSame($largest, $placeholders['category_products']);
        self::assertSame($largest, $this->number('SELECT COUNT(*) FROM product_category WHERE category_id = ?', [$placeholders['category_id']]));
        self::assertStringStartsWith('/', (string) $placeholders['category_url']);
        self::assertNotSame('/', $placeholders['category_url']);

        $mostOrders = $this->number('SELECT MAX(n) FROM (SELECT COUNT(*) n FROM `order` WHERE id BETWEEN ? AND ? GROUP BY customer_id) o', [$firstOrder, $lastOrder]);
        self::assertGreaterThan(1, $mostOrders);
        self::assertSame($mostOrders, $this->number('SELECT COUNT(*) FROM `order` WHERE id BETWEEN ? AND ? AND customer_id = ?', [$firstOrder, $lastOrder, $placeholders['customer_id']]));
        self::assertSame($this->text('SELECT email FROM customer WHERE id = ?', [$placeholders['customer_id']]), $placeholders['customer_email']);
    }

    public function testTheLastPagesOfTheBackOfficeListsAreCountedWithThePageSizeOfThePlan(): void
    {
        $placeholders = MeasurePlaceholders::of($this->getPropelConnection(), $this->manifest, 7);

        self::assertSame((int) ceil($this->number('SELECT COUNT(*) FROM product') / 7), $placeholders['admin_products_last_page']);
        self::assertSame((int) ceil($this->number('SELECT COUNT(*) FROM `order`') / 7), $placeholders['admin_orders_last_page']);
        self::assertSame((int) ceil($this->number('SELECT COUNT(*) FROM customer') / 7), $placeholders['admin_customers_last_page']);
        self::assertGreaterThan(5, $placeholders['admin_products_last_page']);

        $withoutPageSize = MeasurePlaceholders::of($this->getPropelConnection(), $this->manifest, 0);
        self::assertArrayNotHasKey('admin_products_last_page', $withoutPageSize);
    }

    /**
     * @param list<int|string> $parameters
     */
    private function number(string $sql, array $parameters = []): int
    {
        return (int) $this->text($sql, $parameters);
    }

    /**
     * @param list<int|string> $parameters
     */
    private function text(string $sql, array $parameters = []): string
    {
        $statement = $this->getPropelConnection()->prepare($sql);
        $statement->execute($parameters);

        return (string) $statement->fetch(\PDO::FETCH_NUM)[0];
    }
}
