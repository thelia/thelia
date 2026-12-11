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

namespace Thelia\Domain\Purchasing\Margin;

/**
 * What a bulk pricing would do, written nowhere: the combinations it would reprice and the
 * ones it leaves alone because no cost is known for them (never priced from a cost of zero).
 */
final readonly class BulkPricePreview
{
    /**
     * @param list<BulkPricePreviewLine> $lines
     * @param list<BulkPriceSkippedLine> $skipped
     */
    public function __construct(
        public PriceTarget $target,
        public array $lines,
        public array $skipped,
    ) {
    }

    /**
     * @return list<BulkPricePreviewLine> the lines whose price would really change
     */
    public function changes(): array
    {
        return array_values(array_filter($this->lines, static fn (BulkPricePreviewLine $line): bool => $line->changes()));
    }
}
