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

namespace Thelia\Api\EventListener;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Api\Bridge\Propel\Event\ModelToResourceEvent;
use Thelia\Api\Resource\ItemFileResourceInterface;
use Thelia\Api\Resource\PropelResourceInterface;
use Thelia\Core\Event\Document\DocumentEvent;
use Thelia\Core\Event\Image\ImageEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\File\HiddenDocument;
use Thelia\Core\File\LocalizedFileModelInterface;
use Thelia\Exception\DocumentException;
use Thelia\Exception\ImageException;
use Thelia\Log\Tlog;
use Thelia\Model\ConfigQuery;
use Thelia\Tools\URL;

class FileUrlModelToResourceListener implements EventSubscriberInterface
{
    public function __construct(
        private readonly EventDispatcherInterface $eventDispatcher,
    ) {
    }

    public function addFileUrl(ModelToResourceEvent $modelToResourceEvent): void
    {
        /** @var ItemFileResourceInterface&PropelResourceInterface $resource */
        $resource = $modelToResourceEvent->getResource();

        if (!$resource instanceof ItemFileResourceInterface) {
            return;
        }

        // A translated file is read in the language the payload answers in, which the
        // transformer has just put the model on (?locale=, otherwise the default language).
        $model = $resource->getPropelModel();

        if ($model instanceof LocalizedFileModelInterface) {
            $resource->setFile($model->getFile());
        }

        $documentType = $resource::getFileType();

        // A platform video is a row with no stored file, and so no address to
        // publish: asking the video cache for it would only fail on a source file
        // that was never meant to exist.
        if ('video' === $documentType && '' === $resource->getFile()) {
            $resource->setFileUrl(null);

            return;
        }

        $baseSourceFilePath = ConfigQuery::read($documentType.'s_library_path');

        if (null === $baseSourceFilePath) {
            $baseSourceFilePath = THELIA_LOCAL_DIR.'media'.DS.$documentType.'s';
        } else {
            $baseSourceFilePath = THELIA_ROOT.$baseSourceFilePath;
        }

        $event = 'image' === $documentType ? new ImageEvent() : new DocumentEvent();
        // A video takes the document route, not the image one: it is published as
        // it was uploaded, and only its place in the web space is computed. It has
        // its own cache directory, hence its own event.
        $eventName = match ($documentType) {
            'image' => TheliaEvents::IMAGE_PROCESS,
            'video' => TheliaEvents::PRODUCT_VIDEO_PROCESS,
            default => TheliaEvents::DOCUMENT_PROCESS,
        };
        $sourceFilePath = \sprintf(
            '%s/%s/%s',
            $baseSourceFilePath,
            $resource::getItemType(),
            $resource->getFile(),
        );
        $event->setSourceFilepath($sourceFilePath);
        $event->setCacheSubdirectory($resource::getItemType());

        // A stored file that is not an image (an empty upload, a truncated copy) is never
        // published: the resource is given no address, as when the file is missing, instead of
        // failing the whole payload. The image loop does the same.
        try {
            $this->eventDispatcher->dispatch($event, $eventName);
        } catch (ImageException $exception) {
            Tlog::getInstance()->addError(\sprintf('Failed to publish a %s image: %s', $resource::getItemType(), $exception->getMessage()));
            $resource->setFileUrl(null);

            return;
        } catch (DocumentException $exception) {
            Tlog::getInstance()->addError(\sprintf('Failed to publish a %s %s: %s', $resource::getItemType(), $documentType, $exception->getMessage()));
            $resource->setFileUrl(null);

            return;
        }

        // A hidden document is not published: its file is read on the admin API.
        if ('document' === $documentType && \in_array($resource::getItemType(), HiddenDocument::TYPES, true) && 1 !== (int) $model->getVisible()) {
            $resource->setFileUrl(URL::getInstance()->absoluteUrl(\sprintf('/api/admin/%s_documents/%d/file', $resource::getItemType(), $model->getId())));

            return;
        }

        $urlGetter = 'image' === $documentType ? 'getFileUrl' : 'getDocumentUrl';
        $resource->setFileUrl($event->{$urlGetter}());
    }

    public static function getSubscribedEvents(): array
    {
        return [
            ModelToResourceEvent::AFTER_TRANSFORM => [
                ['addFileUrl', 0],
            ],
        ];
    }
}
