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

namespace Thelia\Tests\Support\Database;

use PHPUnit\Framework\Attributes\After;
use Propel\Runtime\Propel;

/**
 * Runs a test on a session that keeps ONLY_FULL_GROUP_BY, which the kernel only removes
 * when the server lets it.
 */
trait KeepsOnlyFullGroupBy
{
    private ?string $originalSqlMode = null;

    private function keepOnlyFullGroupBy(): void
    {
        $connection = Propel::getConnection('TheliaMain');
        $this->originalSqlMode = (string) $connection->query('SELECT @@SESSION.sql_mode')->fetchColumn();
        $connection->exec("SET SESSION sql_mode = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'");
    }

    #[After]
    protected function restoreSqlMode(): void
    {
        if (null !== $this->originalSqlMode) {
            Propel::getConnection('TheliaMain')->exec(\sprintf("SET SESSION sql_mode = '%s'", addslashes($this->originalSqlMode)));
        }
    }
}
