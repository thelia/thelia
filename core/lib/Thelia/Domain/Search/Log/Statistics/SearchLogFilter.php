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

namespace Thelia\Domain\Search\Log\Statistics;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class SearchLogFilter
{
    public function __construct(
        public \DateTimeImmutable $from,
        public \DateTimeImmutable $to,
        public ?int $langId = null,
        public ?string $term = null,
    ) {
        if ($to <= $from) {
            throw new \InvalidArgumentException('The end of a search log period must come after its start.');
        }
    }

    public function previousPeriodStart(): \DateTimeImmutable
    {
        return $this->from->modify(\sprintf('-%d seconds', $this->to->getTimestamp() - $this->from->getTimestamp()));
    }
}
