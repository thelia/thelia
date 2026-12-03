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

use Thelia\Core\Security\User\UserInterface;

class TokenProvider
{
    /**
     * A new token for every key: the account keeps its fingerprint, the key the token itself.
     */
    public function encodeKey(UserInterface $user): string
    {
        $token = bin2hex(random_bytes(32));
        $user->setToken(TokenFingerprint::of($token));

        return base64_encode(\sprintf("%s\0%s\0%s", $user->getUsername(), $token, $user->getSerial()));
    }

    public function decodeKey($key): array
    {
        $decoded = base64_decode((string) $key, true);
        $data = false === $decoded ? [] : explode("\0", $decoded, 3);

        if (3 !== \count($data)) {
            $data = ['', '', ''];
        }

        return [
            'username' => $data[0],
            'token' => $data[1],
            'serial' => $data[2],
        ];
    }
}
