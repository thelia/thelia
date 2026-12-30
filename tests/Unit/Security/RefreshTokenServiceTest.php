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

namespace Thelia\Tests\Unit\Security;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Thelia\Core\Security\RefreshToken\RefreshTokenService;

/**
 * A refresh token is a bearer credential: whoever reads the cache that keeps it must not
 * find in it a value to present to the API.
 */
final class RefreshTokenServiceTest extends TestCase
{
    public function testTheCacheKeepsAFingerprintOfTheTokenNeverTheTokenItself(): void
    {
        $cache = new ArrayAdapter();
        $token = (new RefreshTokenService($cache, 3600))->issue('admin', RefreshTokenService::SCOPE_ADMIN);

        $stored = serialize($cache->getValues());

        self::assertStringNotContainsString($token, $stored);
        self::assertStringContainsString(hash('sha256', $token), $stored);
    }

    public function testTheTokenIsConsumedOnceByItsFingerprint(): void
    {
        $service = new RefreshTokenService(new ArrayAdapter(), 3600);
        $token = $service->issue('admin', RefreshTokenService::SCOPE_ADMIN, 'mark');

        self::assertSame(['username' => 'admin', 'scope' => RefreshTokenService::SCOPE_ADMIN, 'second_factor' => 'mark'], $service->consume($token));
        self::assertNull($service->consume($token), 'A refresh token is single use.');
    }

    public function testTheCredentialMarkIsHandedBackWithTheToken(): void
    {
        $service = new RefreshTokenService(new ArrayAdapter(), 3600);

        $marked = $service->consume($service->issue('admin', RefreshTokenService::SCOPE_ADMIN, null, 'credential'));
        $unmarked = $service->consume($service->issue('admin', RefreshTokenService::SCOPE_ADMIN));

        self::assertSame('credential', $marked['credential'] ?? null);
        self::assertArrayNotHasKey('credential', $unmarked ?? [], 'A caller that gives no mark gets a token without one.');
    }

    public function testTheFingerprintReadInTheCacheIsNotAToken(): void
    {
        $cache = new ArrayAdapter();
        $service = new RefreshTokenService($cache, 3600);
        $token = $service->issue('admin', RefreshTokenService::SCOPE_ADMIN);

        self::assertNull($service->consume(hash('sha256', $token)));
        self::assertNotNull($service->consume($token));
    }

    public function testATokenIssuedBeforeTheUpdateIsStillConsumedOnce(): void
    {
        $cache = new ArrayAdapter();
        $token = bin2hex(random_bytes(64));
        $item = $cache->getItem('jwt_refresh_'.$token);
        $item->set(['username' => 'customer@example.com', 'scope' => RefreshTokenService::SCOPE_CUSTOMER]);
        $cache->save($item);

        $service = new RefreshTokenService($cache, 3600);

        self::assertSame(['username' => 'customer@example.com', 'scope' => RefreshTokenService::SCOPE_CUSTOMER], $service->consume($token));
        self::assertNull($service->consume($token));
        self::assertFalse($cache->hasItem('jwt_refresh_'.$token));
    }
}
