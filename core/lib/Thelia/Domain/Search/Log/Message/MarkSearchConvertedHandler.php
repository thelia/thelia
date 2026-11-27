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
use Thelia\Model\SearchLogQuery;

#[AsMessageHandler]
final readonly class MarkSearchConvertedHandler
{
    public function __invoke(MarkSearchConverted $message): void
    {
        SearchLogQuery::create()
            ->filterBySearchKey($message->searchKey)
            ->filterByConverted(0)
            ->update(['Converted' => 1]);
    }
}
