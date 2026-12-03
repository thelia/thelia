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

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Translation\Extractor\ExtractorInterface;
use Symfony\Component\Translation\MessageCatalogue;
use Symfony\Component\Translation\Reader\TranslationReaderInterface;
use Thelia\Core\Translation\Overlay\TranslationOverlayLoader;

/**
 * Lists the messages of a translation surface in one locale, with what each layer says: the
 * catalogues of the surface, the package first, then the shop's own translations.
 *
 * The messages are those the Twig sources translate (`|trans`, `{% trans %}`, `t()`) and those
 * the catalogues define in the reference locale or in the locale read. PHP sources are not
 * extracted: their `trans()` calls mostly go through the Thelia translator (the default
 * implementation of the translator interface, and `Translator::getInstance()`), which the
 * shop's own translations do not reach, so listing them would offer overrides with no effect.
 * A message that PHP code translates with the framework translator is in its catalogue, and
 * listed from there. A message the sources translate but no catalogue defines is listed
 * too, as missing. The messages are read raw: a plural form (`%count% item|%count% items`)
 * comes back as written.
 */
final readonly class TranslationLayerReader
{
    public const string REFERENCE_LOCALE = 'en_US';

    public function __construct(
        #[Autowire(service: 'twig.translation.extractor')]
        private ExtractorInterface $extractor,
        private TranslationReaderInterface $reader,
        #[Autowire('%kernel.project_dir%/'.TranslationOverlayLoader::DIRECTORY)]
        private string $overlayDirectory,
    ) {
    }

    /**
     * @return list<TranslationEntry> sorted by message id
     */
    public function read(TranslationSurface $surface, string $locale): array
    {
        $directories = [];

        foreach ($surface->layers as $layer) {
            $directories[$layer->name] = $layer->directory;
        }

        $directories[TranslationEntry::OVERLAY_LAYER] = $this->overlayDirectory;

        $messages = [];
        $references = [];

        foreach ($directories as $name => $directory) {
            $messages[$name] = $this->messages($directory, $surface->domain, $locale);
            $references[$name] = self::REFERENCE_LOCALE === $locale
                ? $messages[$name]
                : $this->messages($directory, $surface->domain, self::REFERENCE_LOCALE);
        }

        $defined = [];

        foreach ([...array_values($messages), ...array_values($references)] as $layerMessages) {
            foreach (array_keys($layerMessages) as $id) {
                $defined[(string) $id] = true;
            }
        }

        $used = $this->usedIds($surface, $defined);
        $ids = array_keys($defined + $used);
        usort($ids, static fn (int|string $left, int|string $right): int => strnatcasecmp((string) $left, (string) $right));

        $entries = [];

        foreach ($ids as $id) {
            $id = (string) $id;
            $layerMessages = [];
            $reference = null;

            foreach (array_keys($directories) as $name) {
                $layerMessages[$name] = $messages[$name][$id] ?? null;
                $reference = $references[$name][$id] ?? $reference;
            }

            $entries[] = new TranslationEntry($id, $reference, $layerMessages, isset($used[$id]));
        }

        return $entries;
    }

    /**
     * @return array<string, string>
     */
    private function messages(string $directory, string $domain, string $locale): array
    {
        $catalogue = new MessageCatalogue($locale);
        $this->reader->read($directory, $catalogue);

        return $catalogue->all($domain);
    }

    /**
     * The ids the Twig sources of the surface translate, spelled as the catalogues spell them: the
     * Twig extractor trims what it reads, so `'SIRET: '|trans` is extracted as `SIRET:`.
     *
     * @param array<string, true> $defined
     *
     * @return array<string, true>
     */
    private function usedIds(TranslationSurface $surface, array $defined): array
    {
        $catalogue = new MessageCatalogue(self::REFERENCE_LOCALE);

        foreach ($surface->sourceDirectories as $directory) {
            if (is_dir($directory)) {
                $this->extractor->extract($directory, $catalogue);
            }
        }

        $definedByTrimmedId = [];

        foreach (array_keys($defined) as $id) {
            $definedByTrimmedId[trim((string) $id)] ??= (string) $id;
        }

        $used = [];

        foreach ($surface->sourceDomains as $domain) {
            foreach (array_keys($catalogue->all($domain)) as $id) {
                $id = (string) $id;
                $used[isset($defined[$id]) ? $id : ($definedByTrimmedId[trim($id)] ?? $id)] = true;
            }
        }

        return $used;
    }
}
