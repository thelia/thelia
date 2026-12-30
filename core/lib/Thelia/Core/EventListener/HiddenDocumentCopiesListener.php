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

namespace Thelia\Core\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Thelia\Core\Event\File\FileCreateOrUpdateEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\File\HiddenDocument;
use Thelia\Model\BrandDocument;
use Thelia\Model\CategoryDocument;
use Thelia\Model\ContentDocument;
use Thelia\Model\Event\BrandDocumentEvent;
use Thelia\Model\Event\CategoryDocumentEvent;
use Thelia\Model\Event\ContentDocumentEvent;
use Thelia\Model\Event\FolderDocumentEvent;
use Thelia\Model\Event\ProductDocumentEvent;
use Thelia\Model\FolderDocument;
use Thelia\Model\ProductDocument;

/**
 * Withdraws the public copy of a document as soon as it is saved hidden, whatever saved it:
 * the back office, the API, an import or a module. A file replaced by another loses its copy too.
 */
final class HiddenDocumentCopiesListener
{
    #[AsEventListener(event: BrandDocumentEvent::POST_SAVE)]
    #[AsEventListener(event: CategoryDocumentEvent::POST_SAVE)]
    #[AsEventListener(event: ContentDocumentEvent::POST_SAVE)]
    #[AsEventListener(event: FolderDocumentEvent::POST_SAVE)]
    #[AsEventListener(event: ProductDocumentEvent::POST_SAVE)]
    public function withdrawPublicCopy(BrandDocumentEvent|CategoryDocumentEvent|ContentDocumentEvent|FolderDocumentEvent|ProductDocumentEvent $event): void
    {
        $document = $event->getModel();

        if (1 !== (int) $document->getVisible()) {
            HiddenDocument::withdraw(basename($document->getUploadDir()), (string) $document->getFile());
        }
    }

    /**
     * Runs after the action (128), once the document stores its new file.
     */
    #[AsEventListener(event: TheliaEvents::DOCUMENT_UPDATE)]
    public function withdrawCopyOfTheReplacedFile(FileCreateOrUpdateEvent $event): void
    {
        $replaced = $event->getOldModel();

        if (null === $event->getUploadedFile() || !($replaced instanceof BrandDocument || $replaced instanceof CategoryDocument || $replaced instanceof ContentDocument || $replaced instanceof FolderDocument || $replaced instanceof ProductDocument)) {
            return;
        }

        HiddenDocument::withdraw(basename($replaced->getUploadDir()), (string) $replaced->getFile());
    }
}
