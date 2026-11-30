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

namespace Thelia\Domain\Search\Log;

use Propel\Runtime\Propel;
use Thelia\Model\Map\SearchLogTableMap;
use Thelia\Model\SearchLogQuery;

final readonly class SearchLogPurger
{
    public const int DEFAULT_BATCH_SIZE = 1000;

    public function purge(int $retentionDays, bool $dryRun, int $batchSize = self::DEFAULT_BATCH_SIZE): int
    {
        $before = new \DateTimeImmutable(\sprintf('-%d days', max(1, $retentionDays)));

        if ($dryRun) {
            return SearchLogQuery::create()->filterByCreatedAt($before, SearchLogQuery::LESS_THAN)->count();
        }

        $batchSize = max(1, $batchSize);
        $deleted = 0;

        do {
            $removed = $this->purgeBatch($before, $batchSize);
            $deleted += $removed;
        } while ($removed === $batchSize);

        return $deleted;
    }

    public function purgeBatch(\DateTimeImmutable $before, int $batchSize): int
    {
        $statement = Propel::getWriteConnection(SearchLogTableMap::DATABASE_NAME)
            ->prepare('DELETE FROM `search_log` WHERE `created_at` < :before ORDER BY `created_at`, `id` LIMIT :batchSize');
        $statement->bindValue(':before', $before->format('Y-m-d H:i:s'));
        $statement->bindValue(':batchSize', max(1, $batchSize), \PDO::PARAM_INT);
        $statement->execute();

        return $statement->rowCount();
    }
}
