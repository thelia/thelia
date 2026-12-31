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

namespace Thelia\Controller\Admin;

use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Thelia\Core\File\FileManager;
use Thelia\Core\File\FileModelInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\SecurityContext;
use Thelia\Tools\URL;

/**
 * `GET /admin/document/{type}/{id}/file`: the file of a document, shown or hidden, for a
 * signed-in administrator allowed to view the item it belongs to. A hidden document has no
 * address in the public document cache, so this is the one the back office links to.
 */
#[AsController]
final readonly class DocumentFileController
{
    public function __construct(
        private SecurityContext $securityContext,
        private FileManager $fileManager,
    ) {
    }

    public function __invoke(string $type, int $id): Response
    {
        if (!$this->securityContext->hasAdminUser()) {
            return new RedirectResponse(URL::getInstance()->absoluteUrl('/admin/login', ['_target_path' => \sprintf('/admin/document/%s/%d/file', $type, $id)]));
        }

        if (!$this->securityContext->isGranted(['ADMIN'], ['admin.'.$type], [], [AccessManager::VIEW])) {
            throw new AccessDeniedHttpException();
        }

        $document = $this->fileManager->getModelInstance('document', $type)->getQueryInstance()->findPk($id);

        if (!$document instanceof FileModelInterface) {
            throw new NotFoundHttpException();
        }

        $file = basename((string) $document->getFile());
        $path = $document->getUploadDir().DS.$file;

        if ('' === $file || !is_file($path)) {
            throw new NotFoundHttpException();
        }

        $response = new BinaryFileResponse($path, public: false);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        // As in the API: a document is handed over as a download, never opened as a page of the shop.
        $response->setContentDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            $file,
            (string) preg_replace('/[^\x20-\x7e]|[%"\\\\\/]/', '_', $file),
        );

        return $response;
    }
}
