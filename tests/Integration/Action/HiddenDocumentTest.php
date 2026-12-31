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

namespace Thelia\Tests\Integration\Action;

use PHPUnit\Framework\Attributes\DataProvider;
use Propel\Runtime\ActiveRecord\ActiveRecordInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Thelia\Core\Event\Document\DocumentEvent;
use Thelia\Core\Event\File\FileCreateOrUpdateEvent;
use Thelia\Core\Event\File\FileToggleVisibilityEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\File\FileModelInterface;
use Thelia\Core\Install\Database;
use Thelia\Core\Install\Update;
use Thelia\Exception\DocumentException;
use Thelia\Log\AbstractTlogDestination;
use Thelia\Log\Tlog;
use Thelia\Model\BrandDocument;
use Thelia\Model\CategoryDocument;
use Thelia\Model\ConfigQuery;
use Thelia\Model\ContentDocument;
use Thelia\Model\FolderDocument;
use Thelia\Model\ProductDocument;
use Thelia\Model\ProductDocumentQuery;
use Thelia\Test\ActionIntegrationTestCase;

/**
 * The public document cache holds the documents the shop shows, and no other.
 */
final class HiddenDocumentTest extends ActionIntegrationTestCase
{
    private Filesystem $filesystem;

    private string $cacheDirectory;

    /** @var list<string> */
    private array $storedFiles = [];

