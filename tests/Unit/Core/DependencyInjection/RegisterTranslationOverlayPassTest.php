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

namespace Thelia\Tests\Unit\Core\DependencyInjection;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Resource\FileExistenceResource;
use Symfony\Component\Config\Resource\GlobResource;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\Filesystem\Filesystem;
use Thelia\Core\Bundle\TheliaBundle;
use Thelia\Core\DependencyInjection\Compiler\RegisterTemplateTranslationsPass;
use Thelia\Core\DependencyInjection\Compiler\RegisterTranslationOverlayPass;
use Thelia\Core\Translation\Overlay\TranslationOverlayLoader;

final class RegisterTranslationOverlayPassTest extends TestCase
{
    private string $projectDir;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir().'/thelia-translation-overlay-pass-'.uniqid('', true);
        mkdir($this->projectDir, 0o777, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->projectDir);
    }

    public function testTheOverlayIsRegisteredForEveryLocaleTheTranslatorKnows(): void
    {
        $overlayDir = $this->projectDir.'/'.TranslationOverlayLoader::DIRECTORY;
        mkdir($overlayDir, 0o777, true);
        touch($overlayDir.'/email.es_MX.yaml');

        $container = $this->container(['fr_FR' => ['/theme/messages.fr_FR.yaml'], 'en_US' => ['/theme/messages.en_US.yaml']]);
        $container->setParameter('kernel.enabled_locales', ['de_DE']);

        (new RegisterTranslationOverlayPass())->process($container);

        $calls = $container->getDefinition('translator.default')->getMethodCalls();
        self::assertSame(
            [
                ['addResource', [TranslationOverlayLoader::FORMAT, $overlayDir, 'de_DE', 'messages']],
                ['addResource', [TranslationOverlayLoader::FORMAT, $overlayDir, 'en_US', 'messages']],
                ['addResource', [TranslationOverlayLoader::FORMAT, $overlayDir, 'es_MX', 'messages']],
                ['addResource', [TranslationOverlayLoader::FORMAT, $overlayDir, 'fr_FR', 'messages']],
            ],
            $calls,
        );
    }

    public function testWithoutTheFrameworkTranslatorNothingIsRegistered(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', $this->projectDir);

        (new RegisterTranslationOverlayPass())->process($container);

        self::assertSame([], $container->getResources());
    }

    public function testCreatingTheOverlayDirectoryMakesTheContainerStale(): void
    {
        $container = $this->container(['fr_FR' => []]);

        (new RegisterTranslationOverlayPass())->process($container);

        $resources = array_filter($container->getResources(), static fn ($resource): bool => $resource instanceof FileExistenceResource);
        self::assertCount(1, $resources);
        $resource = array_values($resources)[0];
        self::assertTrue($resource->isFresh(time()));

        mkdir($this->projectDir.'/'.TranslationOverlayLoader::DIRECTORY, 0o777, true);

        self::assertFalse($resource->isFresh(time()));
    }

    public function testAFileForANewLocaleMakesTheContainerStale(): void
    {
        $overlayDir = $this->projectDir.'/'.TranslationOverlayLoader::DIRECTORY;
        mkdir($overlayDir, 0o777, true);
        $container = $this->container(['fr_FR' => []]);

        (new RegisterTranslationOverlayPass())->process($container);

        $globs = array_values(array_filter($container->getResources(), static fn ($resource): bool => $resource instanceof GlobResource));
        self::assertCount(1, $globs);
        self::assertTrue($globs[0]->isFresh(time()));

        touch($overlayDir.'/messages.it_IT.yaml');

        self::assertFalse($globs[0]->isFresh(time()));
    }

    public function testThePassRunsAfterTheOtherTranslationPasses(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'prod');
        (new TheliaBundle())->build($container);

        $passes = $container->getCompilerPassConfig()->getBeforeOptimizationPasses();
        $positions = [];

        foreach ($passes as $position => $pass) {
            $positions[$pass::class] = $position;
        }

        self::assertArrayHasKey(RegisterTranslationOverlayPass::class, $positions);
        self::assertGreaterThan($positions[RegisterTemplateTranslationsPass::class], $positions[RegisterTranslationOverlayPass::class]);
        self::assertSame(RegisterTranslationOverlayPass::class, $passes[array_key_last($passes)]::class);
    }

    /**
     * @param array<string, list<string>> $resourceFiles
     */
    private function container(array $resourceFiles): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', $this->projectDir);
        $container->setDefinition('translator.default', new Definition(\stdClass::class, [null, null, 'en_US', [], ['resource_files' => $resourceFiles]]));

        return $container;
    }
}
