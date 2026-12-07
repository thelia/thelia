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
 * No encryption key is configured, or the one configured is not a key: a secret can be
 * neither written nor read back. The message names the variable, never its value.
 */
final class EncryptionKeyException extends \RuntimeException
{
    public static function missing(): self
    {
        return new self(\sprintf(
            '%s is not set: secrets cannot be encrypted. Generate a key with "php Thelia thelia:secrets:generate-key" and declare it in the environment or in the Symfony secrets vault.',
            SecretCipher::ENVIRONMENT_VARIABLE,
        ));
    }

    public static function invalid(): self
    {
        return new self(\sprintf(
            '%s is not a key: it must be 32 random bytes encoded in base64, as "php Thelia thelia:secrets:generate-key" prints.',
            SecretCipher::ENVIRONMENT_VARIABLE,
        ));
    }
}
