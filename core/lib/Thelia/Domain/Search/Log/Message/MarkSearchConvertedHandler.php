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

namespace Thelia\Domain\Search\Log\Message;

use Propel\Runtime\Propel;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Thelia\Model\Lang;
use Thelia\Model\Map\SearchLogTableMap;

#[AsMessageHandler]
final readonly class MarkSearchConvertedHandler
{
    public function __invoke(MarkSearchConverted $message): void
    {
        $statement = Propel::getWriteConnection(SearchLogTableMap::DATABASE_NAME)->prepare(
            'INSERT INTO `search_log` (`term`, `lang_id`, `result_count`, `search_key`, `converted`, `created_at`)'
            .' VALUES (\'\', :lang_id, 0, :search_key, 1, :created_at)'
            .' ON DUPLICATE KEY UPDATE `converted` = 1',
        );
        $statement->bindValue(':lang_id', Lang::getDefaultLanguage()->getId(), \PDO::PARAM_INT);
        $statement->bindValue(':search_key', $message->searchKey);
        $statement->bindValue(':created_at', (new \DateTimeImmutable())->format('Y-m-d H:i:s'));
        $statement->execute();
    }
}
