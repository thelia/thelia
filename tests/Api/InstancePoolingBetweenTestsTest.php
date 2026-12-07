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

namespace Thelia\Tests\Api;

use PHPUnit\Framework\Attributes\Depends;
use Propel\Runtime\Propel;
use Thelia\Test\ApiTestCase;

/**
 * A test of the API starts with Propel's instance pool on, whatever ran before it: the
 * relations of a collection are preloaded through the pool, so a test that left it off
 * would make every later test that counts the statements of a request count one read
 * per row, depending on the order the files run in.
 */
final class InstancePoolingBetweenTestsTest extends ApiTestCase
{
    public function testATestThatLeavesTheInstancePoolOff(): void
    {
        Propel::disableInstancePooling();

        self::assertFalse(Propel::isInstancePoolingEnabled());
    }

    #[Depends('testATestThatLeavesTheInstancePoolOff')]
    public function testTheNextTestStartsWithTheInstancePoolOn(): void
    {
        self::assertTrue(Propel::isInstancePoolingEnabled());
    }
}
