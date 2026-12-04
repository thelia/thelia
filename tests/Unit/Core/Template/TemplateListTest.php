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

namespace Thelia\Tests\Unit\Core\Template;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Thelia\Core\Template\TemplateDefinition;
use Thelia\Core\Template\TheliaTemplateHelper;
use Thelia\Domain\Module\Composer\ComposerHelper;

/**
 * The list of the templates of a type skips a folder whose descriptor is invalid, and only that
 * folder: the templates read after it are still listed.
 */
final class TemplateListTest extends TestCase
{
    private const TYPE = TemplateDefinition::FRONT_OFFICE_SUBDIR;

    private Filesystem $filesystem;

    private string $base;

    /** @var list<string> */
    private array $createdTemplates = [];

    protected function setUp(): void
    {
        $this->filesystem = new Filesystem();
        $this->base = sys_get_temp_dir().DS.uniqid('thelia-template-list-', false).DS;
    }

    protected function tearDown(): void
    {
        foreach ($this->createdTemplates as $templateName) {
            $this->filesystem->remove(THELIA_TEMPLATE_DIR.self::TYPE.DS.$templateName);
        }

        $this->filesystem->remove($this->base);
        $this->createdTemplates = [];
    }

    public function testAnInvalidTemplateLeavesTheOtherTemplatesOfItsTypeInTheList(): void
    {
        // Several invalid folders, so that the directory order cannot read the valid one first.
        $invalid = [];

        for ($index = 0; $index < 10; ++$index) {
            $invalid[] = $this->createTemplate(false);
        }

        $valid = $this->createTemplate(true);

        $names = array_map(
            static fn (TemplateDefinition $template): string => $template->getName(),
            $this->templateHelper()->getList(TemplateDefinition::FRONT_OFFICE, $this->base),
        );

        self::assertSame([$valid], $names);
    }

    /**
     * The parent named by a child is built while the child is: an invalid parent leaves out the
     * child as well, and the themes listed after them stay.
     */
    public function testAChildOfAnInvalidParentLeavesTheOtherTemplatesOfItsTypeInTheList(): void
    {
        for ($index = 0; $index < 10; ++$index) {
            $this->createTemplate(true, $this->createTemplate(false));
        }

        $valid = $this->createTemplate(true);

        $names = array_map(
            static fn (TemplateDefinition $template): string => $template->getName(),
            $this->templateHelper()->getList(TemplateDefinition::FRONT_OFFICE, $this->base),
        );

        self::assertSame([$valid], $names);
    }

    private function templateHelper(): TheliaTemplateHelper
    {
        return new TheliaTemplateHelper(sys_get_temp_dir(), $this->createStub(ComposerHelper::class), 'test');
    }

    /**
     * The folder is listed from the base given to getList(), and its descriptor is read where
     * TemplateDefinition reads it, under THELIA_TEMPLATE_DIR. The descriptor of an invalid template
     * has no languages, which the schema requires.
     */
    private function createTemplate(bool $valid, ?string $parent = null): string
    {
        $templateName = uniqid('thelia-list-test-', false);
        $this->createdTemplates[] = $templateName;

        $this->filesystem->mkdir($this->base.self::TYPE.DS.$templateName);
        $this->filesystem->mkdir(THELIA_TEMPLATE_DIR.self::TYPE.DS.$templateName);

        $this->filesystem->dumpFile(
            THELIA_TEMPLATE_DIR.self::TYPE.DS.$templateName.DS.'template.xml',
            self::descriptor($templateName, $valid, $parent),
        );

        return $templateName;
    }

    private static function descriptor(string $templateName, bool $valid, ?string $parent): string
    {
        $languages = $valid ? '<languages><language>en_US</language></languages>' : '';
        $parentElement = null === $parent ? '' : '<parent>'.$parent.'</parent>';

        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <template xmlns="http://thelia.net/schema/dic/template">
                <descriptive locale="en">
                    <title>{$templateName}</title>
                </descriptive>
                {$parentElement}
                {$languages}
                <version>1.0.0</version>
                <stability>prod</stability>
            </template>
            XML;
    }
}
