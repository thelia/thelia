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
 * What the models use to seal a secret before it is saved and to open it when it is read.
 * The models are not services: the kernel hands this class the cipher of the container
 * when it boots, so the key may come from the Symfony secrets vault. Before that (the
 * standalone installer), the key is read from the process environment.
 *
 * A value stored in clear by a version that did not encrypt is read as it is, and sealed
 * the next time it is saved. An empty value stays empty: it means "not set".
 */
final class StoredSecret
{
    private static ?\Closure $cipherFactory = null;

    private static ?SecretCipher $cipher = null;

    /**
     * @param \Closure(): SecretCipher $cipherFactory
     *
     * @internal called by the kernel when it boots
     */
    public static function useCipher(\Closure $cipherFactory): void
    {
        self::$cipherFactory = $cipherFactory;
        self::$cipher = null;
    }

    public static function cipher(): SecretCipher
    {
        if (null !== self::$cipher) {
            return self::$cipher;
        }

        if (null !== self::$cipherFactory) {
            return self::$cipher = (self::$cipherFactory)();
        }

        $fromEnvironment = $_SERVER[SecretCipher::ENVIRONMENT_VARIABLE] ?? $_ENV[SecretCipher::ENVIRONMENT_VARIABLE] ?? getenv(SecretCipher::ENVIRONMENT_VARIABLE);

        return self::$cipher = new SecretCipher(\is_string($fromEnvironment) ? $fromEnvironment : null);
    }

    /**
     * @throws EncryptionKeyException when no key is configured
     */
    public static function seal(#[\SensitiveParameter] ?string $value): ?string
    {
        if (null === $value || '' === $value || SecretCipher::isEncrypted($value)) {
            return $value;
        }

        return self::cipher()->encrypt($value);
    }

    /**
     * @throws EncryptionKeyException    when the value is encrypted and no key is configured
     * @throws SecretDecryptionException when the value needs another key, or was altered
     */
    public static function open(#[\SensitiveParameter] ?string $value): ?string
    {
        if (!SecretCipher::isEncrypted($value)) {
            return $value;
        }

        return self::cipher()->decrypt((string) $value);
    }
}
