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

namespace Thelia\Tests\Unit\Core\Translation\Overlay;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Translation\Formatter\MessageFormatter;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;
use Thelia\Core\Translation\Overlay\TranslationOverlayLoader;
use Thelia\Core\Translation\Overlay\TranslationOverlayWriter;

/**
 * The shop's own translations are written to a non-versioned directory and read after every
 * other catalogue, so they replace the wording of the themes without touching their files.
 */
final class TranslationOverlayTest extends TestCase
{
    private string $directory;

    private string $cacheDirectory;

    protected function setUp(): void
    {
        $root = sys_get_temp_dir().'/thelia-translation-overlay-'.uniqid('', true);
        $this->directory = $root.'/overlay';
        $this->cacheDirectory = $root.'/cache';
        mkdir($this->cacheDirectory, 0o777, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove(\dirname($this->directory));
    }

    public function testTheOverlayReplacesTheWordingOfTheThemes(): void
    {
        $this->writer()->write('messages', 'fr_FR', ['Checkout' => 'Passer commande']);

        $translator = $this->translator();

        self::assertSame('Passer commande', $translator->trans('Checkout', [], 'messages', 'fr_FR'));
        self::assertSame('Gratuit', $translator->trans('Free', [], 'messages', 'fr_FR'));
    }

    public function testEveryDomainOfTheLocaleIsReadFromOneResource(): void
    {
        $writer = $this->writer();
        $writer->write('email', 'fr_FR', ['Your order' => 'Votre achat']);
        $writer->write('backoffice', 'fr_FR', ['Company' => 'Raison sociale']);
        $writer->write('email', 'de_DE', ['Your order' => 'Ihr Kauf']);

        $catalogue = (new TranslationOverlayLoader())->load($this->directory, 'fr_FR');

        self::assertSame(['Your order' => 'Votre achat'], $catalogue->all('email'));
        self::assertSame(['Company' => 'Raison sociale'], $catalogue->all('backoffice'));
    }

    public function testAMissingDirectoryGivesAnEmptyCatalogue(): void
    {
        $catalogue = (new TranslationOverlayLoader())->load($this->directory, 'fr_FR');

        self::assertSame([], $catalogue->all());
        self::assertNotSame([], $catalogue->getResources());
    }

    public function testOnlyTheGivenMessagesChange(): void
    {
        $writer = $this->writer();
        $writer->write('messages', 'fr_FR', ['Checkout' => 'Passer commande', 'Free' => 'Offert']);
        $writer->write('messages', 'fr_FR', ['Free' => 'Sans frais']);

        self::assertSame(
            ['Checkout' => 'Passer commande', 'Free' => 'Sans frais'],
            (new TranslationOverlayLoader())->load($this->directory, 'fr_FR')->all('messages'),
        );
    }

    public function testANullMessageRemovesTheOverrideAndTheLastOneTheFile(): void
    {
        $writer = $this->writer();
        $writer->write('messages', 'fr_FR', ['Checkout' => 'Passer commande', 'Free' => 'Offert']);
        $writer->write('messages', 'fr_FR', ['Free' => null]);

        self::assertSame(['Checkout' => 'Passer commande'], (new TranslationOverlayLoader())->load($this->directory, 'fr_FR')->all('messages'));

        $writer->write('messages', 'fr_FR', ['Checkout' => null]);

        self::assertFileDoesNotExist($this->directory.'/messages.fr_FR.yaml');
        self::assertSame('Tunnel de commande', $this->translator()->trans('Checkout', [], 'messages', 'fr_FR'));
    }

    public function testMessageIdsWithDotsAndColonsAreKeptWhole(): void
    {
        $this->writer()->write('messages', 'fr_FR', ['SIRET: ' => 'SIRET : ', 'Thanks.' => 'Merci.']);

        self::assertSame(
            ['SIRET: ' => 'SIRET : ', 'Thanks.' => 'Merci.'],
            (new TranslationOverlayLoader())->load($this->directory, 'fr_FR')->all('messages'),
        );
    }

    public function testWritingDropsTheCompiledCataloguesOfEveryLocale(): void
    {
        touch($this->cacheDirectory.'/catalogue.fr_FR.abc1234.php');
        touch($this->cacheDirectory.'/catalogue.en_US.abc1234.php');
        touch($this->cacheDirectory.'/other.php');

        $this->writer()->write('messages', 'en_US', ['Free' => 'Free of charge']);

        self::assertSame([$this->cacheDirectory.'/other.php'], glob($this->cacheDirectory.'/*'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidTargets(): iterable
    {
        yield 'domain leaving the directory' => ['../messages', 'fr_FR'];
        yield 'domain with a slash' => ['email/messages', 'fr_FR'];
        yield 'empty domain' => ['', 'fr_FR'];
        yield 'locale leaving the directory' => ['messages', '../fr_FR'];
        yield 'locale with a dot' => ['messages', 'fr_FR.yaml'];
    }

    #[DataProvider('invalidTargets')]
    public function testItRefusesADomainOrLocaleThatIsNotOne(string $domain, string $locale): void
    {
        $this->expectException(\InvalidArgumentException::class);

        try {
            $this->writer()->write($domain, $locale, ['Free' => 'Offert']);
        } finally {
            self::assertDirectoryDoesNotExist($this->directory);
        }
    }

    private function writer(): TranslationOverlayWriter
    {
        return new TranslationOverlayWriter($this->directory, $this->cacheDirectory);
    }

    /**
     * A translator wired the way the framework one is: the theme catalogue first, the overlay last.
     */
    private function translator(): Translator
    {
        $translator = new Translator('fr_FR', new MessageFormatter());
        $translator->addLoader('array', new ArrayLoader());
        $translator->addLoader(TranslationOverlayLoader::FORMAT, new TranslationOverlayLoader());
        $translator->addResource('array', ['Checkout' => 'Tunnel de commande', 'Free' => 'Gratuit'], 'fr_FR', 'messages');
        $translator->addResource(TranslationOverlayLoader::FORMAT, $this->directory, 'fr_FR', 'messages');

        return $translator;
    }
}
