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

use Propel\Runtime\Propel;
use Thelia\Domain\Accounting\AccountingChart;
use Thelia\Domain\Accounting\AccountingEntry;
use Thelia\Domain\Accounting\AccountingPiece;
use Thelia\Domain\Accounting\CreditNoteReader;
use Thelia\Domain\Accounting\FrozenOrderAmounts;
use Thelia\Domain\Accounting\PieceAmounts;
use Thelia\Domain\Accounting\SalesJournal;
use Thelia\Domain\DataTransfer\Export\ExportReport;
use Thelia\Domain\Localization\Service\EuropeanUnionCountries;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Country;
use Thelia\Model\CountryQuery;
use Thelia\Model\Map\OrderTableMap;
use Thelia\Model\TaxQuery;

/**
 * The sales of a period by country of taxation and rate, and the sales of a year to the
 * consumers of other member states, for the one-stop shop return and its threshold.
 *
 * Both are read from the pieces of the sales journal, by invoice date: the invoices as they
 * were issued (rounding, discount, currency) and the credit notes of the CreditNote module,
 * which count out. Each amount the journal books at a rate is then spread over the countries
 * of the lines of the order that make it, in proportion of their frozen amounts, so that the
 * countries of a rate add up to the journal to the cent.
 *
 * The country of a line is the one its order kept when it was placed. An order placed before
 * that was kept falls back on its delivery country, the country Thelia taxed it in, and is
 * counted as reconstituted. An exempt sale is declared where it was sent, whatever the regime.
 * A credit note follows the country of its order.
 *
 * The threshold counts, excluding VAT, what was sold to consumers of other member states by
 * where the goods went (the invoice address for a product that is not shipped), whatever
 * country taxed them: a shop under the national regime still has to know when to leave it.
 * A sale exempted for a business of another member state is not a sale to a consumer.
 */
