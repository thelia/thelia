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

namespace Thelia\Core\Translation\Layer;

/**
 * One message of a surface in one locale: what each layer says, and what the shop shows.
 */
final readonly class TranslationEntry
{
    public const string OVERLAY_LAYER = 'overlay';

    /**
     * @param array<string, string|null> $layerMessages the message of each layer, by layer name, the overlay last; null where the layer does not define it
     * @param bool                       $used          whether a source of the surface translates this message
     */
    public function __construct(
        public string $id,
        public ?string $reference,
        public array $layerMessages,
        public bool $used,
    ) {
    }

    /** The message the shop shows: the one of the last layer that defines it. */
    public function message(): ?string
    {
        $defined = array_filter($this->layerMessages, static fn (?string $message): bool => null !== $message);

        return [] === $defined ? null : $defined[array_key_last($defined)];
    }

    public function isMissing(): bool
    {
        return null === $this->message();
    }

    public function isOverridden(): bool
    {
        return null !== ($this->layerMessages[self::OVERLAY_LAYER] ?? null);
    }
}
