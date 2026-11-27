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

use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Thelia\Model\LangQuery;
use Thelia\Model\SearchLog;
use Thelia\Model\SearchLogQuery;

#[AsMessageHandler]
final readonly class RecordSearchHandler
{
    public function __invoke(RecordSearch $message): void
    {
        $lang = LangQuery::create()->findOneByLocale($message->locale);

        if (null === $lang || SearchLogQuery::create()->filterBySearchKey($message->searchKey)->exists()) {
            return;
        }

        (new SearchLog())
            ->setTerm($message->term)
            ->setLangId($lang->getId())
            ->setResultCount($message->resultCount)
            ->setSearchKey($message->searchKey)
            ->setConverted(0)
            ->setCreatedAt((new \DateTimeImmutable())->setTimestamp($message->searchedAt))
            ->save();
    }
}
