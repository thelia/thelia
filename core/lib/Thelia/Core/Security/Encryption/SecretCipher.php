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

use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Encrypts the secrets the shop stores (API keys of modules, SMTP password, TOTP and
 * webhook secrets) with a key that never lives in the database.
 *
 * The key is THELIA_ENCRYPTION_KEY, read from the environment, so the Symfony secrets
 * vault provides it as well. It is distinct from APP_SECRET: replacing one does not
 * break the other. The encryption is authenticated (XSalsa20-Poly1305): an altered value
 * is refused, never decrypted into a wrong one.
 *
 * A stored value reads "thelia:enc:v1:<key id>:<base64 of nonce and box>". The prefix
 * tells an encrypted value from a value stored in clear by a previous version, and the
 * key id tells which key a value needs, which lets a key rotation resume where it stopped.
 */
#[Autoconfigure(public: true)]
final readonly class SecretCipher
{
    public const string ENVIRONMENT_VARIABLE = 'THELIA_ENCRYPTION_KEY';

    private const string PREFIX = 'thelia:enc:v1:';

    private ?string $key;

    private bool $keyInvalid;

    public function __construct(
        #[\SensitiveParameter]
        #[Autowire('%env(default::THELIA_ENCRYPTION_KEY)%')]
        ?string $encodedKey,
    ) {
        $key = null;
        $keyInvalid = false;

        if (null !== $encodedKey && '' !== trim($encodedKey)) {
            $decoded = base64_decode(trim($encodedKey), true);

            if (false === $decoded || \SODIUM_CRYPTO_SECRETBOX_KEYBYTES !== \strlen($decoded)) {
                $keyInvalid = true;
            } else {
                $key = $decoded;
            }
        }

        $this->key = $key;
        $this->keyInvalid = $keyInvalid;
    }

    public static function generateKey(): string
    {
        return base64_encode(sodium_crypto_secretbox_keygen());
    }

    public static function isEncrypted(?string $value): bool
    {
        return null !== $value && str_starts_with($value, self::PREFIX);
    }

    /**
     * @return string|null the id of the key an encrypted value needs, null for a value in clear
     */
    public static function keyIdOf(?string $value): ?string
    {
        if (!self::isEncrypted($value)) {
            return null;
        }

        $separator = strpos((string) $value, ':', \strlen(self::PREFIX));

        return false === $separator ? null : substr((string) $value, \strlen(self::PREFIX), $separator - \strlen(self::PREFIX));
    }

    public function hasKey(): bool
    {
        return null !== $this->key;
    }

    /**
     * @throws EncryptionKeyException
     */
    public function keyId(): string
    {
        return substr(hash_hmac('sha256', 'thelia-encryption-key-id', $this->key()), 0, 8);
    }

    /**
     * @throws EncryptionKeyException when no key is configured: a new secret is never stored in clear
     */
    public function encrypt(#[\SensitiveParameter] string $plain): string
    {
        $nonce = random_bytes(\SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return self::PREFIX.$this->keyId().':'.base64_encode($nonce.sodium_crypto_secretbox($plain, $nonce, $this->key()));
    }

    /**
     * @throws EncryptionKeyException    when no key is configured
     * @throws SecretDecryptionException when the value needs another key, or was altered
     */
    public function decrypt(#[\SensitiveParameter] string $stored): string
    {
        $keyId = self::keyIdOf($stored);

        if (null === $keyId) {
            throw SecretDecryptionException::altered();
        }

        if (!hash_equals($this->keyId(), $keyId)) {
            throw SecretDecryptionException::encryptedWithAnotherKey($keyId);
        }

        $raw = base64_decode(substr($stored, \strlen(self::PREFIX) + \strlen($keyId) + 1), true);

        if (false === $raw || \strlen($raw) < \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + \SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            throw SecretDecryptionException::altered();
        }

        $plain = sodium_crypto_secretbox_open(
            substr($raw, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $this->key(),
        );

        if (false === $plain) {
            throw SecretDecryptionException::altered();
        }

        return $plain;
    }

    private function key(): string
    {
        if ($this->keyInvalid) {
            throw EncryptionKeyException::invalid();
        }

        return $this->key ?? throw EncryptionKeyException::missing();
    }
}
