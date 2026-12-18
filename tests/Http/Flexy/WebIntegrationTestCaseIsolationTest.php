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

namespace Thelia\Tests\Http\Flexy;

use PHPUnit\Framework\Attributes\Depends;
use Thelia\Model\Currency;
use Thelia\Model\CurrencyQuery;
use Thelia\Model\Map\CurrencyTableMap;
use Thelia\Model\Map\OrderStatusTableMap;
use Thelia\Model\OrderStatus;
use Thelia\Test\WebIntegrationTestCase;

/**
 * A web test starts from a clean memory too. The rows the requests of a test kept (the
 * pools of Propel instances, the default currency, the order statuses) were rolled back
 * with it, and they hold each other: kept from test to test, they once grew into a graph
 * of every order the suite placed, which a page turning an address into an array walked
 * until the process ran out of memory.
 */
final class WebIntegrationTestCaseIsolationTest extends WebIntegrationTestCase
{
    private const string GHOST_KEY = '987654321';

    public function testATestThatLeavesRowsInMemory(): void
    {
        $ghost = new Currency();
        $ghost->setId((int) self::GHOST_KEY);
        CurrencyTableMap::addInstanceToPool($ghost, self::GHOST_KEY);

        $status = new OrderStatus();
        $status->setId((int) self::GHOST_KEY);
        OrderStatusTableMap::addInstanceToPool($status, self::GHOST_KEY);

        self::assertInstanceOf(Currency::class, Currency::getDefaultCurrency());
        self::assertNotNull(CurrencyQuery::create()->findPk((int) self::GHOST_KEY), 'The pool answers before the database.');
    }

    #[Depends('testATestThatLeavesRowsInMemory')]
    public function testTheNextTestDoesNotSeeThem(): void
    {
        self::assertNull(CurrencyTableMap::getInstanceFromPool(self::GHOST_KEY), 'A currency of the test before leaked into this one.');
        self::assertNull(OrderStatusTableMap::getInstanceFromPool(self::GHOST_KEY), 'An order status of the test before leaked into this one.');
        self::assertNull((new \ReflectionProperty(Currency::class, 'defaultCurrency'))->getValue(), 'The default currency of the test before leaked into this one.');
    }
}
