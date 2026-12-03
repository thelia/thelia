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
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Contracts\Service\ResetInterface;
use Thelia\Domain\Search\Log\Message\MarkSearchConverted;
use Thelia\Domain\Search\Log\Message\MarkSearchConvertedHandler;
use Thelia\Domain\Search\Log\Message\RecordSearch;
use Thelia\Domain\Search\Log\Message\RecordSearchHandler;

final class SearchLogQueue implements ResetInterface
{
    private const int IPV6_NETWORK_BYTES = 8;
    private const string IPV4_MAPPED_PREFIX = "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff";

    /** @var list<array{RecordSearch, ?string}> */
    private array $searches = [];

    /** @var list<MarkSearchConverted> */
    private array $conversions = [];

    public function __construct(
        private readonly MessageBusInterface $bus,
        #[Autowire(service: 'limiter.search_log_per_client')]
        private readonly RateLimiterFactoryInterface $perClientLimiter,
        private readonly LoggerInterface $logger,
        #[Autowire('%kernel.secret%')]
        private readonly string $secret,
        private readonly RecordSearchHandler $recordSearchHandler = new RecordSearchHandler(),
        private readonly MarkSearchConvertedHandler $markSearchConvertedHandler = new MarkSearchConvertedHandler(),
    ) {
    }

    public function limiterKey(string $clientIp): string
    {
        return hash_hmac('sha256', self::network($clientIp), $this->secret);
    }

    private static function network(string $clientIp): string
    {
        if (false === filter_var($clientIp, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6)) {
            return $clientIp;
        }

        $address = inet_pton($clientIp);

        if (false === $address) {
            return $clientIp;
        }

        if (str_starts_with($address, self::IPV4_MAPPED_PREFIX)) {
            return (string) inet_ntop(substr($address, \strlen(self::IPV4_MAPPED_PREFIX)));
        }

        return bin2hex(substr($address, 0, self::IPV6_NETWORK_BYTES)).'::/64';
    }

    public function record(RecordSearch $search, ?string $clientIp): void
    {
        $this->searches[] = [$search, $clientIp];
    }

    public function convert(MarkSearchConverted $conversion): void
    {
        $this->conversions[] = $conversion;
    }

    public function flush(): void
    {
        $searches = $this->searches;
        $conversions = $this->conversions;
        $this->reset();

        foreach ($searches as [$search, $clientIp]) {
            if ($this->accepted($clientIp)) {
                $this->dispatch($search);
            }
        }

        foreach ($conversions as $conversion) {
            $this->dispatch($conversion);
        }
    }

    public function reset(): void
    {
        $this->searches = [];
        $this->conversions = [];
    }

    private function accepted(?string $clientIp): bool
    {
        if (null === $clientIp || '' === $clientIp) {
            return true;
        }

        try {
            return $this->perClientLimiter->create($this->limiterKey($clientIp))->consume()->isAccepted();
        } catch (\Throwable $exception) {
            $this->logger->warning('The search log rate limiter failed ({exception}), the search is logged.', ['exception' => $exception::class]);

            return true;
        }
    }

    private function dispatch(RecordSearch|MarkSearchConverted $message): void
    {
        try {
            $this->bus->dispatch($message);

            return;
        } catch (\Throwable $exception) {
            $this->logger->warning('{message} could not be queued ({exception}), it is written now.', [
                'message' => $message->describe(),
                'exception' => $exception::class,
            ]);
        }

        try {
            $message instanceof RecordSearch
                ? ($this->recordSearchHandler)($message)
                : ($this->markSearchConvertedHandler)($message);
        } catch (\Throwable $exception) {
            $this->logger->error('{message} could not be written: {exception}.', [
                'message' => $message->describe(),
                'exception' => $exception::class,
            ]);
        }
    }
}
