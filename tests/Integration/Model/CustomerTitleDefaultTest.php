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

namespace Thelia\Tests\Integration\Model;

use Propel\Runtime\ActiveQuery\Criteria;
use Thelia\Model\CustomerTitleQuery;
use Thelia\Test\IntegrationTestCase;

/**
 * Saving the default title as default again cleared the flag of every title: the
 * reset ran in the database, while the title in memory already held the flag, so
 * setting it again changed nothing and the save wrote nothing.
 */
final class CustomerTitleDefaultTest extends IntegrationTestCase
{
    public function testTogglingTheDefaultTitleOnItselfKeepsItDefault(): void
    {
        $default = CustomerTitleQuery::create()->filterByByDefault(1)->findOne();
        self::assertNotNull($default);

        $default->toggleDefault();

        self::assertSame(1, CustomerTitleQuery::create()->filterByByDefault(1)->count());
        self::assertSame($default->getId(), CustomerTitleQuery::create()->filterByByDefault(1)->findOne()?->getId());
    }

    public function testTogglingAnotherTitleMovesTheFlag(): void
    {
        $previous = CustomerTitleQuery::create()->filterByByDefault(1)->findOne();
        self::assertNotNull($previous);
        $other = CustomerTitleQuery::create()->filterById($previous->getId(), Criteria::NOT_EQUAL)->findOne();
        self::assertNotNull($other);

        $other->toggleDefault();

        self::assertSame(1, CustomerTitleQuery::create()->filterByByDefault(1)->count());
        self::assertSame($other->getId(), CustomerTitleQuery::create()->filterByByDefault(1)->findOne()?->getId());
    }
}
