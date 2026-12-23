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

namespace Thelia\Tests\Integration\Module;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\Filesystem\Filesystem;
use Thelia\Core\TheliaKernel;
use Thelia\Model\ModuleQuery;
use Thelia\Module\BaseModule;
use Thelia\Module\ModuleManagement;
use Thelia\Test\ActionIntegrationTestCase;
use Thelia\Test\TestToken;

/**
 * module:refresh and the module check of the back office update an active module without
 * going through its activation, the only place that rebuilt the models: a version that adds
 * a table answered "class not found" until var/propel was emptied by hand.
 */
final class ModuleUpdateRebuildsPropelModelsTest extends ActionIntegrationTestCase
{
    protected function tearDown(): void
    {
        (new Filesystem())->remove(THELIA_MODULE_DIR.self::moduleCode());

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{int, string, int}>
     */
    public static function updates(): iterable
    {
        yield 'an active module gets its models' => [BaseModule::IS_ACTIVATED, '1.1.0', 1];
        yield 'an inactive module gets them from its activation' => [BaseModule::IS_NOT_ACTIVATED, '1.1.0', 0];
        yield 'a refresh without a new version asks for nothing' => [BaseModule::IS_ACTIVATED, '1.0.0', 0];
    }

    #[DataProvider('updates')]
    public function testTheModelsAreCheckedWhenAnActiveModuleIsUpdated(int $activation, string $version, int $expectedChecks): void
    {
        $kernel = $this->createMock(TheliaKernel::class);
        $kernel->expects(self::exactly($expectedChecks))->method('rebuildPropelModelsWhenSchemasChanged');

        $container = new Container();
        $container->set('kernel', $kernel);
        $management = new ModuleManagement($container, $this->dispatcher);

        $module = $management->updateModule($this->writeModule('1.0.0'), $container);
        $module->setActivate($activation)->save();

        $management->updateModule($this->writeModule($version), $container);

        self::assertSame($version, ModuleQuery::create()->findOneByCode(self::moduleCode())?->getVersion());
    }

    /**
     * The new version is recorded before the rebuild: nothing would call postUpdate() again.
     */
    public function testAFailedRebuildIsReportedAndTheModuleStillEndsItsUpdate(): void
    {
        $kernel = $this->createStub(TheliaKernel::class);
        $kernel->method('rebuildPropelModelsWhenSchemasChanged')->willThrowException(new \RuntimeException('var/propel is read-only'));

        $container = new Container();
        $container->set('kernel', $kernel);
        $management = new ModuleManagement($container, $this->dispatcher);
        $management->updateModule($this->writeModule('1.0.0'), $container)->setActivate(BaseModule::IS_ACTIVATED)->save();

        $moduleClass = self::moduleCode().'\\'.self::moduleCode();
        $moduleClass::$postUpdates = [];

        try {
            $management->updateModule($this->writeModule('1.1.0'), $container);
            self::fail('The failure of the rebuild reaches the caller.');
        } catch (\RuntimeException $failure) {
            self::assertSame('var/propel is read-only', $failure->getMessage());
        }

        self::assertSame(['1.0.0 to 1.1.0'], $moduleClass::$postUpdates);
    }

    private static function moduleCode(): string
    {
        return 'ModelRebuild'.(TestToken::current() ?? '').'Sample';
    }

    private function writeModule(string $version): \SplFileInfo
    {
        $code = self::moduleCode();
        $directory = THELIA_MODULE_DIR.$code.DS;
        $filesystem = new Filesystem();

        $filesystem->dumpFile($directory.$code.'.php', <<<PHP
            <?php

            namespace {$code};

            class {$code} extends \\Thelia\\Module\\BaseModule
            {
                public static array \$postUpdates = [];

                public function postUpdate(string \$currentVersion, string \$newVersion): void
                {
                    self::\$postUpdates[] = \$currentVersion.' to '.\$newVersion;
                }
            }

            PHP);
        $filesystem->dumpFile($directory.'Config'.DS.'module.xml', <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <module xmlns="http://thelia.net/schema/dic/module"
                    xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
                    xsi:schemaLocation="http://thelia.net/schema/dic/module http://thelia.net/schema/dic/module/module-2_1.xsd">
                <fullnamespace>{$code}\\{$code}</fullnamespace>
                <descriptive locale="en_US">
                    <title>{$code}</title>
                </descriptive>
                <languages>
                    <language>en_US</language>
                </languages>
                <version>{$version}</version>
                <author>
                    <name>Thelia</name>
                    <email>info@thelia.net</email>
                </author>
                <type>classic</type>
                <thelia>2.5.5</thelia>
                <stability>alpha</stability>
            </module>

            XML);

        return new \SplFileInfo($directory.'Config'.DS.'module.xml');
    }
}
