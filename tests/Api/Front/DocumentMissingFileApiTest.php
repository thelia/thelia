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

use Symfony\Component\Filesystem\Filesystem;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Product;
use Thelia\Model\ProductDocument;
use Thelia\Test\ApiTestCase;

final class DocumentMissingFileApiTest extends ApiTestCase
{
    private ?string $documentCacheDirectory = null;

    protected function tearDown(): void
    {
        if (null !== $this->documentCacheDirectory) {
            (new Filesystem())->remove($this->documentCacheDirectory);
        }

        ConfigQuery::resetCache();
        parent::tearDown();
    }

    public function testFrontCollectionGivesNoAddressToADocumentWhoseFileIsMissing(): void
    {
        $this->useAFreshDocumentCache();
        $product = $this->createProduct();
        $this->createDocument($product, \sprintf('missing-%s.pdf', bin2hex(random_bytes(6))));

        $response = $this->jsonRequest('GET', '/api/front/product_documents?product.id='.$product->getId());

        self::assertJsonResponseSuccessful($response);

        $data = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertCount(1, $data['hydra:member']);
        self::assertNull($data['hydra:member'][0]['fileUrl'] ?? null);
    }

    private function useAFreshDocumentCache(): void
    {
        $cacheFromWebRoot = 'cache'.DS.uniqid('documents-test-');
        $this->documentCacheDirectory = THELIA_WEB_DIR.$cacheFromWebRoot;
        ConfigQuery::write('document_cache_dir_from_web_root', $cacheFromWebRoot);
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

    private function createDocument(Product $product, string $fileName): ProductDocument
    {
        $document = new ProductDocument();
        $document
            ->setProductId($product->getId())
            ->setLocale('en_US')
            ->setTitle('Missing file')
            ->setVisible(1)
            ->setPosition(1)
            ->setFile($fileName)
            ->save();

        return $document;
    }
}
