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
 * What a translation screen edits: one domain, the directories whose sources translate into it,
 * and the catalogue layers that define it, the package first and the nearest theme last. The
 * shop's own translations (the overlay) always come after these layers.
 *
 * The domain the sources translate into can differ from the catalogue domain: the back office
 * templates translate without a domain (`messages`) and the back office catalogue is the
 * `backoffice` domain, which the back office reads first on /admin.
 */
final readonly class TranslationSurface
{
    /** @var list<string> */
    public array $sourceDomains;

    /**
     * @param list<string>         $sourceDirectories the directories to extract the translated messages from
     * @param list<CatalogueLayer> $layers            the package first, the nearest theme last
     * @param list<string>         $sourceDomains     the domains the sources translate into; the catalogue domain when empty
     */
    public function __construct(
        public string $domain,
        public array $sourceDirectories,
        public array $layers,
        array $sourceDomains = [],
    ) {
        if ([] === $layers) {
            throw new \InvalidArgumentException('A translation surface reads at least one catalogue layer.');
        }

        $names = array_map(static fn (CatalogueLayer $layer): string => $layer->name, $layers);

        if (\count($names) !== \count(array_unique($names))) {
            throw new \InvalidArgumentException('Two catalogue layers of a surface share a name.');
        }

        $this->sourceDomains = [] === $sourceDomains ? [$domain] : $sourceDomains;
    }
}
