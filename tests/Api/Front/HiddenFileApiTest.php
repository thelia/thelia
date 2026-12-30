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

use Propel\Runtime\ActiveRecord\ActiveRecordInterface;
use Thelia\Model\BrandDocument;
use Thelia\Model\BrandImage;
use Thelia\Model\CategoryDocument;
use Thelia\Model\CategoryImage;
use Thelia\Model\ContentDocument;
use Thelia\Model\ContentImage;
use Thelia\Model\ModuleImage;
use Thelia\Model\ModuleQuery;
use Thelia\Model\Product;
use Thelia\Model\ProductDocument;
use Thelia\Model\ProductImage;
use Thelia\Model\ProductSaleElementsProductImage;
use Thelia\Test\ApiTestCase;
use Thelia\Test\FixtureFactory;

/**
 * The public API serves the images and the documents the shop shows. The admin API reads the
 * hidden ones too.
 */
final class HiddenFileApiTest extends ApiTestCase
{
    private const string FILE = 'hidden-file-api-test.txt';

    private FixtureFactory $factory;

    private Product $product;

    /** @var list<string> */
    private array $writtenFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->factory = $this->createFixtureFactory();
        $this->product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), $this->factory->currency());
    }

    protected function tearDown(): void
    {
        foreach ($this->writtenFiles as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    public function testAHiddenFileIsNotOnTheFrontApi(): void
    {
        foreach (['product_images', 'product_documents', 'category_images', 'category_documents', 'content_images', 'content_documents', 'brand_images', 'brand_documents', 'module_images'] as $endpoint) {
            $shown = $this->fileOf($endpoint, 1);
            $hidden = $this->fileOf($endpoint, 0);

            self::assertSame(200, $this->statusOf('/api/front/'.$endpoint.'/'.$shown), $endpoint);
            self::assertSame(404, $this->statusOf('/api/front/'.$endpoint.'/'.$hidden), $endpoint);

            $ids = $this->idsOf('/api/front/'.$endpoint);
            self::assertContains($shown, $ids, $endpoint);
            self::assertNotContains($hidden, $ids, $endpoint);

            // The filter is the caller's, the rule is the shop's.
            self::assertSame([], $this->idsOf('/api/front/'.$endpoint.'?visible=false'), $endpoint);
        }
    }

    public function testTheContentOfAHiddenDocumentIsServedToTheBackOfficeAlone(): void
    {
        $shown = $this->fileOf('product_documents', 1);
        $hidden = $this->fileOf('product_documents', 0);
        $this->writeAFile(new ProductDocument());

        self::assertSame(200, $this->statusOf('/api/front/product_documents/'.$shown.'/file'));
        self::assertSame(404, $this->statusOf('/api/front/product_documents/'.$hidden.'/file'));

        $customer = $this->factory->customer($this->factory->customerTitle(), ['password' => 'password']);
        self::assertSame(404, $this->statusOf('/api/front/product_documents/'.$hidden.'/file', $this->authenticateAsCustomer($customer)));

        $token = $this->authenticateAsAdmin();
        self::assertSame(200, $this->statusOf('/api/admin/product_documents/'.$hidden.'/file', $token));
        self::assertContains($hidden, $this->idsOf('/api/admin/product_documents?visible=false', $token));
    }

    public function testTheLinkOfASaleElementFollowsItsImage(): void
    {
        $saleElementsId = (int) $this->product->getDefaultSaleElements()->getId();
        $links = [];

        foreach ([1, 0] as $visible) {
            $link = (new ProductSaleElementsProductImage())->setProductSaleElementsId($saleElementsId)->setProductImageId($this->fileOf('product_images', $visible));
            $link->save($this->getPropelConnection());
            $links[$visible] = (int) $link->getId();
        }

        $uri = '/api/front/product_sale_elements_product_image';
        self::assertSame([$links[1]], $this->idsOf($uri.'?productSaleElementsId='.$saleElementsId));
        self::assertSame(200, $this->statusOf($uri.'/'.$links[1]));
        self::assertSame(404, $this->statusOf($uri.'/'.$links[0]));
    }

    /**
     * The page of the product shows the poster of its videos, in the gallery or not.
     */
    public function testAHiddenImageStaysReachableAsThePosterOfAShownVideo(): void
    {
        $poster = $this->fileOf('product_images', 0);
        $this->writeAFile(new ProductImage());
        $video = $this->factory->productVideo($this->product);
        $video->setThumbnailImageId($poster)->setVisible(1)->save($this->getPropelConnection());

        self::assertSame(200, $this->statusOf('/api/front/product_images/'.$poster));
        self::assertSame(200, $this->statusOf('/api/front/product_images/'.$poster.'/file'));
        self::assertNotContains($poster, $this->idsOf('/api/front/product_images'), 'the gallery leaves it out');

        $video->setVisible(0)->save($this->getPropelConnection());
        self::assertSame(404, $this->statusOf('/api/front/product_images/'.$poster));

        $video->setVisible(1)->save($this->getPropelConnection());
        $this->product->setVisible(0)->save($this->getPropelConnection());
        self::assertSame(404, $this->statusOf('/api/front/product_images/'.$poster), 'a product taken offline takes everything with it');
    }

    private function fileOf(string $endpoint, int $visible): int
    {
        $row = match ($endpoint) {
            'product_images' => (new ProductImage())->setProductId($this->product->getId()),
            'product_documents' => (new ProductDocument())->setProductId($this->product->getId()),
            'category_images' => (new CategoryImage())->setCategoryId($this->product->getDefaultCategoryId()),
            'category_documents' => (new CategoryDocument())->setCategoryId($this->product->getDefaultCategoryId()),
            'brand_images' => (new BrandImage())->setBrandId($this->factory->brand()->getId()),
            'brand_documents' => (new BrandDocument())->setBrandId($this->factory->brand()->getId()),
            'module_images' => (new ModuleImage())->setModuleId((int) ModuleQuery::create()->findOne()?->getId()),
            'content_images' => (new ContentImage())->setContentId($this->contentId()),
            'content_documents' => (new ContentDocument())->setContentId($this->contentId()),
        };
        $row->setFile(self::FILE)->setVisible($visible);
        \assert($row instanceof ActiveRecordInterface);
        $row->save($this->getPropelConnection());

        return (int) $row->getId();
    }

    private function contentId(): int
    {
        return (int) $this->factory->content($this->factory->folder())->getId();
    }

    private function writeAFile(ProductDocument|ProductImage $media): void
    {
        $directory = $media->getUploadDir();

        if (!is_dir($directory)) {
            mkdir($directory, 0o777, true);
        }

        $this->writtenFiles[] = $directory.\DIRECTORY_SEPARATOR.self::FILE;
        file_put_contents($directory.\DIRECTORY_SEPARATOR.self::FILE, 'content');
    }

    private function statusOf(string $uri, ?string $token = null): int
    {
        return $this->jsonRequest('GET', $uri, token: $token)->getStatusCode();
    }

    /**
     * @return list<int>
     */
    private function idsOf(string $uri, ?string $token = null): array
    {
        $response = $this->jsonRequest('GET', $uri.(str_contains($uri, '?') ? '&' : '?').'itemsPerPage=500', token: $token);
        self::assertJsonResponseSuccessful($response);

        return array_map(
            static fn (array $member): int => (int) basename((string) $member['@id']),
            json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR)['hydra:member'],
        );
    }
}
