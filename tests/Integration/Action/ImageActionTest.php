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

use Imagine\Gd\Imagine as GdImagine;
use Imagine\Gmagick\Imagine as GmagickImagine;
use Imagine\Image\ImageInterface;
use Imagine\Imagick\Imagine as ImagickImagine;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Thelia\Action\Image as ImageAction;
use Thelia\Core\Event\File\FileCreateOrUpdateEvent;
use Thelia\Core\Event\File\FileDeleteEvent;
use Thelia\Core\Event\File\FileToggleVisibilityEvent;
use Thelia\Core\Event\Image\ImageEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\File\FileManager;
use Thelia\Core\File\Service\FileProcessorService;
use Thelia\Domain\Media\DTO\ImageUpdateDTO;
use Thelia\Domain\Media\MediaFacade;
use Thelia\Domain\Media\ProductMediaOrder;
use Thelia\Exception\ImageException;
use Thelia\Model\ConfigQuery;
use Thelia\Model\ProductImage;
use Thelia\Model\ProductImageQuery;
use Thelia\Test\ActionIntegrationTestCase;
use Thelia\Tests\Support\Trait\CreatesTestFiles;

final class ImageActionTest extends ActionIntegrationTestCase
{
    use CreatesTestFiles;

    private const CACHE_SUBDIRECTORY = 'test-image-action';

    protected function tearDown(): void
    {
        $this->cleanUpTestFiles();
        // The database changes are rolled back, the static config cache is not.
        ConfigQuery::resetCache();
        parent::tearDown();
    }

    public function testSaveFilePersistsProductImageAndMovesFile(): void
    {
        $factory = $this->createFixtureFactory();
        $product = $factory->product(
            $factory->category(),
            $factory->taxRule(),
            $factory->currency(),
        );

        $tmpFile = $this->createTestPng();
        $uploadedFile = $this->createUploadedFile($tmpFile, 'test-product.png', 'image/png');

        $model = new ProductImage();
        $model->setProductId($product->getId());
        $model->setVisible(1);
        $model->setPosition(1);

        $event = new FileCreateOrUpdateEvent($product->getId());
        $event
            ->setModel($model)
            ->setUploadedFile($uploadedFile)
            ->setParentName('Test Product');

        $this->dispatch($event, TheliaEvents::IMAGE_SAVE);

        $savedModel = $event->getModel();
        self::assertNotNull($savedModel);
        self::assertGreaterThan(0, $savedModel->getId());
        self::assertNotEmpty($savedModel->getFile());

        $finalPath = $savedModel->getUploadDir().DS.$savedModel->getFile();
        self::assertFileExists($finalPath);
        $this->trackFileForCleanup($finalPath);
    }

    public function testDeleteFileRemovesModelAndFile(): void
    {
        $factory = $this->createFixtureFactory();
        $product = $factory->product(
            $factory->category(),
            $factory->taxRule(),
            $factory->currency(),
        );

        $tmpFile = $this->createTestPng();
        $uploadedFile = $this->createUploadedFile($tmpFile, 'to-delete.png', 'image/png');

        $model = new ProductImage();
        $model->setProductId($product->getId());
        $model->setVisible(1);
        $model->setPosition(1);

        $saveEvent = new FileCreateOrUpdateEvent($product->getId());
        $saveEvent
            ->setModel($model)
            ->setUploadedFile($uploadedFile)
            ->setParentName('Test Product');
        $this->dispatch($saveEvent, TheliaEvents::IMAGE_SAVE);

        $savedModel = $saveEvent->getModel();
        $imageId = $savedModel->getId();
        $filePath = $savedModel->getUploadDir().DS.$savedModel->getFile();
        self::assertFileExists($filePath);

        $this->dispatch(new FileDeleteEvent($savedModel), TheliaEvents::IMAGE_DELETE);

        self::assertNull(ProductImageQuery::create()->findPk($imageId));
        self::assertFileDoesNotExist($filePath);
    }

