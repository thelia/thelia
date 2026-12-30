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

namespace Thelia\Tests\Api\Admin;

use Symfony\Component\Filesystem\Filesystem;
use Thelia\Model\ConfigQuery;
use Thelia\Model\ProductDocument;
use Thelia\Test\ApiTestCase;

/**
 * The admin API reads a hidden document without publishing its file, and hiding a document
 * through it withdraws the public copy.
 */
final class HiddenDocumentApiTest extends ApiTestCase
{
    private ProductDocument $document;

    private string $storedFile;

    private string $cacheDirectory;

    /** @var array<string, string> */
    private array $settings = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['document_cache_dir_from_web_root'] as $name) {
            $this->settings[$name] = (string) ConfigQuery::read($name);
        }

        $factory = $this->createFixtureFactory();
        $product = $factory->product($factory->category(), $factory->taxRule(), $factory->currency());
        $this->document = (new ProductDocument())->setProductId($product->getId())->setFile(uniqid('notice-').'.txt')->setVisible(0);
        $this->document->save($this->getPropelConnection());
        $this->storedFile = $this->document->getUploadDir().\DIRECTORY_SEPARATOR.$this->document->getFile();
        (new Filesystem())->dumpFile($this->storedFile, 'notice');

        $fromWebRoot = 'cache'.\DIRECTORY_SEPARATOR.uniqid('documents-test-');
        $this->cacheDirectory = THELIA_WEB_DIR.$fromWebRoot;
        ConfigQuery::write('document_cache_dir_from_web_root', $fromWebRoot);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove([$this->storedFile, $this->cacheDirectory]);
        // The configuration cache is a file: the next test reads what this one wrote.
        array_walk($this->settings, static fn (string $value, string $name) => ConfigQuery::write($name, $value));
        ConfigQuery::resetCache();

        parent::tearDown();
    }

    public function testAHiddenDocumentIsReadAtItsAdminAddress(): void
    {
        $token = $this->authenticateAsAdmin();
        $uri = '/api/admin/product_documents/'.$this->document->getId();
        $published = $this->cacheDirectory.'/product/'.$this->document->getFile();

        self::assertStringEndsWith($uri.'/file', $this->fileUrlOf($uri, $token));
        self::assertFileDoesNotExist($published);
        self::assertSame(200, $this->jsonRequest('GET', $uri.'/file', token: $token)->getStatusCode());

        $this->show($uri, $token, true);
        self::assertStringEndsWith('/product/'.$this->document->getFile(), $this->fileUrlOf($uri, $token));
        self::assertFileExists($published);

        $this->show($uri, $token, false);
        self::assertFileDoesNotExist($published);
        self::assertStringEndsWith($uri.'/file', $this->fileUrlOf($uri, $token));
        self::assertFileDoesNotExist($published);
    }

    public function testAHiddenDocumentWithoutItsFileHasNoAddress(): void
    {
        (new Filesystem())->remove($this->storedFile);

        self::assertSame('', $this->fileUrlOf('/api/admin/product_documents/'.$this->document->getId(), $this->authenticateAsAdmin()));
    }

    private function show(string $uri, string $token, bool $visible): void
    {
        self::assertJsonResponseSuccessful($this->jsonRequest('PATCH', $uri, ['visible' => $visible], $token, 'merge-patch+json'));
    }

    private function fileUrlOf(string $uri, string $token): string
    {
        $response = $this->jsonRequest('GET', $uri, token: $token);
        self::assertJsonResponseSuccessful($response);

        return (string) (json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR)['fileUrl'] ?? '');
    }
}
