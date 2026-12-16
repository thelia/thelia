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

namespace Thelia\Domain\Webhook;

use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\HttpClient\Exception\TimeoutExceptionInterface;

/**
 * Why a request got no answer at all, in words a merchant reads. The exception itself is
 * never kept: its message quotes the address, and its class means nothing to a merchant.
 */
enum WebhookTransportFailure: string
{
    case Timeout = 'timeout';
    case ConnectionRefused = 'connection_refused';
    case Tls = 'tls';
    case Dns = 'dns';
    case Other = 'other';

    public static function of(\Throwable $exception): self
    {
        if ($exception instanceof TimeoutExceptionInterface) {
            return self::Timeout;
        }

        // The HTTP clients say it in the message only, in the words of curl or of PHP
        // streams, which end it with the address ('… for "https://…"'): the address is
        // left out, its host could hold any of the words looked for.
        $message = strtolower((string) preg_replace('/ for "[^"]*"\.?$/', '', $exception->getMessage()));

        // The refusal is looked for before TLS: curl names the host it could not reach.
        return match (true) {
            str_contains($message, 'timed out'), str_contains($message, 'timeout') => self::Timeout,
            str_contains($message, 'resolve'), str_contains($message, 'getaddrinfo'), str_contains($message, 'name or service not known') => self::Dns,
            str_contains($message, 'refused'), str_contains($message, 'failed to connect'), str_contains($message, "couldn't connect"), str_contains($message, 'could not connect') => self::ConnectionRefused,
            str_contains($message, 'ssl'), str_contains($message, 'tls'), str_contains($message, 'certificate') => self::Tls,
            default => self::Other,
        };
    }

    public function message(): TranslatableMessage
    {
        return new TranslatableMessage(match ($this) {
            self::Timeout => 'The address did not answer in time.',
            self::ConnectionRefused => 'The address refused the connection.',
            self::Tls => 'The secure connection to the address failed (TLS certificate).',
            self::Dns => 'The host name of the address could not be found.',
            self::Other => 'The request could not reach the address.',
        });
    }
}
