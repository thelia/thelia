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

use Thelia\Model\AdminLog;
use Thelia\Model\AdminLogQuery;
use Thelia\Test\IntegrationTestCase;

final class AdminLogQueryTest extends IntegrationTestCase
{
    private const string LOGIN = 'admin-log-query-order-test';

    public function testGetEntriesListsTheNewestEntriesFirst(): void
    {
        $oldest = $this->log('-3 days');
        $newest = $this->log('-1 hour');
        $middle = $this->log('-1 day');

        $ids = [];
        foreach (AdminLogQuery::getEntries(self::LOGIN) as $entry) {
            $ids[] = $entry->getId();
        }

        self::assertSame([$newest, $middle, $oldest], $ids);
    }

    public function testEntriesOfTheSameSecondAreListedByDescendingId(): void
    {
        $first = $this->log('-1 hour');
        $second = $this->log('-1 hour');

        $ids = [];
        foreach (AdminLogQuery::getEntries(self::LOGIN) as $entry) {
            $ids[] = $entry->getId();
        }

        self::assertSame([$second, $first], $ids);
    }

    private function log(string $age): int
    {
        $entry = (new AdminLog())
            ->setAdminLogin(self::LOGIN)
            ->setResource('admin.order')
            ->setAction('UPDATE')
            ->setMessage('Order test')
            ->setCreatedAt(new \DateTime($age));
        $entry->save($this->getPropelConnection());

        return $entry->getId();
    }
}
