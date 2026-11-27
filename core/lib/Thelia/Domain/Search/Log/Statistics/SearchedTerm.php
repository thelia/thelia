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
final readonly class SearchedTerm
{
    public function __construct(
        public string $term,
        public int $langId,
        public int $searches,
        public float $averageResults,
        public int $conversions,
        public float $conversionRate,
        public int $previousSearches,
    ) {
    }
}
