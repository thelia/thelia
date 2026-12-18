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

namespace Thelia\Tests\Unit\Security\Encryption;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Thelia\Core\Security\Encryption\EncryptionKeyException;
use Thelia\Core\Security\Encryption\SecretCipher;
use Thelia\Core\Security\Encryption\SecretDecryptionException;

final class SecretCipherTest extends TestCase
{
    public static function secrets(): iterable
    {
        yield 'an API key' => ['sk_live_51HxYzAbCdEfGhIjKlMnOp'];
        yield 'an empty value' => [''];
        yield 'a very long value' => [str_repeat('0123456789abcdef', 4096)];
        yield 'bytes that are not UTF-8' => ["\x00\xff\xfe secret \x80"];
    }

    #[DataProvider('secrets')]
    public function testASecretComesBackAsItWasAndIsNotReadableOnceEncrypted(string $secret): void
    {
        $cipher = new SecretCipher(SecretCipher::generateKey());
        $encrypted = $cipher->encrypt($secret);

        self::assertTrue(SecretCipher::isEncrypted($encrypted));
        self::assertSame($secret, $cipher->decrypt($encrypted));

        if ('' !== $secret) {
            self::assertStringNotContainsString($secret, $encrypted);
        }
    }

    public function testTwoEncryptionsOfTheSameSecretDiffer(): void
    {
        $cipher = new SecretCipher(SecretCipher::generateKey());

        self::assertNotSame($cipher->encrypt('same'), $cipher->encrypt('same'));
    }

    public function testAValueInClearIsNotTakenForAnEncryptedOne(): void
    {
        self::assertFalse(SecretCipher::isEncrypted('sk_live_51HxYzAbCdEfGhIjKlMnOp'));
        self::assertFalse(SecretCipher::isEncrypted(''));
        self::assertFalse(SecretCipher::isEncrypted(null));
        self::assertNull(SecretCipher::keyIdOf('sk_live_51HxYzAbCdEfGhIjKlMnOp'));
    }

    public function testTheValueNamesTheKeyItNeeds(): void
    {
        $cipher = new SecretCipher(SecretCipher::generateKey());

        self::assertSame($cipher->keyId(), SecretCipher::keyIdOf($cipher->encrypt('secret')));
        self::assertNotSame($cipher->keyId(), (new SecretCipher(SecretCipher::generateKey()))->keyId());
    }

    public static function alterations(): iterable
    {
        yield 'a character of the box changed' => [static fn (string $value): string => substr($value, 0, -6).('A' === $value[-6] ? 'B' : 'A').substr($value, -5)];
        yield 'truncated' => [static fn (string $value): string => substr($value, 0, -12)];
        yield 'not base64' => [static fn (string $value): string => substr($value, 0, strrpos($value, ':') + 1).'***'];
        yield 'nothing after the key id' => [static fn (string $value): string => substr($value, 0, strrpos($value, ':') + 1)];
    }

    #[DataProvider('alterations')]
    public function testAnAlteredValueIsRefusedNeverReadAsAnotherValue(\Closure $alter): void
    {
        $cipher = new SecretCipher(SecretCipher::generateKey());

        $this->expectException(SecretDecryptionException::class);
        $cipher->decrypt($alter($cipher->encrypt('sk_live_51HxYzAbCdEfGhIjKlMnOp')));
    }

    public function testAValueEncryptedWithAnotherKeyIsAnExplicitErrorNamingThatKey(): void
    {
        $previous = new SecretCipher(SecretCipher::generateKey());
        $encrypted = $previous->encrypt('secret');

        $this->expectException(SecretDecryptionException::class);
        $this->expectExceptionMessage($previous->keyId());
        (new SecretCipher(SecretCipher::generateKey()))->decrypt($encrypted);
    }

    public function testWithoutAKeyNothingIsEncryptedAndTheMessageNamesTheVariable(): void
    {
        $cipher = new SecretCipher(null);
        self::assertFalse($cipher->hasKey());

        $this->expectException(EncryptionKeyException::class);
        $this->expectExceptionMessage('THELIA_ENCRYPTION_KEY');
        $cipher->encrypt('secret');
    }

    public function testWithoutAKeyAnEncryptedValueIsAnErrorNotAnEmptyValue(): void
    {
        $encrypted = (new SecretCipher(SecretCipher::generateKey()))->encrypt('secret');

        $this->expectException(EncryptionKeyException::class);
        (new SecretCipher(''))->decrypt($encrypted);
    }

    public function testAKeyThatIsNotThirtyTwoBytesInBase64IsRefusedWithoutBeingRepeated(): void
    {
        $cipher = new SecretCipher('not-a-key-at-all');
        self::assertFalse($cipher->hasKey());

        try {
            $cipher->encrypt('secret');
            self::fail('An invalid key must not encrypt.');
        } catch (EncryptionKeyException $error) {
            self::assertStringNotContainsString('not-a-key-at-all', $error->getMessage());
        }
    }
}
