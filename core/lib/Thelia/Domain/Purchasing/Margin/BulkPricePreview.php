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

use Thelia\Domain\Purchasing\Exception\StalePricePreviewException;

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

    /**
     * What the merchant saw: the target, and for each combination its cost and its new price, or
     * that it had no cost. The application compares it with the preview it computes again.
     */
    public function fingerprint(): string
    {
        $parts = [];

        foreach ($this->lines as $line) {
            $parts[] = $line->saleElementsId.':'.$line->cost.':'.$line->newPrice;
        }

        foreach ($this->skipped as $line) {
            $parts[] = $line->saleElementsId.':none';
        }

        sort($parts);

        return hash('sha256', $this->target->mode->value.'|'.$this->target->value.'|'.implode('|', $parts));
    }

    /**
     * @throws StalePricePreviewException when this preview is not the one the merchant saw
     */
    public function assertSameAs(string $fingerprint): void
    {
        if (!hash_equals($this->fingerprint(), $fingerprint)) {
            throw new StalePricePreviewException('The costs have changed since the preview: run it again.');
        }
    }
}
