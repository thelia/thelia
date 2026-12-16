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

namespace Thelia\Tests\Unit\Support;

use PHPUnit\Framework\TestCase;

/**
 * Concurrency tests start PHP processes of their own, which boot a kernel from tests/bootstrap.php.
 * They inherit the process environment only, and phpunit.xml sets APP_ENV in $_SERVER: a suite
 * started without APP_ENV exported (vendor/bin/infection called directly, as the nightly mutation
 * run does) gave its children the dev environment. They then missed .env.test.local, took the shop
 * for not installed, and ran without the event dispatcher on their connection nor the SQL mode.
 */
final class ChildProcessEnvironmentTest extends TestCase
{
    public function testAProcessStartedByATestRunsInTheTestEnvironment(): void
    {
        $output = shell_exec(escapeshellarg(\PHP_BINARY).' -r '.escapeshellarg('echo getenv("APP_ENV");'));

        self::assertSame('test', $output);
    }
}