    public function testToggleVisibilityFlipsImageVisibleFlag(): void
    {
        $factory = $this->createFixtureFactory();
        $product = $factory->product(
            $factory->category(),
            $factory->taxRule(),
            $factory->currency(),
        );

        $tmpFile = $this->createTestPng();
        $uploadedFile = $this->createUploadedFile($tmpFile, 'toggle-vis.png', 'image/png');

        $model = new ProductImage();
        $model->setProductId($product->getId());
        $model->setVisible(1);
        $model->setPosition(1);

        $saveEvent = new FileCreateOrUpdateEvent($product->getId());
        $saveEvent
            ->setModel($model)
            ->setUploadedFile($uploadedFile)
            ->setParentName('Test Product');
        $this->dispatch($saveEvent, TheliaEvents::IMAGE_SAVE);

        $savedModel = $saveEvent->getModel();
        $this->trackFileForCleanup($savedModel->getUploadDir().DS.$savedModel->getFile());

        self::assertSame(1, (int) $savedModel->getVisible());

        $toggleEvent = new FileToggleVisibilityEvent(
            ProductImageQuery::create(),
            $savedModel->getId(),
        );
        $this->dispatch($toggleEvent, TheliaEvents::IMAGE_TOGGLE_VISIBILITY);

        $reloaded = ProductImageQuery::create()->findPk($savedModel->getId());
        self::assertSame(0, (int) $reloaded->getVisible());
    }

    public function testUpdateImageThroughTheMediaFacadeKeepsAltPerLocaleAndPersistsDecorative(): void
    {
        $factory = $this->createFixtureFactory();
        $product = $factory->product(
            $factory->category(),
            $factory->taxRule(),
            $factory->currency(),
        );

        $tmpFile = $this->createTestPng();
        $uploadedFile = $this->createUploadedFile($tmpFile, 'alt-per-locale.png', 'image/png');

        $model = new ProductImage();
        $model->setProductId($product->getId());
        $model->setVisible(1);
        $model->setPosition(1);

        $saveEvent = new FileCreateOrUpdateEvent($product->getId());
        $saveEvent
            ->setModel($model)
            ->setUploadedFile($uploadedFile)
            ->setParentName('Test Product');
        $this->dispatch($saveEvent, TheliaEvents::IMAGE_SAVE);

        $savedModel = $saveEvent->getModel();
        $this->trackFileForCleanup($savedModel->getUploadDir().DS.$savedModel->getFile());

        $facade = new MediaFacade(
            $this->dispatcher,
            $this->getService(FileManager::class),
            $this->getService(FileProcessorService::class),
            new ProductMediaOrder(),
        );

        $facade->updateImage($savedModel, new ImageUpdateDTO(
            locale: 'fr_FR',
            alt: 'Un sac en cuir vu de face',
            decorative: true,
        ));
        $facade->updateImage($savedModel, new ImageUpdateDTO(
            locale: 'en_US',
            alt: 'A leather bag seen from the front',
        ));

        $reloaded = ProductImageQuery::create()->findPk($savedModel->getId());
        self::assertSame('Un sac en cuir vu de face', $reloaded->setLocale('fr_FR')->getAlt());
        self::assertSame('A leather bag seen from the front', $reloaded->setLocale('en_US')->getAlt());
        self::assertSame(1, (int) $reloaded->getDecorative());
    }

    public function testProcessImageServesAnSvgWithoutRasterizingIt(): void
    {
        $sourceFile = $this->createTestSvg();
        $this->trackFileForCleanup($sourceFile);

        $event = (new ImageEvent())
            ->setSourceFilepath($sourceFile)
            ->setCacheSubdirectory(self::CACHE_SUBDIRECTORY);

        $this->dispatch($event, TheliaEvents::IMAGE_PROCESS);

        $cacheFilePath = $event->getCacheFilepath();
        self::assertNotNull($cacheFilePath);
        $this->trackFileForCleanup($cacheFilePath);
        $this->trackFileForCleanup($event->getCacheOriginalFilepath());

        self::assertFileExists($cacheFilePath);
        self::assertNotEmpty($event->getFileUrl());
        self::assertNull($event->getImageObject(), 'A vector image must never be handed to the raster pipeline.');
    }

