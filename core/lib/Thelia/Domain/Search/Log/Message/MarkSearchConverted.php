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
final readonly class MarkSearchConverted implements DescribedJob
{
    public function __construct(public string $searchKey)
    {
    }

    public function describe(): string
    {
        return 'Search log conversion';
    }
}
