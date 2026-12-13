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

namespace Thelia\Domain\Admin\Service;

use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Exception\PropelException;
use Thelia\Model\AdminLogQuery;

class AdminLogPurger
{
    public const int BATCH_SIZE = 1000;

    /**
     * Deletes the entries in batches, each one its own statement: a single DELETE over
     * a log of a few hundred thousand rows holds its locks until the last row is gone,
     * and every back-office action waiting to write its own entry waits with it.
     *
     * @throws PropelException
     */
    public function purgeAdminLogs(int $days, int $batchSize = self::BATCH_SIZE): int
    {
        $batchSize = max(1, $batchSize);
        // Fixed once, so the batches all delete up to the same moment.
        $threshold = $this->getThresholdDate($days);
        $deleted = 0;

        do {
            $ids = $this->expiredAdminLogs($threshold)
                ->orderById()
                ->limit($batchSize)
                ->select('Id')
                ->find()
                ->getData();

            if ([] === $ids) {
                break;
            }

            $batch = AdminLogQuery::create()->filterById($ids, Criteria::IN)->delete();
            $deleted += $batch;
            // A batch that removes nothing would be read again forever.
        } while ($batch > 0 && \count($ids) === $batchSize);

        return $deleted;
    }

    /**
     * @throws PropelException
     */
    public function countAdminLogs(int $days): int
    {
        return $this->expiredAdminLogs($this->getThresholdDate($days))->count();
    }

    private function expiredAdminLogs(\DateTime $threshold): AdminLogQuery
    {
        return AdminLogQuery::create()
            ->filterByCreatedAt($threshold, Criteria::LESS_THAN);
    }

    private function getThresholdDate(int $days): \DateTime
    {
        return (new \DateTime())->modify(\sprintf('-%d days', $days));
    }
}
