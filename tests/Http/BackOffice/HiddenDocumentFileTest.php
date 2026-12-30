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

namespace Thelia\Tests\Http\BackOffice;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Model\Admin;
use Thelia\Model\ConfigQuery;
use Thelia\Model\ProductDocument;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The back office opens a hidden document at an address of its own, which answers a signed-in
 * administrator alone.
 */
final class HiddenDocumentFileTest extends WebIntegrationTestCase
{
    private AdminSessionInjector $injector;

    private FixtureFactory $factory;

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

        $this->injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);

        $this->factory = new FixtureFactory($this->getPropelConnection());
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), $this->factory->currency());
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
        $this->injector->clear();
        (new Filesystem())->remove([$this->storedFile, $this->cacheDirectory]);
        // The configuration cache is a file: the next test reads what this one wrote.
        array_walk($this->settings, static fn (string $value, string $name) => ConfigQuery::write($name, $value));
        ConfigQuery::resetCache();

        parent::tearDown();
    }

    public function testTheDocumentsTabPublishesNothingAndItsLinkOpensTheFile(): void
    {
        $this->signIn($this->factory->admin());

        $this->client->request('GET', \sprintf('/admin/document/type/product/%d/list-ajax', $this->document->getProductId()));
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString((string) $this->document->getFile(), (string) $this->client->getResponse()->getContent());

        $page = $this->client->request('GET', \sprintf('/admin/document/type/product/%d/update', $this->document->getId()));
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertFileDoesNotExist($this->cacheDirectory.'/product/'.$this->document->getFile());

        $link = $page->filter('[data-testid="bo-document-preview"]');
        self::assertCount(1, $link);
        self::assertStringEndsWith($this->address(), (string) $link->attr('href'));

        $this->client->request('GET', (string) $link->attr('href'));
        $response = $this->client->getResponse();
        self::assertSame(200, $response->getStatusCode());
        self::assertInstanceOf(BinaryFileResponse::class, $response);
        self::assertSame(realpath($this->storedFile), $response->getFile()->getRealPath());
        self::assertStringStartsWith('attachment', (string) $response->headers->get('Content-Disposition'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        self::assertStringNotContainsString('public', (string) $response->headers->get('Cache-Control'));
    }

    public function testAVisitorIsSentToTheLoginPage(): void
    {
        $this->client->request('GET', $this->address());
        $response = $this->client->getResponse();

        self::assertSame(302, $response->getStatusCode());
        self::assertStringContainsString('/admin/login?_target_path='.rawurlencode($this->address()), (string) $response->headers->get('Location'));
    }

    public function testAnAdministratorWithoutTheRightToSeeTheProductsIsRefused(): void
    {
        $this->signIn($this->factory->restrictedAdmin([AdminResources::CONTENT => [AccessManager::VIEW]]));

        $this->client->request('GET', $this->address());
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
    }

    private function signIn(Admin $admin): void
    {
        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);
    }

    private function address(): string
    {
        return \sprintf('/admin/document/product/%d/file', $this->document->getId());
    }
}
