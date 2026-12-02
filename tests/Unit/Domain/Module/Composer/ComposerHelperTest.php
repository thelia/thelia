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

namespace Thelia\Tests\Unit\Domain\Module\Composer;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Thelia\Domain\Module\Composer\ComposerHelper;

/**
 * Composer starts with `#!/usr/bin/env php`: run as a command, it takes the first php of the
 * PATH, which on a host with several PHP versions is not the one running Thelia.
 */
final class ComposerHelperTest extends TestCase
{
    private string $directory;
    private string|false $originalPath;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/thelia-composer-helper-'.bin2hex(random_bytes(4));
        mkdir($this->directory.'/bin', 0o777, true);
        $this->originalPath = getenv('PATH');
    }

    protected function tearDown(): void
    {
        false === $this->originalPath ? putenv('PATH') : putenv('PATH='.$this->originalPath);
        (new Filesystem())->remove($this->directory);
    }

    public function testComposerRunsWithThePhpBinaryOfTheCurrentProcess(): void
    {
        // An older php comes first in the PATH, as the default CLI of a shared host does.
        $this->writeScript($this->directory.'/bin/php', "#!/bin/sh\necho 'You are running 8.2.33' >&2\nexit 1\n");
        putenv('PATH='.$this->directory.'/bin:'.$this->originalPath);
        $composer = $this->writeScript($this->directory.'/composer', "#!/usr/bin/env php\n<?php\nexit(0);\n");

        (new ComposerHelper($composer))->dumpAutoload();

        $this->addToAssertionCount(1);
    }

    public function testAFailedDumpThrowsWithTheComposerOutput(): void
    {
        $composer = $this->writeScript($this->directory.'/composer', "#!/usr/bin/env php\n<?php\nfwrite(STDERR, \"Cannot scan vendor\\n\");\nexit(1);\n");

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Cannot scan vendor');

        (new ComposerHelper($composer))->dumpAutoload();
    }

    public function testAThemeBundleDeclaresEveryPsr4NamespaceOfItsComposerJson(): void
    {
        $theme = $this->directory.'/templates/frontOffice/flexy';
        mkdir($theme, 0o777, true);
        file_put_contents($theme.'/composer.json', json_encode(['autoload' => ['psr-4' => [
            'FlexyBundle\\' => 'src/',
            'FlexyBundle\\Components\\' => 'components/',
        ]]], \JSON_UNESCAPED_SLASHES));
        file_put_contents($this->directory.'/composer.json', json_encode(['autoload' => ['psr-4' => ['App\\' => 'src/']]]));

        (new ComposerHelper())->addPsr4NamespaceToComposer('FlexyBundle\\FlexyBundle', $theme, $this->directory.'/');

        self::assertSame([
            'App\\' => 'src/',
            'FlexyBundle\\' => 'templates/frontOffice/flexy/src/',
            'FlexyBundle\\Components\\' => 'templates/frontOffice/flexy/components/',
        ], $this->projectPsr4());
    }

    public function testAThemeBundleWithoutComposerJsonDeclaresItsSrcNamespace(): void
    {
        $theme = $this->directory.'/templates/frontOffice/legacy';
        mkdir($theme, 0o777, true);
        file_put_contents($this->directory.'/composer.json', json_encode(['autoload' => ['psr-4' => []]]));

        (new ComposerHelper())->addPsr4NamespaceToComposer('LegacyBundle\\LegacyBundle', $theme, $this->directory.'/');

        self::assertSame(['LegacyBundle\\' => 'templates/frontOffice/legacy/src/'], $this->projectPsr4());
    }

    public function testAnAlreadyDeclaredNamespaceIsKeptAndTheMissingOnesAreAdded(): void
    {
        $theme = $this->directory.'/templates/frontOffice/flexy';
        mkdir($theme, 0o777, true);
        file_put_contents($theme.'/composer.json', json_encode(['autoload' => ['psr-4' => [
            'FlexyBundle\\' => 'src/',
            'FlexyBundle\\Components\\' => 'components/',
        ]]], \JSON_UNESCAPED_SLASHES));
        file_put_contents($this->directory.'/composer.json', json_encode(['autoload' => ['psr-4' => ['FlexyBundle\\' => 'custom/src/']]], \JSON_UNESCAPED_SLASHES));

        (new ComposerHelper())->addPsr4NamespaceToComposer('FlexyBundle\\FlexyBundle', $theme, $this->directory.'/');

        self::assertSame([
            'FlexyBundle\\' => 'custom/src/',
            'FlexyBundle\\Components\\' => 'templates/frontOffice/flexy/components/',
        ], $this->projectPsr4());
    }

    public function testTheBundleNamespaceIsDeclaredEvenWhenTheThemeComposerJsonLeavesItOut(): void
    {
        $theme = $this->directory.'/templates/frontOffice/mytheme';
        mkdir($theme, 0o777, true);
        file_put_contents($theme.'/composer.json', json_encode(['autoload' => ['psr-4' => [
            'MyThemeBundle\\Components\\' => 'components/',
        ]]], \JSON_UNESCAPED_SLASHES));
        file_put_contents($this->directory.'/composer.json', json_encode(['autoload' => ['psr-4' => []]]));

        (new ComposerHelper())->addPsr4NamespaceToComposer('MyThemeBundle\\MyThemeBundle', $theme, $this->directory.'/');

        self::assertSame([
            'MyThemeBundle\\' => 'templates/frontOffice/mytheme/src/',
            'MyThemeBundle\\Components\\' => 'templates/frontOffice/mytheme/components/',
        ], $this->projectPsr4());
    }

    public function testAMalformedThemeComposerJsonFallsBackToTheSrcNamespace(): void
    {
        $theme = $this->directory.'/templates/frontOffice/broken';
        mkdir($theme, 0o777, true);
        file_put_contents($theme.'/composer.json', '{"autoload": {"psr-4": {"BrokenBundle\\\\": "src/",}}}');
        file_put_contents($this->directory.'/composer.json', json_encode(['autoload' => ['psr-4' => []]]));

        (new ComposerHelper())->addPsr4NamespaceToComposer('BrokenBundle\\BrokenBundle', $theme, $this->directory.'/');

        self::assertSame(['BrokenBundle\\' => 'templates/frontOffice/broken/src/'], $this->projectPsr4());
    }

    /**
     * @return array<string, string|list<string>>
     */
    private function projectPsr4(): array
    {
        return json_decode((string) file_get_contents($this->directory.'/composer.json'), true, 512, \JSON_THROW_ON_ERROR)['autoload']['psr-4'];
    }

    private function writeScript(string $path, string $content): string
    {
        file_put_contents($path, $content);
        chmod($path, 0o755);

        return $path;
    }
}
