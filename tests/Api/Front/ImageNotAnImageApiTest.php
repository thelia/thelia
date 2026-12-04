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

namespace Thelia\Tests\Api\Front;

use PHPUnit\Framework\Attributes\DataProvider;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Product;
use Thelia\Model\ProductImage;
use Thelia\Test\ApiTestCase;

/**
 * The image cache refuses to publish a stored file that is not an image. The
 * API gives that image no address, as it does for a missing file, instead of
 * failing the whole collection, and so every page that reads it.
 */
final class ImageNotAnImageApiTest extends ApiTestCase
{
    private ?string $sourceFile = null;

    protected function tearDown(): void
    {
        if (null !== $this->sourceFile && is_file($this->sourceFile)) {
            unlink($this->sourceFile);
        }

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notAnImage(): iterable
    {
        yield 'empty file' => [''];
        yield 'text file' => ['not an image'];
    }

    #[DataProvider('notAnImage')]
    public function testFrontCollectionGivesNoAddressToAFileThatIsNotAnImage(string $content): void
    {
        $product = $this->createProduct();
        $fileName = \sprintf('not-an-image-%s.png', bin2hex(random_bytes(6)));
        $this->sourceFile = $this->productImageDirectory().$fileName;
        file_put_contents($this->sourceFile, $content);
        $this->createImage($product, $fileName);

        $response = $this->jsonRequest('GET', '/api/front/product_images?product.id='.$product->getId());

        self::assertJsonResponseSuccessful($response);

        $data = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertCount(1, $data['hydra:member']);
        self::assertNull($data['hydra:member'][0]['fileUrl'] ?? null);
    }

    private function productImageDirectory(): string
    {
        $libraryPath = ConfigQuery::read('images_library_path');
        $directory = null === $libraryPath
            ? THELIA_LOCAL_DIR.'media'.DS.'images'
            : THELIA_ROOT.$libraryPath;
        $directory .= '/product/';

        if (!is_dir($directory)) {
            mkdir($directory, 0o775, true);
        }

        return $directory;
    }

    private function createProduct(): Product
    {
        $factory = $this->createFixtureFactory();

        return $factory->product(
            $factory->category(),
            $factory->taxRule(),
            $factory->currency(),
        );
    }

    private function createImage(Product $product, string $fileName): ProductImage
    {
        $image = new ProductImage();
        $image
            ->setProductId($product->getId())
            ->setLocale('en_US')
            ->setTitle('Not an image')
            ->setVisible(1)
            ->setPosition(1)
            ->setFile($fileName)
            ->save();

        return $image;
    }
}
