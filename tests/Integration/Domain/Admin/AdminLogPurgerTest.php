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

namespace Thelia\Tests\Integration\Domain\Admin;

use Propel\Runtime\ActiveQuery\Criteria;
use Thelia\Domain\Admin\Service\AdminLogPurger;
use Thelia\Model\AdminLog;
use Thelia\Model\AdminLogQuery;
use Thelia\Test\IntegrationTestCase;

final class AdminLogPurgerTest extends IntegrationTestCase
{
    private const string LOGIN = 'admin-log-purger-test';

    /**
     * The purge goes through the log a batch at a time and stops once the batches run
     * dry: every entry past the age goes, over several batches and a last partial one,
     * and none of the recent ones.
     */
    public function testThePurgeDeletesEveryExpiredEntryOverSeveralBatchesAndKeepsTheRecentOnes(): void
    {
        foreach (['-400 days', '-300 days', '-200 days', '-100 days', '-95 days'] as $age) {
            $this->log($age);
        }
        $this->log('-10 days');
        $this->log('-1 hour');

        $expired = AdminLogQuery::create()->filterByCreatedAt(new \DateTime('-90 days'), Criteria::LESS_THAN)->count();
        $purger = new AdminLogPurger();

        self::assertSame($expired, $purger->countAdminLogs(90));
        self::assertSame($expired, $purger->purgeAdminLogs(90, 2));

        self::assertSame(0, AdminLogQuery::create()->filterByCreatedAt(new \DateTime('-90 days'), Criteria::LESS_THAN)->count());
        self::assertSame(2, AdminLogQuery::create()->filterByAdminLogin(self::LOGIN)->count());
        self::assertSame(0, $purger->purgeAdminLogs(90, 2), 'A second run finds nothing left.');
    }

    private function log(string $age): void
    {
        (new AdminLog())
            ->setAdminLogin(self::LOGIN)
            ->setResource('admin.order')
            ->setAction('UPDATE')
            ->setMessage('Purge test')
            ->setCreatedAt(new \DateTime($age))
            ->save($this->getPropelConnection());
    }
}
