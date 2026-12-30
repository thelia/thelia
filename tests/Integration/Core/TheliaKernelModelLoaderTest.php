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

namespace Thelia\Tests\Integration\Core;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Thelia\Core\Propel\PropelInitService;
use Thelia\Core\TheliaKernel;
use Thelia\Test\TestToken;
use Thelia\Tests\Support\Filesystem\TestVarCleaner;

/**
 * Composer's loader remembers the classes it did not find. Compiling the container looks for
 * the models of a module just updated, before the rebuild writes them.
 */
final class TheliaKernelModelLoaderTest extends TestCase
{
    private const string ENVIRONMENT = 'kernel_model_loader_test';

    protected function tearDown(): void
    {
        TestVarCleaner::remove(self::propelDirectory());

        parent::tearDown();
    }

    public function testAModelLookedForBeforeTheRebuildIsFoundAfterIt(): void
    {
        $kernel = new TheliaKernel(self::ENVIRONMENT, false);
        $model = 'KernelModelLoaderTest\\Model\\Base\\BuiltLater';
        self::assertFalse(class_exists($model));

        $propelInitService = $this->createStub(PropelInitService::class);
        $propelInitService->method('rebuildWhenSchemasChanged')->willReturnCallback(static function (): bool {
            (new Filesystem())->dumpFile(
                self::propelDirectory().'/model/KernelModelLoaderTest/Model/Base/BuiltLater.php',
                '<?php namespace KernelModelLoaderTest\\Model\\Base; class BuiltLater {}',
            );

            return true;
        });
        (new \ReflectionProperty(TheliaKernel::class, 'propelInitService'))->setValue($kernel, $propelInitService);

        self::assertTrue($kernel->rebuildPropelModelsWhenSchemasChanged());
        self::assertTrue(class_exists($model));
    }

    private static function propelDirectory(): string
    {
        return THELIA_ROOT.'var/propel/'.self::ENVIRONMENT.TestToken::suffix();
    }
}
