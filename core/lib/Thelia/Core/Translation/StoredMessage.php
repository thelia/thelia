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

namespace Thelia\Core\Translation;

use Symfony\Component\Translation\TranslatableMessage;

/**
 * A message kept in a text column and translated when it is read, in the language of
 * whoever reads it, rather than in the one active when it was written (a worker has
 * no administrator behind it).
 *
 * It is stored as a JSON object, its source text and its parameters, a parameter
 * being a value or another message:
 *
 *     {"message":"The product sale element id %id doesn't exist","parameters":{"%id":"999999"}}
 *
 * A column written before holds plain text, which reads back as it is.
 */
final class StoredMessage
{
    private const int MAX_DEPTH = 8;

    /**
     * @return array{message: string, parameters: array<string, mixed>, domain?: string}
     */
    public static function toArray(TranslatableMessage $message): array
    {
        $parameters = [];

        foreach ($message->getParameters() as $name => $value) {
            $parameters[(string) $name] = match (true) {
                $value instanceof TranslatableMessage => self::toArray($value),
                null === $value, \is_scalar($value) => $value,
                $value instanceof \Stringable => (string) $value,
                default => '',
            };
        }

        $stored = ['message' => $message->getMessage(), 'parameters' => $parameters];

        if (null !== $message->getDomain()) {
            $stored['domain'] = $message->getDomain();
        }

        return $stored;
    }

    /**
     * @param array<string, scalar> $extra machine-readable details kept beside the message, never translated
     */
    public static function encode(TranslatableMessage $message, array $extra = []): string
    {
        return json_encode(self::toArray($message) + $extra, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR);
    }

    /**
     * The message a column holds, or null when it holds plain text written before.
     */
    public static function decode(?string $stored): ?TranslatableMessage
    {
        if (null === $stored || !str_starts_with($stored, '{')) {
            return null;
        }

        try {
            $data = json_decode($stored, true, self::MAX_DEPTH * 2, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return \is_array($data) ? self::fromArray($data) : null;
    }

    /**
     * @param array<mixed> $data
     */
    public static function fromArray(array $data, int $depth = 0): ?TranslatableMessage
    {
        if (!isset($data['message']) || !\is_string($data['message']) || $depth > self::MAX_DEPTH) {
            return null;
        }

        $parameters = [];

        foreach (\is_array($data['parameters'] ?? null) ? $data['parameters'] : [] as $name => $value) {
            $parameters[(string) $name] = match (true) {
                \is_array($value) => self::fromArray($value, $depth + 1) ?? '',
                null === $value, \is_scalar($value) => $value,
                default => '',
            };
        }

        return new TranslatableMessage($data['message'], $parameters, isset($data['domain']) && \is_string($data['domain']) ? $data['domain'] : null);
    }

    /**
     * What a column says, in the language of the reader: a stored message translated,
     * plain text as it is.
     */
    public static function display(?string $stored, ?string $locale = null): ?string
    {
        $message = self::decode($stored);

        return null === $message ? $stored : self::translate($message, $locale);
    }

    public static function translate(TranslatableMessage $message, ?string $locale = null): string
    {
        try {
            return $message->trans(Translator::getInstance(), $locale);
        } catch (\RuntimeException) {
            // No translator outside the kernel: the source text, its parameters filled in.
            return strtr($message->getMessage(), array_map(
                static fn (mixed $value): string => $value instanceof TranslatableMessage ? self::translate($value, $locale) : (string) $value,
                $message->getParameters(),
            ));
        }
    }
}
