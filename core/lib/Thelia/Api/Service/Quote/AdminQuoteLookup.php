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

namespace Thelia\Api\Service\Quote;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Thelia\Domain\Sales\Service\PortfolioResolver;
use Thelia\Model\Quote;
use Thelia\Model\QuoteQuery;

/**
 * The quote the uri of an administration operation names. A quote nobody wrote answers 404: who
 * may ask at all was settled before this runs, by the right on the quotes. The quote of a customer
 * out of the portfolio of a sales representative is one nobody wrote, for them.
 */
final readonly class AdminQuoteLookup
{
    public function __construct(private PortfolioResolver $portfolio)
    {
    }

    /**
     * @param array<string, mixed> $uriVariables
     *
     * @throws NotFoundHttpException
     */
    public function fromUriVariables(array $uriVariables): Quote
    {
        $quoteId = filter_var($uriVariables['id'] ?? null, \FILTER_VALIDATE_INT);

        $quote = false === $quoteId || $quoteId < 1 ? null : QuoteQuery::create()->findPk($quoteId);

        if (null === $quote || !$this->portfolio->reaches((int) $quote->getCustomerId())) {
            throw new NotFoundHttpException('No such quote.');
        }

        return $quote;
    }
}
