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

namespace Thelia\Core\Security\RefreshToken;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Thelia\Core\Security\Token\TokenFingerprint;

/**
 * Cache-backed JWT refresh token storage with single-use rotation.
 *
 * The token itself is opaque (cryptographically random). The cache item
 * key is the fingerprint of the token, so that reading the cache gives nothing
 * to present to the API; the value names the account and carries its marks. Lookup
 * deletes the item before returning, so the same refresh token cannot
 * be replayed: callers MUST issue a fresh one in the same flow.
 *
 * Storage is the `thelia.cache.security` pool, which nothing empties on a
 * deployment or on a cache clear, so releasing a new version does not sign the
 * API clients out. Eviction still forces a re-login: a cache server configured
 * to drop the oldest keys under memory pressure will disconnect clients.
 */
final readonly class RefreshTokenService
{
    public const string SCOPE_ADMIN = 'admin';
    public const string SCOPE_CUSTOMER = 'customer';

    private const string CACHE_NAMESPACE = 'jwt_refresh_';
    private const int TOKEN_BYTES = 64;

    public function __construct(
        #[Autowire(service: 'thelia.cache.security')]
        private CacheItemPoolInterface $cache,
        #[Autowire(param: 'thelia.security.jwt_refresh_token_ttl')]
        private int $ttl,
    ) {
    }

    /**
     * @param string|null $credentialMark see CredentialMark::of(); the refresh endpoints refuse a token issued without it
     */
    public function issue(string $username, string $scope, ?string $secondFactorMark = null, ?string $credentialMark = null): string
    {
        $this->assertScope($scope);

        $token = bin2hex(random_bytes(self::TOKEN_BYTES));
        $item = $this->cache->getItem(self::CACHE_NAMESPACE.TokenFingerprint::of($token));
        $payload = ['username' => $username, 'scope' => $scope, 'second_factor' => $secondFactorMark];

        if (null !== $credentialMark) {
            $payload['credential'] = $credentialMark;
        }

        $item->set($payload);
        $item->expiresAfter($this->ttl);
        $this->cache->save($item);

        return $token;
    }

    /**
     * @return array{username: string, scope: string, second_factor?: string|null, credential?: string}|null
     */
    public function consume(#[\SensitiveParameter] string $token): ?array
    {
        if ('' === $token) {
            return null;
        }

        $key = self::CACHE_NAMESPACE.TokenFingerprint::of($token);
        $item = $this->cache->getItem($key);

        if (!$item->isHit()) {
            // A token issued before 3.5.0 is still kept under its own value, until it is used or expires.
            $key = self::CACHE_NAMESPACE.$token;
            $item = ctype_xdigit($token) && \strlen($token) === 2 * self::TOKEN_BYTES ? $this->cache->getItem($key) : null;

            if (null === $item || !$item->isHit()) {
                return null;
            }
        }

        $payload = $item->get();
        $this->cache->deleteItem($key);

        if (!\is_array($payload) || !isset($payload['username'], $payload['scope'])) {
            return null;
        }

        return $payload;
    }

    public function ttl(): int
    {
        return $this->ttl;
    }

    private function assertScope(string $scope): void
    {
        if (!\in_array($scope, [self::SCOPE_ADMIN, self::SCOPE_CUSTOMER], true)) {
            throw new \InvalidArgumentException(\sprintf('Unknown refresh token scope "%s".', $scope));
        }
    }
}
