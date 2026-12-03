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
use Thelia\Model\LangQuery;
use Thelia\Model\Map\SearchLogTableMap;

#[AsMessageHandler]
final readonly class RecordSearchHandler
{
    public function __invoke(RecordSearch $message): void
    {
        $lang = LangQuery::create()->findOneByLocale($message->locale);

        if (null === $lang || '' === $message->term) {
            return;
        }

        $createdAt = (new \DateTimeImmutable())->setTimestamp($message->searchedAt)->format('Y-m-d H:i:s');
        $statement = Propel::getWriteConnection(SearchLogTableMap::DATABASE_NAME)->prepare(
            'INSERT INTO `search_log` (`term`, `lang_id`, `result_count`, `search_key`, `converted`, `created_at`)'
            .' VALUES (:term, :lang_id, :result_count, :search_key, 0, :created_at)'
            .' ON DUPLICATE KEY UPDATE'
            .' `lang_id` = IF(`term` = \'\', :updated_lang_id, `lang_id`),'
            .' `result_count` = IF(`term` = \'\', :updated_result_count, `result_count`),'
            .' `created_at` = IF(`term` = \'\', :updated_created_at, `created_at`),'
            .' `term` = IF(`term` = \'\', :updated_term, `term`)',
        );
        $statement->bindValue(':term', $message->term);
        $statement->bindValue(':lang_id', $lang->getId(), \PDO::PARAM_INT);
        $statement->bindValue(':result_count', $message->resultCount, \PDO::PARAM_INT);
        $statement->bindValue(':search_key', $message->searchKey);
        $statement->bindValue(':created_at', $createdAt);
        $statement->bindValue(':updated_term', $message->term);
        $statement->bindValue(':updated_lang_id', $lang->getId(), \PDO::PARAM_INT);
        $statement->bindValue(':updated_result_count', $message->resultCount, \PDO::PARAM_INT);
        $statement->bindValue(':updated_created_at', $createdAt);
        $statement->execute();
    }
}