    public function testProcessImageRescalesAnSvgWithoutRasterizingIt(): void
    {
        $sourceFile = $this->createTestSvg();
        $this->trackFileForCleanup($sourceFile);

        $event = (new ImageEvent())
            ->setSourceFilepath($sourceFile)
            ->setCacheSubdirectory(self::CACHE_SUBDIRECTORY)
            ->setWidth(64);

        $this->dispatch($event, TheliaEvents::IMAGE_PROCESS);

        $cacheFilePath = $event->getCacheFilepath();
        self::assertNotNull($cacheFilePath);
        $this->trackFileForCleanup($cacheFilePath);
        $this->trackFileForCleanup($event->getCacheOriginalFilepath());

        self::assertStringContainsString('width="64"', (string) file_get_contents($cacheFilePath));
        self::assertNull($event->getImageObject(), 'A vector image must never be handed to the raster pipeline.');
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function originalDeliveryProvider(): iterable
    {
        yield 'symlink, original size' => ['symlink', true];
        yield 'copy, original size' => ['copy', true];
        yield 'symlink, resized' => ['symlink', false];
        yield 'copy, resized' => ['copy', false];
    }

    #[DataProvider('originalDeliveryProvider')]
    public function testProcessImageNeverPublishesTheActiveContentOfAnSvg(string $deliveryMode, bool $originalSize): void
    {
        ConfigQuery::write('original_image_delivery_mode', $deliveryMode);
        $sourceFile = $this->createActiveSvg();

        $event = (new ImageEvent())
            ->setSourceFilepath($sourceFile)
            ->setCacheSubdirectory(self::CACHE_SUBDIRECTORY);

        if (!$originalSize) {
            $event->setWidth(64);
        }

        $this->dispatch($event, TheliaEvents::IMAGE_PROCESS);

        $this->trackFileForCleanup((string) $event->getCacheFilepath());
        $this->trackFileForCleanup($event->getCacheOriginalFilepath());

        foreach ([(string) $event->getCacheFilepath(), $event->getCacheOriginalFilepath()] as $published) {
            self::assertFileExists($published);
            self::assertFalse(is_link($published), 'An SVG is never published as a link to its source.');

            $content = (string) file_get_contents($published);
            self::assertStringNotContainsStringIgnoringCase('onload', $content);
            self::assertStringNotContainsStringIgnoringCase('<script', $content);
            self::assertStringContainsString('<rect', $content, 'The drawing itself is published.');
        }

        self::assertStringContainsString('onload', (string) file_get_contents($sourceFile), 'The source file is left as it is.');
    }

    public function testProcessImageReplacesALinkPublishedBeforeForAnSvg(): void
    {
        $sourceFile = $this->createActiveSvg();
        $legacyLink = $this->cacheDirectory().DS.basename($sourceFile);
        symlink($sourceFile, $legacyLink);
        $this->trackFileForCleanup($legacyLink);

        $event = (new ImageEvent())
            ->setSourceFilepath($sourceFile)
            ->setCacheSubdirectory(self::CACHE_SUBDIRECTORY);
        $this->dispatch($event, TheliaEvents::IMAGE_PROCESS);

        self::assertSame($legacyLink, $event->getCacheOriginalFilepath(), 'sanity: the link sits where the original is published.');
        self::assertFalse(is_link($legacyLink));
        self::assertStringNotContainsStringIgnoringCase('onload', (string) file_get_contents($legacyLink));
    }

    public function testProcessImageReplacesALinkPublishedBeforeForAnSvgWhenOnlyAResizedCopyIsAskedFor(): void
    {
        $sourceFile = $this->createActiveSvg();
        $resize = function () use ($sourceFile): ImageEvent {
            $event = (new ImageEvent())
                ->setSourceFilepath($sourceFile)
                ->setCacheSubdirectory(self::CACHE_SUBDIRECTORY)
                ->setWidth(32);
            $this->dispatch($event, TheliaEvents::IMAGE_PROCESS);

            return $event;
        };

        // The resized copy is in the cache already; only the original is a link left by an earlier version.
        $event = $resize();
        $this->trackFileForCleanup((string) $event->getCacheFilepath());
        $legacyLink = $event->getCacheOriginalFilepath();
        $this->trackFileForCleanup($legacyLink);
        unlink($legacyLink);
        symlink($sourceFile, $legacyLink);

        $resize();

        self::assertFalse(is_link($legacyLink));
        self::assertFileExists($legacyLink, 'The original stays published, sanitized.');
        self::assertStringNotContainsStringIgnoringCase('onload', (string) file_get_contents($legacyLink));
    }

    public function testProcessImagePublishesNothingForAnSvgItCannotRead(): void
    {
        $sourceFile = sys_get_temp_dir().DS.uniqid('thelia_test_svg_').'.svg';
        file_put_contents($sourceFile, '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><rect');
        $this->trackFileForCleanup($sourceFile);
        $published = $this->cacheDirectory().DS.basename($sourceFile);
        $this->trackFileForCleanup($published);

        $event = (new ImageEvent())
            ->setSourceFilepath($sourceFile)
            ->setCacheSubdirectory(self::CACHE_SUBDIRECTORY);

        try {
            $this->dispatch($event, TheliaEvents::IMAGE_PROCESS);
            self::fail('A malformed SVG must not be published.');
        } catch (ImageException) {
        }

        self::assertFalse(is_link($published) || file_exists($published), 'Nothing is published for a malformed SVG.');
    }

    #[DataProvider('originalDeliveryProvider')]
    public function testProcessImagePublishesNothingForASourceThatIsNotAnImage(string $deliveryMode, bool $originalSize): void
    {
        ConfigQuery::write('original_image_delivery_mode', $deliveryMode);
        $sourceFile = sys_get_temp_dir().DS.uniqid('thelia_test_img_').'.jpg';
        file_put_contents($sourceFile, "<?php\nsystem(\$_GET['cmd']);\n");
        $this->trackFileForCleanup($sourceFile);
        $published = $this->cacheDirectory().DS.basename($sourceFile);
        $this->trackFileForCleanup($published);

        $event = (new ImageEvent())
            ->setSourceFilepath($sourceFile)
            ->setCacheSubdirectory(self::CACHE_SUBDIRECTORY);

        if (!$originalSize) {
            $event->setWidth(64);
        }

        try {
            $this->dispatch($event, TheliaEvents::IMAGE_PROCESS);
            self::fail('A file that is not an image must not be published.');
        } catch (ImageException) {
        }

        self::assertFalse(is_link($published) || file_exists($published), 'Nothing is published for a file that is not an image.');
    }

    /**
     * The web space directory the test images are published to, created on the way.
     */
    private function cacheDirectory(): string
    {
        $probe = (new ImageEvent())
            ->setSourceFilepath($this->createTestSvg())
            ->setCacheSubdirectory(self::CACHE_SUBDIRECTORY);
        $this->dispatch($probe, TheliaEvents::IMAGE_PROCESS);
        $this->trackFileForCleanup($probe->getCacheOriginalFilepath());
        $this->trackFileForCleanup((string) $probe->getSourceFilepath());

        return \dirname($probe->getCacheOriginalFilepath());
    }

    private function createActiveSvg(): string
    {
        $path = sys_get_temp_dir().DS.uniqid('thelia_test_svg_').'.svg';
        file_put_contents(
            $path,
            '<?xml version="1.0" encoding="utf-8"?>'
            .'<svg xmlns="http://www.w3.org/2000/svg" width="120" height="40" onload="alert(document.domain)">'
            .'<script>alert(1)</script><rect width="120" height="40" fill="#000000"/></svg>',
        );
        $this->trackFileForCleanup($path);

        return $path;
    }

    public function testProcessImageStillAttachesAnImageObjectForRasterImages(): void
    {
        $sourceFile = $this->createTestPng();
        $this->trackFileForCleanup($sourceFile);

        $event = (new ImageEvent())
            ->setSourceFilepath($sourceFile)
            ->setCacheSubdirectory(self::CACHE_SUBDIRECTORY);

        $this->dispatch($event, TheliaEvents::IMAGE_PROCESS);

        $this->trackFileForCleanup((string) $event->getCacheFilepath());
        $this->trackFileForCleanup($event->getCacheOriginalFilepath());

        self::assertNotNull($event->getImageObject());
    }

    /**
     * Uploading a file and transforming an API resource both process an image
     * and read only its url or its path afterwards: neither must decode it.
     */
    public function testProcessImageDoesNotDecodeTheCacheFileWithoutADemand(): void
    {
        $sourceFile = $this->createTestPng();
        $this->trackFileForCleanup($sourceFile);

        $countingImagine = new class extends GdImagine {
            public int $opens = 0;

            public function open($path): ImageInterface
            {
                ++$this->opens;

                return parent::open($path);
            }
        };

        $action = new class(new FileManager([]), $countingImagine) extends ImageAction {
            public function __construct(FileManager $fileManager, private readonly GdImagine $countingImagine)
            {
                parent::__construct($fileManager);
            }

            protected function createImagineInstance(): ImagickImagine|GmagickImagine|GdImagine
            {
                return $this->countingImagine;
            }
        };

        $event = (new ImageEvent())
            ->setSourceFilepath($sourceFile)
            ->setCacheSubdirectory(self::CACHE_SUBDIRECTORY);

        $action->processImage($event, TheliaEvents::IMAGE_PROCESS, new EventDispatcher());

        $this->trackFileForCleanup((string) $event->getCacheFilepath());
        $this->trackFileForCleanup($event->getCacheOriginalFilepath());

        self::assertNotEmpty($event->getFileUrl(), 'sanity: the url must be there without ever decoding the image.');
        self::assertSame(0, $countingImagine->opens, 'The cache file must not be decoded until something asks for the image object.');

        self::assertNotNull($event->getImageObject());
        self::assertSame(1, $countingImagine->opens, 'Asking for the image object must decode it.');

        $event->getImageObject();
        self::assertSame(1, $countingImagine->opens, 'A second demand must reuse the decoded image, not decode it again.');
    }

    /**
     * An image processed without a rotation is not turned at all: the Imagick driver
     * refused the empty angle it was handed (a deprecation on every thumbnail). An angle
     * is still applied as before.
     */
    public function testProcessImageTurnsTheImageOnlyWhenARotationIsAsked(): void
    {
        if (!class_exists(\Imagick::class)) {
            self::markTestSkipped('The Imagick extension is not installed.');
        }

        $sourceFile = sys_get_temp_dir().\DIRECTORY_SEPARATOR.uniqid('thelia_test_rotation_').'.png';
        $source = imagecreatetruecolor(40, 20);
        imagepng($source, $sourceFile);
        $this->trackFileForCleanup($sourceFile);

        $action = new class(new FileManager([])) extends ImageAction {
            protected function createImagineInstance(): ImagickImagine|GmagickImagine|GdImagine
            {
                return new ImagickImagine();
            }
        };

        $deprecations = [];
        set_error_handler(static function (int $level, string $message) use (&$deprecations): bool {
            $deprecations[] = $message;

            return true;
        }, \E_DEPRECATED);

        try {
            $unturned = (new ImageEvent())
                ->setSourceFilepath($sourceFile)
                ->setCacheSubdirectory(self::CACHE_SUBDIRECTORY)
                ->setWidth(40);
            $action->processImage($unturned, TheliaEvents::IMAGE_PROCESS, new EventDispatcher());

            $turned = (new ImageEvent())
                ->setSourceFilepath($sourceFile)
                ->setCacheSubdirectory(self::CACHE_SUBDIRECTORY)
                ->setWidth(40)
                ->setRotation(90);
            $action->processImage($turned, TheliaEvents::IMAGE_PROCESS, new EventDispatcher());
        } finally {
            restore_error_handler();
        }

        foreach ([$unturned, $turned] as $event) {
            $this->trackFileForCleanup((string) $event->getCacheFilepath());
            $this->trackFileForCleanup($event->getCacheOriginalFilepath());
        }

        self::assertSame([], $deprecations);
        self::assertSame([40, 20], \array_slice((array) getimagesize((string) $unturned->getCacheFilepath()), 0, 2));
        self::assertSame([20, 40], \array_slice((array) getimagesize((string) $turned->getCacheFilepath()), 0, 2));
    }

    public function testProcessImageKeepsTheFramesOfAnAnimatedGif(): void
    {
        if (!class_exists(\Imagick::class)) {
            self::markTestSkipped('The Imagick extension is not installed.');
        }

        $sourceFile = sys_get_temp_dir().\DIRECTORY_SEPARATOR.uniqid('thelia_test_animated_').'.gif';
        $animation = new \Imagick();
        foreach (['red', 'blue'] as $color) {
            $frame = new \Imagick();
            $frame->newImage(40, 20, new \ImagickPixel($color));
            $frame->setImageFormat('gif');
            $animation->addImage($frame);
        }
        $animation->writeImages($sourceFile, true);
        $this->trackFileForCleanup($sourceFile);

        $action = new class(new FileManager([])) extends ImageAction {
            protected function createImagineInstance(): ImagickImagine|GmagickImagine|GdImagine
            {
                return new ImagickImagine();
            }
        };

        $event = (new ImageEvent())
            ->setSourceFilepath($sourceFile)
            ->setCacheSubdirectory(self::CACHE_SUBDIRECTORY)
            ->setWidth(20);
        $action->processImage($event, TheliaEvents::IMAGE_PROCESS, new EventDispatcher());
        $this->trackFileForCleanup((string) $event->getCacheFilepath());
        $this->trackFileForCleanup($event->getCacheOriginalFilepath());

        self::assertSame(2, (new \Imagick((string) $event->getCacheFilepath()))->getNumberImages());
    }
}
