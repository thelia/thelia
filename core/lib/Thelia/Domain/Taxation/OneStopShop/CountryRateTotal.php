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

namespace Thelia\Domain\Taxation\OneStopShop;

/**
 * The invoices and credit notes of a period taxed in one country at one rate, in whole cents
 * of the shop currency: what an invoice collected counts in, what a credit note gave back
 * counts out.
 */
final readonly class CountryRateTotal
{
    /**
     * @param string $country       the ISO 3166-1 alpha-2 code of the country whose rules taxed the sales
     * @param string $rate          the rate in percent, to the hundredth
     * @param int    $reconstituted how many of the pieces were placed before the country of taxation was kept on the order: their country is the delivery country
     */
    public function __construct(
        public string $country,
        public string $rate,
        public SaleScope $scope,
        public int $taxableCents,
        public int $taxCents,
        public int $invoices,
        public int $creditNotes,
        public int $reconstituted,
    ) {
    }
}
