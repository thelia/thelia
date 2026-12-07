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

namespace Thelia\Core\Security\Token;

/**
 * What the database keeps of a token sent to a browser or by e-mail: its fingerprint, so
 * that reading the table gives nothing to present back.
 *
 * The tokens are long random values, so a plain SHA-256 cannot be reversed by trying
 * candidates, and it is deterministic: the row is found by the fingerprint of the token
 * presented, on the same indexed column as before. A password hash, salted at random,
 * could not be looked up that way.
 */
final class TokenFingerprint
{
    public static function of(#[\SensitiveParameter] string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Compared in constant time, so the time taken does not tell how close the token was.
     */
    public static function matches(?string $fingerprint, #[\SensitiveParameter] string $token): bool
    {
        if (null === $fingerprint || '' === $fingerprint || '' === $token) {
            return false;
        }

        return hash_equals($fingerprint, self::of($token));
    }
}
