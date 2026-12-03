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

namespace Thelia\Domain\Search\Log;

use Psr\Log\LoggerInterface;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Thelia\Core\Event\Cart\CartEvent;
use Thelia\Core\Event\Product\ProductSearchedEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Search\Dictionary\SearchTermNormalizer;
use Thelia\Domain\Search\Log\Message\MarkSearchConverted;
use Thelia\Domain\Search\Log\Message\RecordSearch;

final readonly class SearchLogListener implements EventSubscriberInterface
{
    public const string LAST_SEARCH_SESSION_KEY = 'thelia.search_log.last_search';
    public const int TERM_LENGTH = 255;
    public const int TYPED_TERM_MAXIMUM_LENGTH = 1000;

    public function __construct(
        private SearchLogSettings $settings,
        private SearchLogQueue $queue,
        private RequestStack $requestStack,
        private LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            ProductSearchedEvent::class => ['onProductSearched', 0],
            TheliaEvents::CART_ADDITEM => ['onCartItemAdded', -128],
            KernelEvents::TERMINATE => ['flush', 0],
            ConsoleEvents::TERMINATE => ['flush', 0],
            WorkerMessageHandledEvent::class => ['flush', 0],
            WorkerMessageFailedEvent::class => ['flush', 0],
        ];
    }

    public function onProductSearched(ProductSearchedEvent $event): void
    {
        try {
            $this->startedSession()?->remove(self::LAST_SEARCH_SESSION_KEY);

            if (!$this->settings->enabled()) {
                return;
            }

            if (
                !mb_check_encoding($event->getTerm(), 'UTF-8')
                || mb_strlen($event->getTerm()) > self::TYPED_TERM_MAXIMUM_LENGTH
                || PersonalDataInSearchTerm::found($event->getTerm())
            ) {
                return;
            }

            $term = mb_substr(SearchTermNormalizer::key($event->getTerm()), 0, self::TERM_LENGTH);

            if ('' === $term || PersonalDataInSearchTerm::found($term) || !$this->sampled()) {
                return;
            }

            $searchKey = bin2hex(random_bytes(16));
            $recorded = $this->queue->record(
                new RecordSearch($term, $event->getLocale(), max(0, $event->getHits()), $searchKey, time()),
                $this->requestStack->getMainRequest()?->getClientIp(),
            );

            if ($recorded) {
                $this->sessionToRemember()?->set(self::LAST_SEARCH_SESSION_KEY, $searchKey);
            }
        } catch (\Throwable $exception) {
            $this->logger->error('A search could not be logged: {exception}.', ['exception' => $exception::class]);
        }
    }

    public function onCartItemAdded(CartEvent $event): void
    {
        if ($event->isOfferedByAPromotion() || null === $event->getCartItem()) {
            return;
        }

        try {
            $searchKey = $this->startedSession()?->remove(self::LAST_SEARCH_SESSION_KEY);

            if (\is_string($searchKey) && '' !== $searchKey && $this->settings->enabled()) {
                $this->queue->convert(new MarkSearchConverted($searchKey));
            }
        } catch (\Throwable $exception) {
            $this->logger->error('A cart addition could not be tied to a search: {exception}.', ['exception' => $exception::class]);
        }
    }

    public function flush(): void
    {
        $this->queue->flush();
    }

    private function sampled(): bool
    {
        $rate = $this->settings->sampleRate();

        return $rate >= 100 || ($rate > 0 && random_int(1, 100) <= $rate);
    }

    private function sessionToRemember(): ?SessionInterface
    {
        $request = $this->requestStack->getMainRequest();

        if (null === $request || !$request->hasSession() || true === $request->attributes->get('_stateless')) {
            return null;
        }

        if ($request->attributes->has('_api_resource_class')) {
            return $this->startedSession();
        }

        return $request->getSession();
    }

    private function startedSession(): ?SessionInterface
    {
        $request = $this->requestStack->getMainRequest();

        if (null === $request || !$request->hasSession() || true === $request->attributes->get('_stateless')) {
            return null;
        }

        $session = $request->getSession();

        return $session->isStarted() || $request->hasPreviousSession() ? $session : null;
    }
}
