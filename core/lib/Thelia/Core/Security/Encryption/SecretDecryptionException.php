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

namespace Thelia\Core\Security\Encryption;

/**
 * A stored secret that cannot be decrypted. It is never read as an empty or a guessed
 * value: a missing key would look like a missing setting, an altered one like a wrong one.
 */
final class SecretDecryptionException extends \RuntimeException
{
    public static function encryptedWithAnotherKey(string $keyId): self
    {
        return new self(\sprintf(
            'A stored secret was encrypted with the key %s, which is not the configured one: give the previous key to "php Thelia thelia:secrets:encrypt", or write the secret again.',
            $keyId,
        ));
    }

    public static function altered(): self
    {
        return new self('A stored secret was altered or is truncated: it is refused rather than read as a wrong value. Write the secret again.');
    }
}
