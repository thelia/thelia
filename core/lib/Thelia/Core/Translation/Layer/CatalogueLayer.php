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
 * A directory of translation catalogues (`<domain>.<locale>.<format>`) that a surface reads,
 * for instance the `translations/` directory of a theme.
 */
final readonly class CatalogueLayer
{
    public function __construct(
        public string $name,
        public string $directory,
    ) {
        if ('' === $name || TranslationEntry::OVERLAY_LAYER === $name) {
            throw new \InvalidArgumentException(\sprintf('"%s" cannot name a catalogue layer.', $name));
        }
    }
}