final readonly class OneStopShopLedger
{
    private const int BATCH_SIZE = 200;

    public function __construct(
        private EuropeanUnionCountries $europeanUnion = new EuropeanUnionCountries(),
    ) {
    }

    /**
     * @param ExportReport|null $report                 where what the journal left out is said, a new one when not given
     * @param bool              $withUnnumberedInvoices the paid orders without invoice reference too, which the journal leaves out
     */
    public function read(?\DateTimeInterface $from, ?\DateTimeInterface $to, string $locale, ?ExportReport $report = null, bool $withUnnumberedInvoices = false): OneStopShopReport
    {
        $report ??= new ExportReport();
        $shopCountry = self::shopCountry();
        $chart = AccountingChart::forTaxReturn(self::knownRates($from, $to));
        $totals = [];
        $crossBorderCents = 0;
        $reconstituted = [];
        $batch = [];

        foreach ((new SalesJournal(withUnnumberedInvoices: $withUnnumberedInvoices))->pieces($chart, $from, $to, $report, $locale) as $piece) {
            $batch[] = $piece;

            if (self::BATCH_SIZE === \count($batch)) {
                $this->book($batch, $chart, $shopCountry, $totals, $crossBorderCents, $reconstituted);
                $batch = [];
            }
        }

        $this->book($batch, $chart, $shopCountry, $totals, $crossBorderCents, $reconstituted);

        return new OneStopShopReport(self::sorted($totals), $shopCountry, $crossBorderCents, \count($reconstituted), $report);
    }

    /**
     * The sales of the calendar year to consumers of other member states, against the
     * threshold the shop configured, with those of the year before: a threshold crossed one
     * year holds the next one too.
     */
    public function threshold(int $year, string $locale): OneStopShopThreshold
    {
        $report = $this->ofYear($year, $locale);

        return new OneStopShopThreshold($year, $report->crossBorderCents, OneStopShopThreshold::configuredCents(), $report->reconstitutedCount, $this->ofYear($year - 1, $locale)->crossBorderCents);
    }

    /**
     * The sales the threshold counts for a calendar year. An order paid is a sale whether or
     * not the shop numbers its invoices.
     */
    public function ofYear(int $year, string $locale): OneStopShopReport
    {
        return $this->read(new \DateTimeImmutable($year.'-01-01 00:00:00'), new \DateTimeImmutable($year.'-12-31 23:59:59'), $locale, withUnnumberedInvoices: true);
    }

    /**
     * @param list<AccountingPiece>               $pieces
     * @param array<string, array<string, mixed>> $totals        by country, rate and scope
     * @param array<string, true>                 $reconstituted the pieces whose country is reconstituted
     */
    private function book(array $pieces, AccountingChart $chart, string $shopCountry, array &$totals, int &$crossBorderCents, array &$reconstituted): void
    {
        if ([] === $pieces) {
            return;
        }

        $orderIds = [];
        $creditNoteIds = [];

        foreach ($pieces as $piece) {
            if ($piece->isCreditNote()) {
                $creditNoteIds[] = $piece->sourceId;
            } else {
                $orderIds[] = $piece->sourceId;
            }
        }

        $origins = [] === $creditNoteIds ? [] : (new CreditNoteReader())->origins($creditNoteIds);

        foreach ($origins as $origin) {
            if (null !== $origin['orderId']) {
                $orderIds[] = $origin['orderId'];
            }
        }

        $orders = self::ordersOf(array_values(array_unique($orderIds)));
        $frozen = FrozenOrderAmounts::ofOrders(array_values(array_unique(array_map(
            static fn (AccountingPiece $piece): int => $piece->sourceId,
            array_filter($pieces, static fn (AccountingPiece $piece): bool => !$piece->isCreditNote()),
        ))));

        foreach ($pieces as $piece) {
            if ($piece->isCreditNote()) {
                $origin = $origins[$piece->sourceId] ?? ['orderId' => null, 'country' => null];
                $order = null !== $origin['orderId'] ? $orders[$origin['orderId']] ?? null : null;
                $shares = self::sharesOfCreditNote($piece, $order, $origin['country'] ?? $shopCountry);
            } else {
                $order = $orders[$piece->sourceId] ?? null;
                $shares = null === $order
                    ? self::sharesOfCreditNote($piece, null, $shopCountry)
                    : self::sharesOfInvoice($piece, $order, $frozen[$piece->sourceId] ?? new FrozenOrderAmounts([], []), $chart);
            }

            $pieceKey = $piece->kind.'|'.$piece->sourceId;

            foreach ($shares as ['taxCountry' => $taxCountry, 'destination' => $destination, 'exempted' => $exempted, 'reconstituted' => $isReconstituted, 'role' => $role, 'rate' => $rate, 'cents' => $cents]) {
                $scope = $this->scopeOf($taxCountry, $exempted, $shopCountry);
                $key = $scope->value.'|'.$taxCountry.'|'.$rate;
                $totals[$key] ??= ['country' => $taxCountry, 'rate' => $rate, 'scope' => $scope, 'taxable' => 0, 'tax' => 0, 'invoices' => [], 'creditNotes' => [], 'reconstituted' => []];

                if (AccountingEntry::ROLE_TAX === $role) {
                    $totals[$key]['tax'] += $cents;
                } else {
                    $totals[$key]['taxable'] += $cents;

                    if (!$exempted && $this->isAnotherMemberState($destination, $shopCountry)) {
                        $crossBorderCents += $cents;
                    }
                }

                $totals[$key][$piece->isCreditNote() ? 'creditNotes' : 'invoices'][$pieceKey] = true;

                if ($isReconstituted) {
                    $totals[$key]['reconstituted'][$pieceKey] = true;
                    $reconstituted[$pieceKey] = true;
                }
            }
        }
    }

    /**
     * The amounts the journal booked for an invoice, by rate, spread over the places of the
     * lines and of the postage shares that make each rate.
     *
     * @param array{taxCountry: ?string, delivery: string, invoice: string, exempted: bool} $order
     *
     * @return list<array{taxCountry: string, destination: string, exempted: bool, reconstituted: bool, role: string, rate: string, cents: int}>
     */
    private static function sharesOfInvoice(AccountingPiece $piece, array $order, FrozenOrderAmounts $frozen, AccountingChart $chart): array
    {
        $reconstituted = null === $order['taxCountry'];
        // An exempt sale is declared where the business that bought it accounts for the tax.
        $orderPlace = ($order['exempted'] ? $order['delivery'] : $order['taxCountry'] ?? $order['delivery']).'|'.$order['delivery'];
        $weights = [AccountingEntry::ROLE_PRODUCT => [], AccountingEntry::ROLE_SHIPPING => [], AccountingEntry::ROLE_TAX => []];

        foreach ($frozen->lines as $line) {
            $unitTax = array_sum($line['unitTaxes']);

            // As the journal: a free line weighs nothing.
            if ($line['unitPrice'] <= 0.0 && $unitTax <= 0.0) {
                continue;
            }

            ['rate' => $rate, 'fixedTaxRate' => $fixedTaxRate, 'fixedTax' => $fixedTax] = PieceAmounts::lineFiling($chart, $line['unitPrice'], $line['unitTaxes'], $line['unitTaxRates']);
            $destination = $line['virtual'] ? $order['invoice'] : $order['delivery'];
            $place = match (true) {
                $order['exempted'] => $destination,
                $reconstituted => $order['delivery'],
                default => $line['taxCountry'] ?? $order['taxCountry'],
            }.'|'.$destination;
            $weights[AccountingEntry::ROLE_PRODUCT][$rate][$place] = ($weights[AccountingEntry::ROLE_PRODUCT][$rate][$place] ?? 0.0) + $line['quantity'] * $line['unitPrice'];
            $weights[AccountingEntry::ROLE_PRODUCT][$fixedTaxRate][$place] = ($weights[AccountingEntry::ROLE_PRODUCT][$fixedTaxRate][$place] ?? 0.0) + $line['quantity'] * $fixedTax;
            $weights[AccountingEntry::ROLE_TAX][$rate][$place] = ($weights[AccountingEntry::ROLE_TAX][$rate][$place] ?? 0.0) + $line['quantity'] * ($unitTax - $fixedTax);
        }

        foreach ($frozen->postageShares as $share) {
            $rate = PieceAmounts::postageRateOf($chart, $share['untaxed'], $share['tax'], [$share['rate']]);
            $place = ($order['exempted'] || $reconstituted ? $order['delivery'] : $share['taxCountry'] ?? $order['taxCountry']).'|'.$order['delivery'];
            $weights[AccountingEntry::ROLE_SHIPPING][$rate][$place] = ($weights[AccountingEntry::ROLE_SHIPPING][$rate][$place] ?? 0.0) + $share['untaxed'];
            $weights[AccountingEntry::ROLE_TAX][$rate][$place] = ($weights[AccountingEntry::ROLE_TAX][$rate][$place] ?? 0.0) + $share['tax'];
        }

        $shares = [];

        foreach ($piece->entries as $entry) {
            if (null === $entry->rateKey) {
                continue;
            }

            $cents = $entry->creditCents - $entry->debitCents;
            $byPlace = $weights[$entry->role][$entry->rateKey] ?? [];

            // A tax the frozen lines do not weigh (a discount on untaxed lines) follows the bases of its rate.
            if (AccountingEntry::ROLE_TAX === $entry->role && array_sum($byPlace) <= 0.0) {
                $byPlace = self::merged($weights[AccountingEntry::ROLE_PRODUCT][$entry->rateKey] ?? [], $weights[AccountingEntry::ROLE_SHIPPING][$entry->rateKey] ?? []);
            }

            if (array_sum($byPlace) <= 0.0) {
                $byPlace = [$orderPlace => 1.0];
            }

            $sign = $cents < 0 ? -1 : 1;

            foreach (PieceAmounts::allocate(abs($cents), $byPlace) as $place => $placeCents) {
                [$taxCountry, $destination] = explode('|', (string) $place, 2);
                $shares[] = [
                    'taxCountry' => $taxCountry,
                    'destination' => $destination,
                    'exempted' => $order['exempted'],
                    'reconstituted' => $reconstituted,
                    'role' => $entry->role,
                    'rate' => $entry->rateKey,
                    'cents' => $sign * $placeCents,
                ];
            }
        }

        return $shares;
    }

    /**
     * A credit note gives back where its order was taxed: the lines it gives back are not
     * tied to the lines of the order.
     *
     * @param array{taxCountry: ?string, delivery: string, invoice: string, exempted: bool}|null $order
     *
     * @return list<array{taxCountry: string, destination: string, exempted: bool, reconstituted: bool, role: string, rate: string, cents: int}>
     */
    private static function sharesOfCreditNote(AccountingPiece $piece, ?array $order, string $countryWithoutOrder): array
    {
        $shares = [];

        foreach ($piece->entries as $entry) {
            if (null === $entry->rateKey) {
                continue;
            }

            $shares[] = [
                'taxCountry' => (true === ($order['exempted'] ?? false) ? $order['delivery'] : $order['taxCountry'] ?? $order['delivery'] ?? null) ?? $countryWithoutOrder,
                'destination' => $order['delivery'] ?? $countryWithoutOrder,
                'exempted' => $order['exempted'] ?? false,
                'reconstituted' => null !== $order && null === $order['taxCountry'],
                'role' => $entry->role,
                'rate' => $entry->rateKey,
                'cents' => $entry->creditCents - $entry->debitCents,
            ];
        }

        return $shares;
    }

    private function scopeOf(string $taxCountry, bool $exempted, string $shopCountry): SaleScope
    {
        return match (true) {
            $exempted => SaleScope::INTRA_COMMUNITY_EXEMPT,
            $taxCountry === $shopCountry => SaleScope::DOMESTIC,
            $this->europeanUnion->isMember($taxCountry) => SaleScope::OTHER_MEMBER_STATE,
            default => SaleScope::OUTSIDE_UNION,
        };
    }

    private function isAnotherMemberState(string $country, string $shopCountry): bool
    {
        return '' !== $country
            && $country !== $shopCountry
            && $this->europeanUnion->isMember($shopCountry)
            && $this->europeanUnion->isMember($country);
    }

    /**
     * @param array<string, float> $left
     * @param array<string, float> $right
     *
     * @return array<string, float>
     */
    private static function merged(array $left, array $right): array
    {
        foreach ($right as $place => $weight) {
            $left[$place] = ($left[$place] ?? 0.0) + $weight;
        }

        return $left;
    }

    /**
     * @param array<string, array<string, mixed>> $totals
     *
     * @return list<CountryRateTotal>
     */
    private static function sorted(array $totals): array
    {
        $scopes = array_flip(array_map(static fn (SaleScope $scope): string => $scope->value, SaleScope::cases()));

        uasort($totals, static fn (array $left, array $right): int => [$scopes[$left['scope']->value], $left['country'], (float) $right['rate']] <=> [$scopes[$right['scope']->value], $right['country'], (float) $left['rate']]);

        return array_values(array_map(static fn (array $total): CountryRateTotal => new CountryRateTotal(
            $total['country'],
            $total['rate'],
            $total['scope'],
            $total['taxable'],
            $total['tax'],
            \count($total['invoices']),
            \count($total['creditNotes']),
            \count($total['reconstituted']),
        ), $totals));
    }

    /**
     * Where each order was taxed and sent, read as plain rows in one query.
     *
     * @param list<int> $orderIds
     *
     * @return array<int, array{taxCountry: ?string, delivery: string, invoice: string, exempted: bool}>
     */
    private static function ordersOf(array $orderIds): array
    {
        if ([] === $orderIds) {
            return [];
        }

        $statement = Propel::getConnection(OrderTableMap::DATABASE_NAME)->prepare(\sprintf(
            'SELECT o.id, o.tax_country, dc.isoalpha2 AS delivery_country, ic.isoalpha2 AS invoice_country, ia.vat_exempted
             FROM `order` o
             LEFT JOIN order_address da ON da.id = o.delivery_order_address_id
             LEFT JOIN country dc ON dc.id = da.country_id
             LEFT JOIN order_address ia ON ia.id = o.invoice_order_address_id
             LEFT JOIN country ic ON ic.id = ia.country_id
             WHERE o.id IN (%s)',
            implode(', ', array_fill(0, \count($orderIds), '?')),
        ));
        $statement->execute($orderIds);

        $orders = [];

        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $delivery = (string) ($row['delivery_country'] ?? $row['invoice_country'] ?? '');
            $orders[(int) $row['id']] = [
                'taxCountry' => null !== $row['tax_country'] && '' !== $row['tax_country'] ? (string) $row['tax_country'] : null,
                'delivery' => $delivery,
                'invoice' => (string) ($row['invoice_country'] ?? $delivery),
                'exempted' => 1 === (int) $row['vat_exempted'],
            ];
        }

        return $orders;
    }

    /**
     * The rates an amount is filed under when it fits one: the percentages of the taxes of
     * the shop, and the rates the orders of the period kept, a tax since changed included.
     *
     * @return list<string>
     */
    private static function knownRates(?\DateTimeInterface $from, ?\DateTimeInterface $to): array
    {
        $rates = [];

        foreach (TaxQuery::create()->find() as $tax) {
            try {
                $percent = $tax->getRequirements()['percent'] ?? null;
            } catch (\Throwable) {
                continue;
            }

            if (is_numeric($percent)) {
                $rates[AccountingChart::rateKey((float) $percent)] = true;
            }
        }

        $conditions = ['t.tax_rate IS NOT NULL', 'o.invoice_date IS NOT NULL'];
        $parameters = [];

        if (null !== $from) {
            $conditions[] = 'o.invoice_date >= ?';
            $parameters[] = $from->format('Y-m-d H:i:s');
        }

        if (null !== $to) {
            $conditions[] = 'o.invoice_date <= ?';
            $parameters[] = $to->format('Y-m-d H:i:s');
        }

        $where = implode(' AND ', $conditions);
        $statement = Propel::getConnection(OrderTableMap::DATABASE_NAME)->prepare(
            'SELECT DISTINCT t.tax_rate FROM order_product_tax t INNER JOIN order_product p ON p.id = t.order_product_id INNER JOIN `order` o ON o.id = p.order_id WHERE '.$where
            .' UNION SELECT DISTINCT t.tax_rate FROM order_postage_tax t INNER JOIN `order` o ON o.id = t.order_id WHERE '.$where,
        );
        $statement->execute([...$parameters, ...$parameters]);

        foreach ($statement->fetchAll(\PDO::FETCH_COLUMN) as $rate) {
            $rates[AccountingChart::rateKey((float) $rate)] = true;
        }

        return array_map(strval(...), array_keys($rates));
    }

    /**
     * The ISO 3166-1 alpha-2 code of the country of the shop, the default country when the
     * shop has none.
     */
    public static function shopCountry(): string
    {
        $countryId = ConfigQuery::getStoreCountry();
        $country = null === $countryId ? null : CountryQuery::create()->findPk($countryId);

        return (string) ($country ?? Country::getDefaultCountry())->getIsoalpha2();
    }
}
