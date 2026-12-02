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

namespace Thelia\Tests\Unit\Domain\Module;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Thelia\Domain\Module\ComposerManagedModule;

final class ComposerManagedModuleTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/composer-managed-module-'.bin2hex(random_bytes(6));
        mkdir($this->root.'/vendor/thelia/modules/Referral', 0o777, true);
        mkdir($this->root.'/local/modules/Custom', 0o777, true);
        mkdir($this->root.'/vendor-backup/Referral', 0o777, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    #[Test]
    public function aModuleUnderTheVendorDirectoryIsManagedByComposer(): void
    {
        file_put_contents($this->root.'/vendor/thelia/modules/Referral/composer.json', '{"name": "thelia/referral-module"}');
        $modules = new ComposerManagedModule($this->root.'/vendor/');

        self::assertTrue($modules->isManaged($this->root.'/vendor/thelia/modules/Referral/'));
        self::assertSame('thelia/referral-module', $modules->packageName($this->root.'/vendor/thelia/modules/Referral/'));
    }

    #[Test]
    public function aLocalModuleIsNotManagedByComposer(): void
    {
        file_put_contents($this->root.'/local/modules/Custom/composer.json', '{"name": "acme/custom"}');
        $modules = new ComposerManagedModule($this->root.'/vendor/');

        self::assertFalse($modules->isManaged($this->root.'/local/modules/Custom/'));
        self::assertNull($modules->packageName($this->root.'/local/modules/Custom/'));
    }

    #[Test]
    public function aDirectoryThatOnlySharesThePrefixOfTheVendorDirectoryIsNotManaged(): void
    {
        $modules = new ComposerManagedModule($this->root.'/vendor');

        self::assertFalse($modules->isManaged($this->root.'/vendor-backup/Referral'));
    }

    #[Test]
    public function aManagedModuleWithoutAReadablePackageNameHasNoName(): void
    {
        file_put_contents($this->root.'/vendor/thelia/modules/Referral/composer.json', '{not json');
        $modules = new ComposerManagedModule($this->root.'/vendor/');

        self::assertTrue($modules->isManaged($this->root.'/vendor/thelia/modules/Referral'));
        self::assertNull($modules->packageName($this->root.'/vendor/thelia/modules/Referral'));
    }

    #[Test]
    public function aMissingDirectoryIsNotManaged(): void
    {
        $modules = new ComposerManagedModule($this->root.'/vendor/');

        self::assertFalse($modules->isManaged($this->root.'/vendor/thelia/modules/Gone'));
    }
}
