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

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Thelia\Messenger\Message\DescribedJob;

#[Exclude]
final readonly class RecordSearch implements DescribedJob
{
    public function __construct(
        public string $term,
        public string $locale,
        public int $resultCount,
        public string $searchKey,
        public int $searchedAt,
    ) {
    }

    public function describe(): string
    {
        return 'Search log entry';
    }
}
