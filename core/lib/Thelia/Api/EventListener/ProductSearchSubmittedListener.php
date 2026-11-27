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

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\State\Pagination\PaginatorInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Api\Resource\Product;
use Thelia\Api\Routing\RequestOperationResolver;
use Thelia\Core\Event\Product\ProductSearchedEvent;
use Thelia\Model\Lang;

#[AsEventListener(event: KernelEvents::RESPONSE)]
final readonly class ProductSearchSubmittedListener
{
    public const string PARAMETER = 'searchSubmitted';

    public function __construct(
        private RequestOperationResolver $operationResolver,
        private EventDispatcherInterface $dispatcher,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(ResponseEvent $event): void
    {
        try {
            if (!$event->isMainRequest() || !$event->getResponse()->isSuccessful()) {
                return;
            }

            $request = $event->getRequest();

            if (!$this->isSubmittedFrontProductSearch($request)) {
                return;
            }

            $term = trim((string) $request->query->get('title'));
            $hits = $this->hits($request->attributes->get('data'));

            if ('' === $term || null === $hits) {
                return;
            }

            $this->dispatcher->dispatch(new ProductSearchedEvent($term, $this->locale($request), $hits));
        } catch (\Throwable $exception) {
            $this->logger->error('A product search of the API could not be announced: {exception}.', ['exception' => $exception::class]);
        }
    }

    private function isSubmittedFrontProductSearch(Request $request): bool
    {
        $query = $request->query->all();
        $submitted = $query[self::PARAMETER] ?? null;
        $page = $query['page'] ?? 1;

        if (!$request->isMethod(Request::METHOD_GET)
            || Product::class !== $request->attributes->get('_api_resource_class')
            || !\is_scalar($submitted)
            || true !== filter_var($submitted, \FILTER_VALIDATE_BOOL, \FILTER_NULL_ON_FAILURE)
            || !\is_string($query['title'] ?? null)
            || !\is_scalar($page)
            || (int) $page > 1
        ) {
            return false;
        }

        $operation = $this->operationResolver->find($request);

        return $operation instanceof CollectionOperationInterface
            && str_starts_with((string) $operation->getUriTemplate(), '/front/');
    }

    private function hits(mixed $data): ?int
    {
        if ($data instanceof PaginatorInterface) {
            return (int) $data->getTotalItems();
        }

        if (\is_array($data)) {
            return \count($data);
        }

        if ($data instanceof \Countable) {
            return \count($data);
        }

        return null;
    }

    private function locale(Request $request): string
    {
        $requested = $request->query->all()['locale'] ?? null;
        $default = null;

        foreach (Lang::getActiveLangs() as $lang) {
            if ($requested === $lang->getLocale()) {
                return $lang->getLocale();
            }

            if ($lang->getByDefault()) {
                $default = $lang->getLocale();
            }
        }

        return $default ?? Lang::getDefaultLanguage()->getLocale();
    }
}
