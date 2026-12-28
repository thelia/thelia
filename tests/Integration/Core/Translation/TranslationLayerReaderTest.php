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

namespace Thelia\Tests\Integration\Core\Translation;

use Symfony\Component\Translation\Extractor\ExtractorInterface;
use Symfony\Component\Translation\Reader\TranslationReaderInterface;
use Thelia\Core\Translation\Layer\CatalogueLayer;
use Thelia\Core\Translation\Layer\TranslationEntry;
use Thelia\Core\Translation\Layer\TranslationLayerReader;
use Thelia\Core\Translation\Layer\TranslationSurface;
use Thelia\Core\Translation\Overlay\TranslationOverlayLoader;
use Thelia\Test\IntegrationTestCase;

/**
 * The layers of the Flexy front theme, read with the extractors and loaders of the application:
 * Flexy ships no Czech catalogue, so every message its templates translate is missing there.
 */
final class TranslationLayerReaderTest extends IntegrationTestCase
{
    protected bool $useTransaction = false;

    public function testTheMessagesOfFlexyAreMissingInALanguageItDoesNotShip(): void
    {
        $entries = $this->flexy('cs_CZ');
        $missing = array_filter($entries, static fn (TranslationEntry $entry): bool => $entry->isMissing() && $entry->used);

        self::assertGreaterThan(100, \count($missing));
        self::assertTrue($this->find($entries, 'New products')->isMissing());
        self::assertSame('New products', $this->find($entries, 'New products')->reference);
    }

    public function testThePluralFormsOfFlexyComeBackAsWritten(): void
    {
        self::assertSame('%count% segundo|%count% segundos', $this->find($this->flexy('es_ES'), '%count% second|%count% seconds')->message());
    }

    public function testEveryMessageFlexyTranslatesInFrenchIsDefined(): void
    {
        $missing = array_filter($this->flexy('fr_FR'), static fn (TranslationEntry $entry): bool => $entry->isMissing() && $entry->used);

        self::assertSame([], array_map(static fn (TranslationEntry $entry): string => $entry->id, array_values($missing)));
    }

    /**
     * @return list<TranslationEntry>
     */
    private function flexy(string $locale): array
    {
        $container = static::getContainer();
        $projectDir = (string) $container->getParameter('kernel.project_dir');
        $flexy = $projectDir.'/templates/frontOffice/flexy';

        /** @var ExtractorInterface $extractor */
        $extractor = $container->get('twig.translation.extractor');
        /** @var TranslationReaderInterface $reader */
        $reader = $container->get('translation.reader');

        // Wired by hand: no service uses the reader yet, so the container drops it.
        $layerReader = new TranslationLayerReader($extractor, $reader, $projectDir.'/'.TranslationOverlayLoader::DIRECTORY);

        return $layerReader->read(
            new TranslationSurface('messages', [$flexy], [new CatalogueLayer('flexy', $flexy.'/translations')]),
            $locale,
        );
    }

    /**
     * @param list<TranslationEntry> $entries
     */
    private function find(array $entries, string $id): TranslationEntry
    {
        foreach ($entries as $entry) {
            if ($entry->id === $id) {
                return $entry;
            }
        }

        self::fail(\sprintf('No entry for "%s".', $id));
    }
}
