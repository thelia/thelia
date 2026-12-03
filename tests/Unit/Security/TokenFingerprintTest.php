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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Thelia\Core\Security\Token\TokenFingerprint;

final class TokenFingerprintTest extends TestCase
{
    public function testTheFingerprintIsTheSha256OfTheTokenAndNeverTheTokenItself(): void
    {
        $token = bin2hex(random_bytes(32));

        self::assertSame(hash('sha256', $token), TokenFingerprint::of($token));
        self::assertNotSame($token, TokenFingerprint::of($token));
        self::assertSame(TokenFingerprint::of($token), TokenFingerprint::of($token), 'A token is looked up by its fingerprint: it must not change from one call to the next.');
    }

    public function testTheTokenMatchesItsFingerprint(): void
    {
        $token = bin2hex(random_bytes(32));

        self::assertTrue(TokenFingerprint::matches(TokenFingerprint::of($token), $token));
    }

    public static function tokensThatDoNotMatch(): iterable
    {
        $token = 'a3f1c9e2b7d4058e6a1f2c3b4d5e6f708192a3b4c5d6e7f8091a2b3c4d5e6f70';

        yield 'another token' => [TokenFingerprint::of($token), 'b3f1c9e2b7d4058e6a1f2c3b4d5e6f708192a3b4c5d6e7f8091a2b3c4d5e6f70'];
        yield 'a truncated token' => [TokenFingerprint::of($token), substr($token, 0, 32)];
        yield 'an empty token' => [TokenFingerprint::of($token), ''];
        yield 'the fingerprint read in the database' => [TokenFingerprint::of($token), TokenFingerprint::of($token)];
        yield 'nothing stored' => [null, $token];
        yield 'an empty column' => ['', ''];
        yield 'the fingerprint of an empty token' => [TokenFingerprint::of(''), ''];
    }

    #[DataProvider('tokensThatDoNotMatch')]
    public function testAnythingElseDoesNotMatch(?string $fingerprint, string $presented): void
    {
        self::assertFalse(TokenFingerprint::matches($fingerprint, $presented));
    }
}