    /** @var array<string, string> */
    private array $settings = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['document_cache_dir_from_web_root', 'documents_library_path', 'original_document_delivery_mode'] as $name) {
            $this->settings[$name] = (string) ConfigQuery::read($name);
        }

        $this->filesystem = new Filesystem();

        $fromWebRoot = 'cache'.DS.uniqid('documents-test-');
        $this->cacheDirectory = THELIA_WEB_DIR.$fromWebRoot;
        ConfigQuery::write('document_cache_dir_from_web_root', $fromWebRoot);
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove([...$this->storedFiles, $this->cacheDirectory]);
        // The configuration cache is a file: the next test reads what this one wrote.
        array_walk($this->settings, static fn (string $value, string $name) => ConfigQuery::write($name, $value));
        ConfigQuery::resetCache();
        // The next Tlog::getInstance() reads its configuration again.
        (new \ReflectionProperty(Tlog::class, 'instance'))->setValue(null, null);

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function typesAndDeliveryModes(): iterable
    {
        foreach (['brand', 'category', 'content', 'folder', 'product'] as $type) {
            foreach (['symlink', 'copy'] as $mode) {
                yield $type.', '.$mode => [$type, $mode];
            }
        }
    }

    #[DataProvider('typesAndDeliveryModes')]
    public function testADocumentIsPublicForAsLongAsItIsShown(string $type, string $mode): void
    {
        ConfigQuery::write('original_document_delivery_mode', $mode);
        $document = $this->document($type, 0, uniqid('Notice-').'.txt');
        $published = $this->publishedPathOf($document);
        $adminPath = \sprintf('/admin/document/%s/%d/file', $type, $document->getId());

        self::assertStringEndsWith($adminPath, $this->process($document)->getDocumentUrl());
        self::assertFileDoesNotExist($published);

        $document->setVisible(1)->save();
        self::assertStringEndsWith('/'.basename($published), $this->process($document)->getDocumentUrl());
        self::assertStringEqualsFile($published, 'notice');
        self::assertSame('symlink' === $mode, is_link($published));

        $document->setVisible(0)->save();
        self::assertFalse(is_link($published) || file_exists($published));
        self::assertStringEndsWith($adminPath, $this->process($document)->getDocumentUrl());
        self::assertFalse(is_link($published) || file_exists($published));
    }

    public function testTheVisibilitySwitchWithdrawsThePublicCopy(): void
    {
        $document = $this->document('product', 1, uniqid('notice-').'.txt');
        $this->process($document);
        self::assertFileExists($this->publishedPathOf($document));

        $this->dispatch(new FileToggleVisibilityEvent(ProductDocumentQuery::create(), $document->getId()), TheliaEvents::DOCUMENT_TOGGLE_VISIBILITY);

        self::assertFileDoesNotExist($this->publishedPathOf($document));
    }

    /**
     * An import may give the same file to two documents.
     */
    public function testAFileAShownDocumentSharesStaysPublic(): void
    {
        $file = uniqid('shared-').'.txt';
        $shown = $this->document('product', 1, $file);
        $hidden = $this->document('product', 1, $file);
        $this->process($shown);

        $hidden->setVisible(0)->save();
        self::assertFileExists($this->publishedPathOf($shown));
        self::assertStringEndsWith('/'.$file, $this->process($hidden)->getDocumentUrl());

        $shown->setVisible(0)->save();
        self::assertFileDoesNotExist($this->publishedPathOf($shown));
    }

    /**
     * The public name is in lower case: two files may ask for the same one.
     */
    #[DataProvider('deliveryModes')]
    public function testThePublicCopyOfAnotherFileOfTheSameNameStays(string $mode): void
    {
        ConfigQuery::write('original_document_delivery_mode', $mode);
        $name = uniqid('notice-').'.txt';
        $shown = $this->document('product', 1, $name, 'the shown one');
        $hidden = $this->document('product', 1, ucfirst($name), 'the hidden one');

        $this->process($shown);
        $hidden->setVisible(0)->save();
        self::assertStringEqualsFile($this->publishedPathOf($shown), 'the shown one');

        // Same names, the file published first being the one of the document now hidden.
        $this->filesystem->remove($this->cacheDirectory);
        $hidden->setVisible(1)->save();
        $this->process($hidden);
        $hidden->setVisible(0)->save();
        self::assertFileDoesNotExist($this->publishedPathOf($shown));
        $this->process($shown);
        self::assertStringEqualsFile($this->publishedPathOf($shown), 'the shown one');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function deliveryModes(): iterable
    {
        yield 'symlink' => ['symlink'];
        yield 'copy' => ['copy'];
    }

    public function testAMissingFileIsStillReported(): void
    {
        $document = $this->document('product', 0, uniqid('notice-').'.txt');
        $this->filesystem->remove($document->getUploadDir().DS.$document->getFile());

        $this->expectException(DocumentException::class);
        $this->process($document);
    }

    public function testAFileStoredOutsideTheDocumentsOfTheCoreIsPublished(): void
    {
        $file = uniqid('notice-').'.txt';
        $this->document('product', 0, $file);
        $source = sys_get_temp_dir().DS.uniqid('module-').DS.'product'.DS.$file;
        $this->filesystem->dumpFile($source, 'module');
        $this->storedFiles[] = \dirname($source, 2);

        $event = new DocumentEvent();
        $event->setSourceFilepath($source)->setCacheSubdirectory('module-page');
        $this->dispatch($event, TheliaEvents::DOCUMENT_PROCESS);

        self::assertFileExists($this->cacheDirectory.'/module-page/'.$file);
    }

    #[DataProvider('deliveryModes')]
    public function testTheCopyOfAReplacedFileIsWithdrawn(string $mode): void
    {
        ConfigQuery::write('original_document_delivery_mode', $mode);
        $document = $this->document('product', 1, uniqid('former-').'.txt');
        $this->process($document);
        $former = $this->publishedPathOf($document);
        self::assertFileExists($former);

        $this->replaceTheFileOf($document, 'new.txt');
        self::assertFalse(is_link($former) || file_exists($former));

        $this->process($document);
        self::assertStringEqualsFile($this->publishedPathOf($document), 'replaced');
    }

    public function testAFileReplacedUnderTheSameNameIsPublishedAnew(): void
    {
        ConfigQuery::write('original_document_delivery_mode', 'copy');
        $document = $this->document('product', 1, uniqid('first-').'.txt');
        $this->replaceTheFileOf($document, 'same.txt', 'the first content');
        $this->process($document);

        $this->replaceTheFileOf($document, 'same.txt', 'the second content');
        $this->process($document);
        self::assertStringEqualsFile($this->publishedPathOf($document), 'the second content');
    }

    public function testAReplacedFileAShownDocumentSharesStaysPublic(): void
    {
        ConfigQuery::write('original_document_delivery_mode', 'copy');
        $file = uniqid('shared-').'.txt';
        $shown = $this->document('product', 1, $file);
        $replaced = $this->document('product', 1, $file);
        $this->process($shown);

        $this->replaceTheFileOf($replaced, 'new.txt');
        self::assertFileExists($this->publishedPathOf($shown));
    }

    public function testADocumentIsHiddenEvenWhenItsCopyCannotBeRemoved(): void
    {
        $document = $this->document('product', 1, uniqid('notice-').'.txt');
        $this->process($document);
        $published = $this->publishedPathOf($document);
        $log = $this->captureTheLog();
        chmod(\dirname($published), 0o555);
        // As in debug, where a warning is an exception: it would undo the save.
        $level = error_reporting(\E_ALL);
        set_error_handler(static fn (int $level, string $message): bool => 0 !== (error_reporting() & $level) ? throw new \ErrorException($message) : true);

        try {
            $document->setVisible(0)->save();
        } finally {
            restore_error_handler();
            error_reporting($level);
            chmod(\dirname($published), 0o755);
        }

        self::assertFileExists($published);
        self::assertSame(0, (int) ProductDocumentQuery::create()->findPk($document->getId())?->getVisible());
        self::assertStringContainsString($published, implode("\n", $log->lines));
    }

    /**
     * The folder of a type may be a link to a share, under another name.
     */
    public function testAHiddenDocumentIsKnownWhenTheFolderOfItsTypeIsALink(): void
    {
        $library = 'var'.DS.uniqid('documents-library-');
        ConfigQuery::write('documents_library_path', $library);
        $this->storedFiles[] = THELIA_ROOT.$library;
        $this->filesystem->mkdir(THELIA_ROOT.$library.DS.'share');
        $this->filesystem->symlink(THELIA_ROOT.$library.DS.'share', THELIA_ROOT.$library.DS.'product');

        $document = $this->document('product', 0, uniqid('notice-').'.txt');

        self::assertStringEndsWith('/admin/document/product/'.$document->getId().'/file', $this->process($document)->getDocumentUrl());
        self::assertFileDoesNotExist($this->publishedPathOf($document));
    }

    /**
     * Two documents may store names that differ by their case alone.
     */
    public function testTheCaseOfTheNameTellsTheHiddenDocument(): void
    {
        $name = uniqid('notice-').'.txt';
        $hidden = $this->document('product', 0, ucfirst($name), 'the hidden one');
        $shown = $this->document('product', 1, $name, 'the shown one');

        self::assertStringEndsWith('/admin/document/product/'.$hidden->getId().'/file', $this->process($hidden)->getDocumentUrl());
        self::assertFileDoesNotExist($this->publishedPathOf($hidden));

        $this->process($shown);
        self::assertStringEqualsFile($this->publishedPathOf($shown), 'the shown one');
    }

    #[DataProvider('deliveryModes')]
    public function testTheUpdateKeepsTheCopiesOfTheShownDocumentsAlone(string $mode): void
    {
        ConfigQuery::write('original_document_delivery_mode', $mode);
        $shown = $this->document('product', 1, uniqid('Shown-').'.txt');
        $hidden = $this->document('product', 0, uniqid('Hidden-').'.txt');
        $this->process($shown);
        $this->publish($hidden->getUploadDir().DS.$hidden->getFile(), $this->publishedPathOf($hidden), $mode);
        $leftover = $this->cacheDirectory.'/category/replaced.txt';
        $this->filesystem->dumpFile($leftover, 'a file replaced since');

        // Nothing but the direct files of the folders of the core.
        $kept = [
            $this->cacheDirectory.'/product/.htaccess',
            $this->cacheDirectory.'/product/folder/file.txt',
            $this->cacheDirectory.'/module-page/file.txt',
            $this->cacheDirectory.'/file.txt',
        ];
        foreach ($kept as $file) {
            $this->filesystem->dumpFile($file, 'kept');
        }

        self::assertSame([], $this->playUpdate());
        self::assertSame([], $this->playUpdate());

        self::assertFalse(is_link($this->publishedPathOf($hidden)) || file_exists($this->publishedPathOf($hidden)));
        self::assertFileDoesNotExist($leftover);
        self::assertFileExists($hidden->getUploadDir().DS.$hidden->getFile());
        foreach ([$this->publishedPathOf($shown), ...$kept] as $file) {
            self::assertFileExists($file);
        }
    }

    public function testTheUpdateGoesOnWhenACopyCannotBeRemoved(): void
    {
        $leftover = $this->cacheDirectory.'/product/replaced.txt';
        $this->filesystem->dumpFile($leftover, 'a file replaced since');
        chmod(\dirname($leftover), 0o555);

        try {
            $messages = $this->playUpdate();
        } finally {
            chmod(\dirname($leftover), 0o755);
        }

        self::assertCount(1, $messages);
        self::assertSame('warning', $messages[0][1]);
        self::assertStringContainsString($leftover, $messages[0][0]);
    }

    public function testTheUpdateLeavesTheWebRootAlone(): void
    {
        $file = THELIA_WEB_DIR.'product'.DS.uniqid('of-the-shop-').'.txt';
        $folderWasThere = is_dir(\dirname($file));
        $this->filesystem->dumpFile($file, 'of the shop');
        ConfigQuery::write('document_cache_dir_from_web_root', '');

        try {
            $messages = $this->playUpdate();
            self::assertFileExists($file);
            self::assertCount(1, $messages);
            self::assertStringContainsString('document_cache_dir_from_web_root ("")', $messages[0][0]);
        } finally {
            $this->filesystem->remove($folderWasThere ? $file : \dirname($file));
        }
    }

    /**
     * The public folder of a type may be a link to the folder that stores its originals.
     */
    public function testTheUpdateRemovesNoOriginalWhenThePublicFolderIsALinkToTheStorage(): void
    {
        $library = $this->libraryWithDocuments('var'.DS.uniqid('documents-library-'));
        $this->filesystem->symlink($library.DS.'product', $this->cacheDirectory.DS.'product');
        $before = $this->contentOf($library);
        $log = $this->captureTheLog();

        $messages = $this->playUpdate();

        self::assertSame($before, $this->contentOf($library));
        self::assertCount(1, $messages);
        self::assertSame('warning', $messages[0][1]);
        self::assertSame(1, substr_count($messages[0][0], $this->cacheDirectory.'/product'));
        self::assertStringContainsString('the hidden documents stay public there', $messages[0][0]);
        self::assertStringContainsString($messages[0][0], implode("\n", $log->lines));
    }

    /**
     * Same link, one level lower: the public folder is inside the storage.
     */
    public function testTheUpdateRemovesNothingFromAFolderInsideTheStorage(): void
    {
        $library = $this->libraryWithDocuments('var'.DS.uniqid('documents-library-'));
        $this->filesystem->symlink($library.DS.'product'.DS.'folder', $this->cacheDirectory.DS.'category');
        $before = $this->contentOf($library);

        $messages = $this->playUpdate();

        self::assertSame($before, $this->contentOf($library));
        self::assertCount(1, $messages);
    }

    public function testHidingADocumentRemovesNoOriginalWhenThePublicFolderIsALinkToTheStorage(): void
    {
        $library = $this->libraryWithDocuments('var'.DS.uniqid('documents-library-'));
        $this->filesystem->symlink($library.DS.'product', $this->cacheDirectory.DS.'product');
        $document = $this->document('product', 1, 'notice.txt');
        // The entry may be a link too.
        $linked = $this->document('product', 1, 'linked.txt');
        $this->filesystem->remove($library.DS.'product'.DS.'linked.txt');
        $this->filesystem->symlink($library.DS.'product'.DS.'notice.txt', $library.DS.'product'.DS.'linked.txt');
        $before = $this->contentOf($library);
        $log = $this->captureTheLog();

        $document->setVisible(0)->save();
        $linked->setVisible(0)->save();

        self::assertSame($before, $this->contentOf($library));
        self::assertTrue(is_link($library.DS.'product'.DS.'linked.txt'));
        self::assertSame(0, (int) ProductDocumentQuery::create()->findPk($document->getId())?->getVisible());
        self::assertStringContainsString($this->cacheDirectory.'/product', implode("\n", $log->lines));
    }

    public function testTheSameFolderInBothSettingsKeepsTheOriginals(): void
    {
        $library = $this->libraryWithDocuments('public'.DS.substr($this->cacheDirectory, \strlen(THELIA_WEB_DIR)));
        $document = $this->document('product', 1, 'notice.txt');
        $before = $this->contentOf($library);

        $document->setVisible(0)->save();
        self::assertSame($before, $this->contentOf($library));

        $messages = $this->playUpdate();
        self::assertSame($before, $this->contentOf($library));
        self::assertCount(1, $messages);
        self::assertSame(1, substr_count($messages[0][0], $this->cacheDirectory.'/product'));
    }

    /**
     * A name may carry a folder: the file is published under its last part, in lower case.
     */
    #[DataProvider('deliveryModes')]
    public function testTheCopyOfAShownDocumentStoredInASubfolderStays(string $mode): void
    {
        $library = $this->libraryWithDocuments('var'.DS.uniqid('documents-library-'));
        $this->document('product', 1, 'sub/Notice.txt', 'the shown one');
        $published = $this->cacheDirectory.'/product/notice.txt';
        $this->publish($library.DS.'product'.DS.'sub'.DS.'Notice.txt', $published, $mode);
        $namesake = $this->document('product', 1, 'notice.txt', 'the hidden one');
        $before = $this->contentOf($library);

        $namesake->setVisible(0)->save();
        self::assertStringEqualsFile($published, 'the shown one');

        self::assertSame([], $this->playUpdate());
        self::assertStringEqualsFile($published, 'the shown one');
        self::assertSame($before, $this->contentOf($library));
    }

    public function testAHiddenDocumentStoredInASubfolderIsNotPublished(): void
    {
        $this->libraryWithDocuments('var'.DS.uniqid('documents-library-'));
        $document = $this->document('product', 0, 'sub/Notice.txt');

        $event = new DocumentEvent();
        $event->setSourceFilepath($document->getUploadDir().DS.$document->getFile())->setCacheSubdirectory('product');
        $this->dispatch($event, TheliaEvents::DOCUMENT_PROCESS);

        self::assertStringEndsWith('/admin/document/product/'.$document->getId().'/file', $event->getDocumentUrl());
        self::assertFileDoesNotExist($this->cacheDirectory.'/product/notice.txt');
    }

    public function testTheUpdateSaysThatACacheSetOutsideTheWebRootIsNotChecked(): void
    {
        $library = $this->libraryWithDocuments('var'.DS.uniqid('documents-library-'));
        $setting = '..'.DS.'var'.DS.uniqid('documents-cache-');
        ConfigQuery::write('document_cache_dir_from_web_root', $setting);
        $copy = THELIA_WEB_DIR.$setting.DS.'product'.DS.'hidden.txt';
        $this->storedFiles[] = \dirname($copy, 2);
        $this->filesystem->dumpFile($copy, 'copy');
        $before = $this->contentOf($library);

        $messages = $this->playUpdate();

        self::assertCount(1, $messages);
        self::assertSame('warning', $messages[0][1]);
        self::assertStringContainsString('document_cache_dir_from_web_root ("'.$setting.'")', $messages[0][0]);
        self::assertFileExists($copy);
        self::assertSame($before, $this->contentOf($library));
    }

    /**
     * A storage of the test, never the one of the shop: a shown document, a hidden one, and
     * files no document names.
     */
    private function libraryWithDocuments(string $fromRoot): string
    {
        ConfigQuery::write('documents_library_path', $fromRoot);
        $library = THELIA_ROOT.$fromRoot;
        $this->storedFiles[] = $library;
        $this->filesystem->mkdir($this->cacheDirectory);
        $this->document('product', 1, 'shown.txt', 'the shown one');
        $this->document('product', 0, 'hidden.txt', 'the hidden one');
        $this->filesystem->dumpFile($library.DS.'product'.DS.'unknown.txt', 'unknown');
        $this->filesystem->dumpFile($library.DS.'product'.DS.'folder'.DS.'unknown.txt', 'unknown');

        return $library;
    }

    /**
     * @return array<string, string> the content of each file, by its path in the directory
     */
    private function contentOf(string $directory): array
    {
        $content = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)) as $path => $file) {
            $content[substr((string) $path, \strlen($directory) + 1)] = (string) file_get_contents((string) $path);
        }

        ksort($content);

        return $content;
    }

    /**
     * Tlog keeps its lines for the end of the request: a destination of the test reads them
     * as they come.
     */
    private function captureTheLog(): AbstractTlogDestination
    {
        $destination = new class extends AbstractTlogDestination {
            /**
             * @var list<string>
             */
            public array $lines = [];

            public function add($string): void
            {
                $this->lines[] = (string) $string;
            }

            public function write(&$res): void
            {
            }

            public function getTitle(): string
            {
                return 'Test';
            }

            public function getDescription(): string
            {
                return 'Keeps the lines for the test.';
            }
        };

        $log = Tlog::getInstance();
        $log->setLevel(Tlog::NOTICE);
        (new \ReflectionProperty(Tlog::class, 'destinations'))->setValue($log, [$destination]);

        return $destination;
    }

    /**
     * @return list<array{string, string}> what the update tells the shop
     */
    private function playUpdate(): array
    {
        $update = new Update(false);
        $database = new Database($this->getPropelConnection());
        $script = THELIA_SETUP_DIRECTORY.'update'.DS.'php'.DS.'3.5.0.php';
        (function () use ($script, $database): void {
            include $script;
        })->call($update);

        return $update->getMessages();
    }

    private function publish(string $storedFile, string $published, string $mode): void
    {
        'symlink' === $mode ? $this->filesystem->symlink($storedFile, $published) : $this->filesystem->copy($storedFile, $published);
    }

    private function replaceTheFileOf(FileModelInterface $document, string $name, string $content = 'replaced'): void
    {
        $source = $this->filesystem->tempnam(sys_get_temp_dir(), 'replacement-');
        file_put_contents($source, $content);

        $event = new FileCreateOrUpdateEvent($document->getParentId());
        $event->setModel($document)->setUploadedFile(new UploadedFile($source, $name, 'text/plain', test: true));
        $event->setOldModel(clone $document);
        $this->dispatch($event, TheliaEvents::DOCUMENT_UPDATE);

        $this->storedFiles[] = $document->getUploadDir().DS.$document->getFile();
    }

    private function process(FileModelInterface $document): DocumentEvent
    {
        $event = new DocumentEvent();
        $event
            ->setSourceFilepath($document->getUploadDir().DS.$document->getFile())
            ->setCacheSubdirectory(basename($document->getUploadDir()));

        $this->dispatch($event, TheliaEvents::DOCUMENT_PROCESS);

        return $event;
    }

    private function publishedPathOf(FileModelInterface $document): string
    {
        return $this->cacheDirectory.'/'.basename($document->getUploadDir()).'/'.strtolower((string) $document->getFile());
    }

    private function document(string $type, int $visible, string $file, string $content = 'notice'): FileModelInterface&ActiveRecordInterface
    {
        $category = $this->factory->category();
        $document = match ($type) {
            'brand' => (new BrandDocument())->setBrandId($this->factory->brand()->getId()),
            'category' => (new CategoryDocument())->setCategoryId($category->getId()),
            'content' => (new ContentDocument())->setContentId($this->factory->content($this->factory->folder())->getId()),
            'folder' => (new FolderDocument())->setFolderId($this->factory->folder()->getId()),
            'product' => (new ProductDocument())->setProductId($this->factory->product($category, $this->factory->taxRule(), $this->factory->currency())->getId()),
        };
        $document->setFile($file)->setVisible($visible)->save();

        $this->storedFiles[] = $path = $document->getUploadDir().DS.$file;
        $this->filesystem->dumpFile($path, $content);

        return $document;
    }
}
