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

namespace Thelia\Core\Event\Document;

use Thelia\Core\Event\CachedFileEvent;

class DocumentEvent extends CachedFileEvent
{
    protected $documentPath;
    protected $documentUrl;

    /**
     * @return string The document file path
     */
    public function getDocumentPath(): string
    {
        return $this->documentPath;
    }

    /**
     * @param string $documentPath the document file path
     *
     * @return $this
     */
    public function setDocumentPath(string $documentPath): static
    {
        $this->documentPath = $documentPath;

        return $this;
    }

    /**
     * @return string The document URL
     */
    public function getDocumentUrl(): string
    {
        return $this->documentUrl;
    }

    /**
     * @param string $documentUrl the document URL
     *
     * @return $this
     */
    public function setDocumentUrl(string $documentUrl): static
    {
        $this->documentUrl = $documentUrl;

        return $this;
    }
}
