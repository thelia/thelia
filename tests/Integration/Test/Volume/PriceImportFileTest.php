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
use Symfony\Component\HttpFoundation\File\File;
use Thelia\Domain\DataTransfer\ImportHandler;
use Thelia\Test\IntegrationTestCase;
use Thelia\Test\Volume\Command\GenerateVolumeDatasetCommand;
use Thelia\Test\Volume\Measure\PriceImportFile;
use Thelia\Test\Volume\VolumeDatasetFingerprint;
use Thelia\Test\Volume\VolumeDatasetGenerator;
use Thelia\Test\Volume\VolumeDatasetManifest;
use Thelia\Test\Volume\VolumeDatasetOptions;

final class PriceImportFileTest extends IntegrationTestCase
{
    private string $directory;

    private VolumeDatasetManifest $manifest;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().'/volume-dataset-'.bin2hex(random_bytes(4)).'/';
        (new Filesystem())->mkdir($this->directory.'images/product');
        $this->manifest = (new VolumeDatasetGenerator($this->getPropelConnection(), $this->directory, GenerateVolumeDatasetCommand::IMAGE_SOURCE_DIRECTORY, 7))
            ->generate(new VolumeDatasetOptions(
                products: 20,
                orders: 0,
                customers: 0,
                categoryDepth: 1,
                categoriesPerLevel: 2,
                locales: ['en_US', 'fr_FR'],
                currencyCodes: ['EUR', 'USD'],
                seed: 306,
                images: 1,
            ));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);

        parent::tearDown();
    }

    public function testThePriceImportReadsEveryPriceOfTheDatasetAndLeavesItAsItWas(): void
    {
        $before = VolumeDatasetFingerprint::of($this->getPropelConnection());
        $file = $this->directory.'prices.csv';

        $rows = PriceImportFile::write($this->getPropelConnection(), $this->manifest, $file);

        [$first, $last] = $this->manifest->range('product_sale_elements') ?? [0, 0];
        $statement = $this->getPropelConnection()->prepare('SELECT COUNT(*) FROM product_price WHERE product_sale_elements_id BETWEEN ? AND ?');
        $statement->execute([$first, $last]);
        self::assertSame((int) $statement->fetchColumn(), $rows);
        self::assertGreaterThan(20, $rows);

        $handler = $this->getService(ImportHandler::class);
        $import = $handler->getImportByRef('thelia.import.price');
        self::assertNotNull($import);
        $event = $handler->import($import, new File($file));

        self::assertSame([], $event->getErrors());
        self::assertSame($rows, $event->getImport()->getImportedRows());
        self::assertSame($before->tables, VolumeDatasetFingerprint::of($this->getPropelConnection())->tables);
    }
}
