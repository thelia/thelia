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

namespace Thelia\Tests\Unit\Install;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Thelia\Install\SecretFilePermissions;

final class SecretFilePermissionsTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/thelia-secret-file-'.bin2hex(random_bytes(6));
        (new Filesystem())->mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testAFileReadableByEveryAccountIsLeftToItsOwner(): void
    {
        $path = $this->directory.'/.env.local';
        file_put_contents($path, "DATABASE_PASSWORD=secret\n");
        chmod($path, 0o644);

        self::assertTrue(SecretFilePermissions::restrict($path));

        clearstatcache(true, $path);
        self::assertSame('0600', \sprintf('%04o', fileperms($path) & 0o777));
        self::assertSame("DATABASE_PASSWORD=secret\n", file_get_contents($path), 'Restricting a file does not change it.');
    }

    public function testAMissingFileIsNotAnError(): void
    {
        self::assertTrue(SecretFilePermissions::restrict($this->directory.'/private.pem'));
        self::assertFileDoesNotExist($this->directory.'/private.pem');
    }
}
