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

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Core\Translation\Overlay\TranslationOverlayLoader;
use Thelia\Core\Translation\Overlay\TranslationOverlayWriter;
use Thelia\Test\IntegrationTestCase;

/**
 * A wording the shop writes to the overlay replaces the one of the theme on the next request,
 * with a kernel that is not in debug mode (the test environment runs with APP_DEBUG=0), so
 * nobody has to clear the cache.
 */
final class TranslationOverlayTest extends IntegrationTestCase
{
    protected bool $useTransaction = false;

    /** @var list<array{string, string, string}> */
    private array $written = [];

    private bool $directoryExisted = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directoryExisted = is_dir($this->directory());
    }

    protected function tearDown(): void
    {
        foreach ($this->written as [$domain, $locale, $id]) {
            $this->writer()->write($domain, $locale, [$id => null]);
        }

        if (!$this->directoryExisted) {
            (new Filesystem())->remove($this->directory());
        }

        parent::tearDown();
    }

    public function testTheOverlayReplacesTheWordingOfTheFrontTheme(): void
    {
        self::assertSame('Langue', $this->translator()->trans('Language', [], 'messages', 'fr_FR'));

        $this->write('messages', 'fr_FR', 'Language', 'Choix de la langue');

        self::assertSame('Choix de la langue', $this->nextRequestTranslator()->trans('Language', [], 'messages', 'fr_FR'));
    }

    public function testTheOverlayComesAfterTheCataloguesOfTheEmailTemplates(): void
    {
        $this->write('email', 'fr_FR', 'All rights reserved.', 'Reproduction interdite');

        self::assertSame('Reproduction interdite', $this->nextRequestTranslator()->trans('All rights reserved.', [], 'email', 'fr_FR'));
    }

    public function testRemovingTheOverrideBringsTheThemeWordingBack(): void
    {
        $this->write('messages', 'fr_FR', 'Language', 'Choix de la langue');
        $this->nextRequestTranslator();

        $this->writer()->write('messages', 'fr_FR', ['Language' => null]);

        self::assertSame('Langue', $this->nextRequestTranslator()->trans('Language', [], 'messages', 'fr_FR'));
    }

    private function write(string $domain, string $locale, string $id, string $message): void
    {
        $this->written[] = [$domain, $locale, $id];
        $this->writer()->write($domain, $locale, [$id => $message]);
    }

    private function writer(): TranslationOverlayWriter
    {
        $container = static::getContainer();

        // Wired by hand: no service uses the writer yet, so the container drops it.
        return new TranslationOverlayWriter($this->directory(), $container->getParameter('kernel.cache_dir').'/translations');
    }

    private function directory(): string
    {
        return static::getContainer()->getParameter('kernel.project_dir').'/'.TranslationOverlayLoader::DIRECTORY;
    }

    private function translator(): TranslatorInterface
    {
        /** @var TranslatorInterface $translator */
        $translator = static::getContainer()->get('translator');

        return $translator;
    }

    /**
     * The translator keeps the catalogues it has loaded for the length of a request: a new
     * kernel stands for the next request.
     */
    private function nextRequestTranslator(): TranslatorInterface
    {
        self::ensureKernelShutdown();
        self::bootKernel();

        return $this->translator();
    }
}
