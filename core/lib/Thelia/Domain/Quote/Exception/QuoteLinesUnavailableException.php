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

namespace Thelia\Domain\Quote\Exception;

/**
 * Some lines of the quote no longer have anything to sell: their sale element or their product is
 * gone, or the product cannot be ordered as a simple line. The quote stays readable; the lines
 * that stand in the way are named so that the buyer and the shop know what to ask for again.
 *
 * So are the lines that ask more than the stock can serve: refused before the quote is accepted, it
 * can still be answered with a lower quantity, sent again by the shop, or accepted once restocked.
 */
final class QuoteLinesUnavailableException extends QuoteException
{
    public const string REASON = 'quote_lines_unavailable';

    public const string STOCK_REASON = 'quote_stock_shortage';

    /**
     * @param list<array{reference: string, title: string}> $lines the product reference and the title the line was written with
     */
    public function __construct(
        private readonly array $lines,
        string $message = 'Some lines of this quote are no longer sold, so it cannot be accepted.',
        private readonly string $refusalReason = self::REASON,
    ) {
        parent::__construct($message);
    }

    /**
     * @param list<array{reference: string, title: string}> $lines
     */
    public static function shortOfStock(array $lines): self
    {
        return new self($lines, 'The stock does not cover some lines of this quote, so it cannot be accepted for the moment.', self::STOCK_REASON);
    }

    /**
     * @return list<array{reference: string, title: string}>
     */
    public function lines(): array
    {
        return $this->lines;
    }

    public function reason(): string
    {
        return $this->refusalReason;
    }
}
