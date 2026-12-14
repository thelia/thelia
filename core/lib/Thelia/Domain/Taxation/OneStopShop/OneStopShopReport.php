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

use Thelia\Domain\DataTransfer\Export\ExportReport;

/**
 * The sales of a period by country of taxation and rate, read from the sales journal: the
 * same invoices and credit notes, the same amounts to the cent.
 */
final readonly class OneStopShopReport
{
    /**
     * @param list<CountryRateTotal> $totals             the domestic sales first, then the other member states, the exempt sales and the rest of the world; by country, then the highest rate first
     * @param string                 $shopCountry        the ISO 3166-1 alpha-2 code of the country of the shop
     * @param int                    $crossBorderCents   the amount excluding VAT of the sales to consumers of other member states, by their destination whatever country taxed them
     * @param int                    $reconstitutedCount how many pieces were placed before the country of taxation was kept on the order
     */
    public function __construct(
        public array $totals,
        public string $shopCountry,
        public int $crossBorderCents,
        public int $reconstitutedCount,
        public ExportReport $report,
    ) {
    }

    public function taxableCents(): int
    {
        return array_sum(array_map(static fn (CountryRateTotal $total): int => $total->taxableCents, $this->totals));
    }

    public function taxCents(): int
    {
        return array_sum(array_map(static fn (CountryRateTotal $total): int => $total->taxCents, $this->totals));
    }

    /**
     * @return list<CountryRateTotal>
     */
    public function ofScope(SaleScope $scope): array
    {
        return array_values(array_filter($this->totals, static fn (CountryRateTotal $total): bool => $scope === $total->scope));
    }
}
