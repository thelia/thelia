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

namespace Thelia\Core\HttpFoundation;

/**
 * Hides the passwords, the keys and the tokens of a request written as text, as
 * Request::toString() writes it: in its address, its headers and its body, whatever the
 * form, on the name of the field. Everything else is left as it was sent.
 *
 * A field that only looks like a secret is hidden too: a value missing from a journal
 * costs less than a password kept in it.
 */
final class RequestSecretMasker
{
    public const string MASK = '***';

    private const string UNREADABLE_BODY = '[body not kept]';

    /** Looked for in the name of a field, in lower case and without its separators. */
    private const string SECRET_NAME = '/passw|motdepasse|passphrase|passcode|pwd|secret|token|credential|authorization|signature|hmac|certificate|recoverycode|apikey|key$/';

    /** The mailed link that sets a password carries its token in the path. */
    private const string PASSWORD_LINK = '#(/password-create/)[^/?\s"]+#';

    /** Where a setting is written by its id: nothing in the body tells whether it holds a secret. */
    private const string SETTINGS_ADDRESS = '#^\S+ \S*/admin/(?:configs|configuration/variables)[/?\s]#';

    public static function mask(string $request): string
    {
        [$head, $body] = array_pad(explode("\r\n\r\n", $request, 2), 2, null);

        $lines = explode("\r\n", $head);
        $contentType = '';
        $writesASetting = 1 === preg_match(self::SETTINGS_ADDRESS, $lines[0]);

        foreach ($lines as $position => $line) {
            if (0 === $position) {
                $lines[$position] = self::maskAddress($line);

                continue;
            }

            [$name, $value] = array_pad(explode(':', $line, 2), 2, '');

            if ('content-type' === strtolower($name)) {
                $contentType = strtolower(trim($value));
            }

            $lines[$position] = self::isSecret($name) && '' !== trim($value)
                ? $name.': '.self::MASK
                : self::maskAddress($line);
        }

        $masked = implode("\r\n", $lines);

        return null === $body ? $masked : $masked."\r\n\r\n".self::maskBody($body, $contentType, $writesASetting);
    }

    private static function maskBody(string $body, string $contentType, bool $writesASetting): string
    {
        if ('' === trim($body)) {
            return $body;
        }

        if (str_starts_with($contentType, 'multipart/')) {
            return self::UNREADABLE_BODY;
        }

        $isJson = str_contains($contentType, 'json');

        if ($isJson || \in_array(ltrim($body)[0], ['{', '['], true)) {
            return self::maskJson($body, $writesASetting) ?? self::UNREADABLE_BODY;
        }

        return self::maskPairs($body, $writesASetting);
    }

    /** The query string of an address, up to the space or the fragment that ends it, and the link that sets a password. */
    private static function maskAddress(string $line): string
    {
        $line = preg_replace(self::PASSWORD_LINK, '$1'.self::MASK, $line) ?? self::MASK;

        return preg_replace_callback(
            '/\?([^\s#]+)/',
            static fn (array $match): string => '?'.self::maskPairs($match[1]),
            $line,
        ) ?? self::MASK;
    }

    /** Pairs written as a form sends them, read one by one: parse_str() would rename some and drop others. */
    private static function maskPairs(string $pairs, bool $writesASetting = false): string
    {
        $fields = [];
        $secretValues = [];

        foreach (explode('&', $pairs) as $pair) {
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, null);
            $path = self::pathOf(urldecode($name));
            $fields[] = [$name, $value, $path];

            // A setting named after a secret, or ticked as one, holds it in the "value" next to its name.
            if (null !== $value
                && (('name' === end($path) && self::isSecret(urldecode($value))) || ('secret' === end($path) && !\in_array($value, ['', '0'], true)))) {
                $secretValues[] = [...\array_slice($path, 0, -1), 'value'];
            }
        }

        $masked = [];

        foreach ($fields as [$name, $value, $path]) {
            if (null === $value) {
                $masked[] = $name;

                continue;
            }

            if ('' !== $value && ([] !== array_filter($path, self::isSecret(...)) || \in_array($path, $secretValues, true) || ($writesASetting && 'variable' === $path[0]))) {
                $value = self::MASK;
            } elseif (null !== $json = self::maskNestedJson(urldecode($value))) {
                $value = urlencode($json);
            }

            $masked[] = $name.'='.$value;
        }

        return implode('&', $masked);
    }

    /** @return non-empty-list<string> form[address][city] => form, address, city */
    private static function pathOf(string $name): array
    {
        return explode('[', str_replace(']', '', $name));
    }

    private static function maskJson(string $json, bool $writesASetting): ?string
    {
        $data = json_decode($json, true, 512, \JSON_BIGINT_AS_STRING);

        if (!\is_array($data)) {
            return null;
        }

        $masked = json_encode(self::maskValues($data, $writesASetting && !isset($data['name'])), \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION);

        return false === $masked ? null : $masked;
    }

    /** A field may carry a whole object written as JSON; null for any other value, and for one that holds no secret. */
    private static function maskNestedJson(string $value): ?string
    {
        if ('' === $value || !\in_array($value[0], ['{', '['], true)) {
            return null;
        }

        $data = json_decode($value, true, 512, \JSON_BIGINT_AS_STRING);

        if (!\is_array($data) || $data === $masked = self::maskValues($data)) {
            return null;
        }

        return json_encode($masked, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION) ?: self::MASK;
    }

    /**
     * @param array<mixed> $data
     *
     * @return array<mixed>
     */
    private static function maskValues(array $data, bool $holdsASecret = false): array
    {
        $holdsASecret = $holdsASecret
            || true === ($data['secret'] ?? null)
            || (\is_string($data['name'] ?? null) && self::isSecret($data['name']));

        foreach ($data as $name => $value) {
            if (null === $value || \is_bool($value) || '' === $value) {
                continue;
            }

            if ((\is_string($name) && self::isSecret($name)) || ('value' === $name && $holdsASecret)) {
                $data[$name] = self::MASK;
            } elseif (\is_array($value)) {
                $data[$name] = self::maskValues($value);
            } elseif (\is_string($value)) {
                $data[$name] = self::maskNestedJson($value) ?? $value;
            }
        }

        return $data;
    }

    private static function isSecret(string $name): bool
    {
        return 1 === preg_match(self::SECRET_NAME, preg_replace('/[^a-z0-9]/', '', strtolower($name)) ?? '');
    }
}
