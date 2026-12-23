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

namespace Thelia\Core\HttpFoundation;

use Symfony\Component\HttpFoundation\Request as BaseRequest;
use Thelia\Controller\Admin\BaseAdminController;
use Thelia\Controller\Front\BaseFrontController;
use Thelia\Model\ConfigQuery;

/**
 * extends Symfony\Component\HttpFoundation\Request for adding some helpers.
 *
 * Class Request
 *
 * @author Manuel Raynaud <manu@raynaud.io>
 */
class Request extends BaseRequest
{
    private ?string $resolvedPathInfo = null;
    protected ?string $controllerType = null;
    public static bool $isAdminEnv = false;

    /**
     * Filter PathInfo to allow slash ending uri.
     *
     * example:
     * /admin will be the same as /admin/
     */
    public function getPathInfo(): string
    {
        $pathInfo = parent::getPathInfo();
        $pathLength = \strlen($pathInfo);

        if ('/' !== $pathInfo && '/' === $pathInfo[$pathLength - 1]
            && (bool) ConfigQuery::read('allow_slash_ended_uri', false)
        ) {
            if (null === $this->resolvedPathInfo) {
                $this->resolvedPathInfo = substr($pathInfo, 0, $pathLength - 1); // Remove the slash
            }

            $pathInfo = $this->resolvedPathInfo;
        }

        return $pathInfo;
    }

    public function getRealPathInfo(): string
    {
        return parent::getPathInfo();
    }

    public function getProductId(): mixed
    {
        // InputBag::get() refuses an array, and PHP reads the `product.id[]` filter of the API as `product_id`.
        $productId = $this->attributes->get('product_id') ?? $this->query->all()['product_id'] ?? null;

        return \is_array($productId) ? null : $productId;
    }

    public function getUriAddingParameters(?array $parameters = null): string
    {
        $uri = $this->getUri();

        $additionalQs = '';

        foreach ($parameters as $key => $value) {
            $additionalQs .= \sprintf('&%s=%s', $key, $value);
        }

        if ('' === $this->getQueryString()) {
            $additionalQs = '?'.ltrim($additionalQs, '&');
        }

        return $uri.$additionalQs;
    }

    public function toString($withContent = true): string
    {
        $headers = clone $this->headers;
        $headers->remove('cookie');
        $headers->remove('authorization');
        $headers->remove('php-auth-user');
        $headers->remove('php-auth-pw');
        $headers->remove('php-auth-digest');

        $string =
            \sprintf('%s %s %s', $this->getMethod(), $this->getRequestUri(), $this->server->get('SERVER_PROTOCOL'))
            ."\r\n".$headers."\r\n";

        if (true === $withContent) {
            $string .= $this->getContent();
        }

        return $string;
    }

    public function setControllerType(?string $controllerType): void
    {
        $this->controllerType = $controllerType;
    }

    public function isControllerType(?string $controllerType): bool
    {
        return $this->controllerType === $controllerType;
    }

    public function fromAdmin(): bool
    {
        return BaseAdminController::CONTROLLER_TYPE === $this->controllerType;
    }

    public function fromFront(): bool
    {
        return BaseFrontController::CONTROLLER_TYPE === $this->controllerType;
    }

    public static function createFromBase(BaseRequest $request): self
    {
        $theliaRequest = new self(
            $request->query->all(),
            $request->request->all(),
            $request->attributes->all(),
            $request->cookies->all(),
            // A file field left empty is null at this point, and a new FileBag refuses a null at the
            // top level: the field is simply absent, as the Symfony request answers it anyway.
            array_filter($request->files->all(), static fn (mixed $file): bool => null !== $file),
            $request->server->all(),
            $request->getContent()
        );

        if ($request->hasSession()) {
            $theliaRequest->setSession($request->getSession());
        }

        $theliaRequest->setMethod($request->getMethod());
        $theliaRequest->setLocale($request->getLocale());
        $format = $request->getRequestFormat(null);
        if ($format !== null) {
            $theliaRequest->setRequestFormat($format);
        }

        return $theliaRequest;
    }
}
