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

namespace Thelia\Tests\Unit\Core\Translation\Layer;

use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Twig\Extension\TranslationExtension;
use Symfony\Bridge\Twig\Translation\TwigExtractor;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Translation\Extractor\ChainExtractor;
use Symfony\Component\Translation\Loader\PhpFileLoader;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Reader\TranslationReader;
use Thelia\Core\Translation\Layer\CatalogueLayer;
use Thelia\Core\Translation\Layer\TranslationEntry;
use Thelia\Core\Translation\Layer\TranslationLayerReader;
use Thelia\Core\Translation\Layer\TranslationSurface;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * A translation screen shows, for each message of a surface, what the package, the nearest
 * theme and the shop's own translations say, and which messages no catalogue translates yet.
 */
final class TranslationLayerReaderTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/thelia-translation-layers-'.uniqid('', true);
        $filesystem = new Filesystem();

        $filesystem->dumpFile($this->root.'/package/templates/page.html.twig', <<<'TWIG'
            {{ 'Search'|trans }} {{ 'Cart'|trans }} {{ 'SIRET: '|trans }}
            {{ 'Only in the template'|trans }} {{ 'Elsewhere'|trans({}, 'email') }}
            {{ '%count% item|%count% items'|trans({'%count%': 2}) }}
            TWIG);
        $filesystem->dumpFile($this->root.'/package/translations/messages.en_US.yaml', <<<'YAML'
            Search: Search
            Cart: Cart
            'SIRET: ': 'SIRET: '
            '%count% item|%count% items': '%count% item|%count% items'
            Unused key: Unused key
            YAML);
        $filesystem->dumpFile($this->root.'/package/translations/messages.fr_FR.yaml', <<<'YAML'
            Search: Rechercher
            'SIRET: ': 'SIRET : '
            '%count% item|%count% items': '%count% article|%count% articles'
            YAML);
        $filesystem->dumpFile($this->root.'/child/translations/messages.fr_FR.yaml', "Search: Chercher\n");
        $filesystem->dumpFile($this->root.'/overlay/messages.fr_FR.yaml', "Search: Trouver\n");
        $filesystem->dumpFile($this->root.'/overlay/email.fr_FR.yaml', "Cart: Ne doit pas sortir\n");
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    public function testEachLayerSaysItsOwnWordingAndTheOverlayHasTheLastWord(): void
    {
        $search = $this->entry('Search', 'fr_FR');

        self::assertSame(['package' => 'Rechercher', 'child' => 'Chercher', 'overlay' => 'Trouver'], $search->layerMessages);
        self::assertSame('Trouver', $search->message());
        self::assertSame('Search', $search->reference);
        self::assertTrue($search->isOverridden());
        self::assertTrue($search->used);
    }

    public function testAMessageNoCatalogueOfTheLocaleDefinesIsMissing(): void
    {
        $cart = $this->entry('Cart', 'fr_FR');

        self::assertTrue($cart->isMissing());
        self::assertSame('Cart', $cart->reference);
        self::assertSame(['package' => null, 'child' => null, 'overlay' => null], $cart->layerMessages);
    }

    public function testAMessageOnlyTheSourcesTranslateIsListedAsMissing(): void
    {
        $entry = $this->entry('Only in the template', 'fr_FR');

        self::assertTrue($entry->used);
        self::assertTrue($entry->isMissing());
        self::assertNull($entry->reference);
    }

    public function testAMessageOnlyTheReferenceCatalogueDefinesIsListedAsUnused(): void
    {
        $entry = $this->entry('Unused key', 'fr_FR');

        self::assertFalse($entry->used);
        self::assertTrue($entry->isMissing());
    }

    public function testTheTrimmedIdOfTheExtractorIsMatchedWithTheCatalogueId(): void
    {
        $ids = array_map(static fn (TranslationEntry $entry): string => $entry->id, $this->read('fr_FR'));

        self::assertContains('SIRET: ', $ids);
        self::assertNotContains('SIRET:', $ids);
        self::assertTrue($this->entry('SIRET: ', 'fr_FR')->used);
    }

    public function testAPluralMessageComesBackAsWritten(): void
    {
        self::assertSame('%count% article|%count% articles', $this->entry('%count% item|%count% items', 'fr_FR')->message());
    }

    public function testOtherDomainsStayOut(): void
    {
        $ids = array_map(static fn (TranslationEntry $entry): string => $entry->id, $this->read('fr_FR'));

        self::assertNotContains('Elsewhere', $ids);
        self::assertSame(['package' => null, 'child' => null, 'overlay' => null], $this->entry('Cart', 'fr_FR')->layerMessages);
    }

    public function testTheSourcesCanTranslateIntoAnotherDomainThanTheCatalogue(): void
    {
        $filesystem = new Filesystem();
        $filesystem->dumpFile($this->root.'/backoffice/translations/backoffice.fr_FR.yaml', "Search: Rechercher dans l'admin\n");

        $surface = new TranslationSurface(
            'backoffice',
            [$this->root.'/package/templates'],
            [new CatalogueLayer('theme', $this->root.'/backoffice/translations')],
            ['messages'],
        );
        $entries = $this->reader()->read($surface, 'fr_FR');
        $byId = array_column(array_map(static fn (TranslationEntry $entry): array => [$entry->id, $entry], $entries), 1, 0);

        self::assertSame("Rechercher dans l'admin", $byId['Search']->message());
        self::assertTrue($byId['Search']->used);
        self::assertTrue($byId['Cart']->used);
        self::assertArrayNotHasKey('Elsewhere', $byId);
    }

    public function testTheMessagesAreSortedById(): void
    {
        $ids = array_map(static fn (TranslationEntry $entry): string => $entry->id, $this->read('fr_FR'));
        $sorted = $ids;
        usort($sorted, strnatcasecmp(...));

        self::assertSame($sorted, $ids);
    }

    /**
     * @return list<TranslationEntry>
     */
    private function read(string $locale): array
    {
        $surface = new TranslationSurface(
            'messages',
            [$this->root.'/package/templates'],
            [
                new CatalogueLayer('package', $this->root.'/package/translations'),
                new CatalogueLayer('child', $this->root.'/child/translations'),
            ],
        );

        return $this->reader()->read($surface, $locale);
    }

    private function entry(string $id, string $locale): TranslationEntry
    {
        foreach ($this->read($locale) as $entry) {
            if ($entry->id === $id) {
                return $entry;
            }
        }

        self::fail(\sprintf('No entry for "%s".', $id));
    }

    private function reader(): TranslationLayerReader
    {
        $twig = new Environment(new ArrayLoader());
        $twig->addExtension(new TranslationExtension());
        $extractor = new ChainExtractor();
        $extractor->addExtractor('twig', new TwigExtractor($twig));

        $reader = new TranslationReader();
        $reader->addLoader('yaml', new YamlFileLoader());
        $reader->addLoader('php', new PhpFileLoader());

        return new TranslationLayerReader($extractor, $reader, $this->root.'/overlay');
    }
}
