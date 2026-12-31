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
use Thelia\Model\Brand;
use Thelia\Model\BrandDocument;
use Thelia\Model\BrandImage;
use Thelia\Model\ProductDocument;
use Thelia\Model\ProductImage;
use Thelia\Test\ApiTestCase;

/**
 * The images and the documents of a brand have their own addresses on the front API, as those
 * of a product do, and follow the brand when it is taken offline.
 */
final class BrandMediaApiTest extends ApiTestCase
{
    /** @var list<string> */
    private array $writtenFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->writtenFiles as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function endpoints(): iterable
    {
        yield 'images' => ['images'];
        yield 'documents' => ['documents'];
    }

    #[DataProvider('endpoints')]
    public function testTheMediaOfAnOnlineBrandAreServed(string $endpoint): void
    {
        $brand = $this->createFixtureFactory()->brand();
        $media = $this->mediaOf($brand, $endpoint);
        $uri = '/api/front/brand_'.$endpoint;

        self::assertContains((int) $media->getId(), $this->idsOf($uri));
        self::assertSame([(int) $media->getId()], $this->idsOf($uri.'?brand.id='.$brand->getId()));

        $item = $this->read($uri.'/'.$media->getId());
        self::assertSame($uri.'/'.$media->getId(), $item['@id']);
        self::assertSame($media->getFile(), $item['file']);
        self::assertNotEmpty($item['fileUrl']);
        self::assertSame(200, $this->statusOf($uri.'/'.$media->getId().'/file'));
    }

    #[DataProvider('endpoints')]
    public function testTheMediaOfABrandTakenOfflineAreNotServed(string $endpoint): void
    {
        $brand = $this->createFixtureFactory()->brand(['visible' => 0]);
        $media = $this->mediaOf($brand, $endpoint);
        $uri = '/api/front/brand_'.$endpoint;

        self::assertSame(404, $this->statusOf($uri.'/'.$media->getId()));
        self::assertSame(404, $this->statusOf($uri.'/'.$media->getId().'/file'));
        self::assertNotContains((int) $media->getId(), $this->idsOf($uri));
        self::assertSame([], $this->idsOf($uri.'?brand.id='.$brand->getId()));
    }

    /**
     * A file the merchant hid is on the admin API alone.
     */
    #[DataProvider('endpoints')]
    public function testTheHiddenMediaOfABrandAreNotServed(string $endpoint): void
    {
        $media = $this->mediaOf($this->createFixtureFactory()->brand(), $endpoint);
        $media->setVisible(0)->save($this->getPropelConnection());
        $uri = '/api/front/brand_'.$endpoint;

        self::assertSame(404, $this->statusOf($uri.'/'.$media->getId()));
        self::assertSame(404, $this->statusOf($uri.'/'.$media->getId().'/file'));
        self::assertNotContains((int) $media->getId(), $this->idsOf($uri));
        self::assertSame(200, $this->statusOf('/api/admin/brand_'.$endpoint.'/'.$media->getId().'/file', $this->authenticateAsAdmin()));
    }

    /**
     * The two families answer alike, down to the row the file belongs to.
     */
    #[DataProvider('endpoints')]
    public function testTheMediaOfABrandReadAsThoseOfAProduct(string $endpoint): void
    {
        $factory = $this->createFixtureFactory();
        $product = $factory->product($factory->category(), $factory->taxRule(), $factory->currency());
        $ofProduct = 'images' === $endpoint ? new ProductImage() : new ProductDocument();
        $ofProduct->setProductId($product->getId());
        $this->store($ofProduct, $endpoint);
        $brand = $factory->brand();
        $ofBrand = $this->mediaOf($brand, $endpoint);

        $answers = [];

        foreach (['product' => [$ofProduct, $product], 'brand' => [$ofBrand, $brand]] as $owner => [$media, $row]) {
            $uri = '/api/front/'.$owner.'_'.$endpoint;
            $item = $this->read($uri.'/'.$media->getId());
            $link = $item[$owner] ?? null;
            self::assertSame('/api/front/'.$owner.'s/'.$row->getId(), \is_array($link) ? $link['@id'] : $link, 'the row a file belongs to');
            unset($item[$owner]);
            $keys = array_keys($item);
            sort($keys);
            $answers[$owner] = [$keys, \is_array($link)];
        }

        self::assertSame($answers['product'], $answers['brand']);
    }

    #[DataProvider('endpoints')]
    public function testTheAdminApiReadsTheMediaOfEveryBrand(string $endpoint): void
    {
        $media = $this->mediaOf($this->createFixtureFactory()->brand(['visible' => 0]), $endpoint);
        $uri = '/api/admin/brand_'.$endpoint;
        $token = $this->authenticateAsAdmin();

        self::assertContains((int) $media->getId(), $this->idsOf($uri, $token));
        $item = $this->read($uri.'/'.$media->getId(), $token);
        self::assertSame((int) $media->getId(), $item['id']);
        self::assertArrayHasKey('brand', $item);
        self::assertSame(200, $this->statusOf($uri.'/'.$media->getId().'/file', $token));
        self::assertSame(401, $this->statusOf($uri));

        // A client that sends back what it read, whole or in part, keeps the brand.
        foreach (['PATCH' => [['visible' => false], 'merge-patch+json'], 'PUT' => [array_diff_key($item, ['uploadConstraints' => true]), 'jsonld']] as $method => [$body, $format]) {
            $response = $this->jsonRequest($method, $uri.'/'.$media->getId(), $body, $token, $format);
            self::assertJsonResponseSuccessful($response);
            self::assertSame($item['brand'], $this->read($uri.'/'.$media->getId(), $token)['brand'], $method);
        }
    }

    private function mediaOf(Brand $brand, string $endpoint): BrandImage|BrandDocument
    {
        $media = 'images' === $endpoint ? new BrandImage() : new BrandDocument();
        $media->setBrandId($brand->getId());
        $this->store($media, $endpoint);

        return $media;
    }

    private function store(BrandImage|BrandDocument|ProductImage|ProductDocument $media, string $endpoint): void
    {
        $name = 'brand-media-'.bin2hex(random_bytes(6)).('images' === $endpoint ? '.png' : '.txt');
        $directory = $media->getUploadDir();

        if (!is_dir($directory)) {
            mkdir($directory, 0o777, true);
        }

        $path = $directory.\DIRECTORY_SEPARATOR.$name;
        file_put_contents($path, 'images' === $endpoint
            ? (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true)
            : 'A document.');
        $this->writtenFiles[] = $path;

        $media->setFile($name)->setVisible(1)->save($this->getPropelConnection());
    }

    private function statusOf(string $uri, ?string $token = null): int
    {
        return $this->jsonRequest('GET', $uri, token: $token)->getStatusCode();
    }

    /**
     * @return array<string, mixed>
     */
    private function read(string $uri, ?string $token = null): array
    {
        $response = $this->jsonRequest('GET', $uri, token: $token);
        self::assertJsonResponseSuccessful($response);

        return json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    /**
     * @return list<int>
     */
    private function idsOf(string $uri, ?string $token = null): array
    {
        $members = $this->read($uri.(str_contains($uri, '?') ? '&' : '?').'itemsPerPage=500', $token)['hydra:member'];

        return array_map(static fn (array $member): int => (int) basename((string) $member['@id']), $members);
    }
}
