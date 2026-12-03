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

namespace Thelia\Tests\Unit\Core;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Thelia\Core\Template\TemplateDefinition;
use Thelia\Core\Template\TemplateHelperInterface;
use Thelia\Core\TheliaKernel;
use Thelia\Model\Module;

/**
 * A module whose back-office templates are only default-twig ones still translates them in `<module>.bo.default`,
 * with its catalogue in I18n/backOffice/default/: the kernel registers that domain whatever template folders
 * the module ships.
 */
final class TheliaKernelModuleTranslationTest extends TestCase
{
    private string $moduleDir;

    protected function setUp(): void
    {
        $this->moduleDir = sys_get_temp_dir().'/thelia-module-translation-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->moduleDir);
    }

    public function testTheDefaultBackOfficeDomainIsRegisteredForAModuleWithDefaultTwigTemplatesOnly(): void
    {
        $this->createModuleFolders([
            'templates/backOffice/default-twig',
            'I18n/backOffice/default',
        ]);

        $translationDirs = $this->translationDirectories(['default-twig']);

        self::assertSame(
            $this->moduleDir.'/I18n/backOffice/default',
            $translationDirs['translationprobe.bo.default'] ?? null,
        );
    }

    public function testTheDefaultBackOfficeDomainIsLeftOutWhenTheModuleHasNoSuchCatalogue(): void
    {
        $this->createModuleFolders([
            'templates/backOffice/default-twig',
        ]);

        self::assertArrayNotHasKey('translationprobe.bo.default', $this->translationDirectories(['default-twig']));
    }

    public function testTheDomainOfEachShippedBackOfficeTemplateIsStillRegistered(): void
    {
        $this->createModuleFolders([
            'templates/backOffice/default-twig',
            'I18n/backOffice/default',
        ]);

        $translationDirs = $this->translationDirectories(['default-twig']);

        self::assertSame(
            $this->moduleDir.'/I18n/backOffice/default-twig',
            $translationDirs['translationprobe.bo.default-twig'] ?? null,
        );
    }

    /**
     * @param list<string> $folders
     */
    private function createModuleFolders(array $folders): void
    {
        foreach ($folders as $folder) {
            (new Filesystem())->mkdir($this->moduleDir.'/'.$folder);
        }
    }

    /**
     * @param list<string> $backOfficeTemplates
     *
     * @return array<string, string>
     */
    private function translationDirectories(array $backOfficeTemplates): array
    {
        $module = new class($this->moduleDir) extends Module {
            public function __construct(private readonly string $directory)
            {
                parent::__construct();
                $this->setCode('TranslationProbe');
            }

            public function getAbsoluteI18nPath(): string
            {
                return $this->directory.'/I18n';
            }

            public function getAbsoluteAdminIncludesI18nPath(): string
            {
                return $this->directory.'/I18n/AdminIncludes';
            }

            public function getAbsoluteTemplateBasePath(): string
            {
                return $this->directory.'/templates';
            }
        };

        $templateHelper = $this->createStub(TemplateHelperInterface::class);
        $templateHelper->method('getList')->willReturnCallback(
            static fn (int $type): array => TemplateDefinition::BACK_OFFICE === $type
                ? array_map(
                    static fn (string $name): TemplateDefinition => new TemplateDefinition($name, TemplateDefinition::BACK_OFFICE),
                    $backOfficeTemplates,
                )
                : [],
        );

        $kernel = (new \ReflectionClass(TheliaKernel::class))->newInstanceWithoutConstructor();
        $translationDirs = [];
        $arguments = [$module, &$translationDirs, $templateHelper];

        (new \ReflectionMethod(TheliaKernel::class, 'loadModuleTranslationDirectories'))->invokeArgs($kernel, $arguments);

        return $translationDirs;
    }
}
