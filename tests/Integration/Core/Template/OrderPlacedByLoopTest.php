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

namespace Thelia\Tests\Integration\Core\Template;

use Thelia\Core\Template\Loop\LoopExecutor;
use Thelia\Test\IntegrationTestCase;

/**
 * The sales representative who placed an order on behalf of the customer is what a document,
 * such as the invoice, reads from the order loop: none when the customer placed it, nor when the
 * administrator was deleted since.
 */
final class OrderPlacedByLoopTest extends IntegrationTestCase
{
    public function testTheLoopNamesTheAdministratorWhoPlacedTheOrder(): void
    {
        $factory = $this->createFixtureFactory();
        $customer = $factory->customer($factory->customerTitle());
        $rep = $factory->admin(['firstname' => 'Rita', 'lastname' => 'Rep']);
        $byRep = $factory->order($customer);
        $byRep->setPlacedByAdminId($rep->getId())->save();
        $byDeleted = $factory->order($customer);
        $byDeleted->setPlacedByAdminId(2147000003)->save();
        $byCustomer = $factory->order($customer);

        $rows = array_column($this->rows(['id' => implode(',', [$byRep->getId(), $byDeleted->getId(), $byCustomer->getId()])]), null, 'ID');

        self::assertCount(3, $rows);
        self::assertEquals($rep->getId(), $rows[$byRep->getId()]['PLACED_BY_ADMIN_ID']);
        self::assertSame('Rita Rep', $rows[$byRep->getId()]['PLACED_BY_ADMIN_NAME']);
        self::assertEquals(2147000003, $rows[$byDeleted->getId()]['PLACED_BY_ADMIN_ID']);
        self::assertEmpty($rows[$byDeleted->getId()]['PLACED_BY_ADMIN_NAME'], 'A deleted administrator has no name.');
        self::assertEmpty($rows[$byCustomer->getId()]['PLACED_BY_ADMIN_ID']);
        self::assertEmpty($rows[$byCustomer->getId()]['PLACED_BY_ADMIN_NAME']);
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return list<array<string, mixed>>
     */
    private function rows(array $arguments): array
    {
        $rows = [];
        foreach ($this->getService(LoopExecutor::class)->execute('order', $arguments + ['customer' => '*', 'backend_context' => true]) as $row) {
            $rows[] = $row->getVarVal();
        }

        return $rows;
    }
}
