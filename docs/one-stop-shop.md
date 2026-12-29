# VAT regime and one-stop shop

A shop established in the European Union that sells to consumers of other member
states taxes them in one of two ways. Below the yearly threshold of distance sales
(10,000 EUR for the whole Union), it charges the VAT of its own country: the
national regime. Above it, or by choice, it charges the VAT of the country of the
consumer and declares it through the one-stop shop (OSS). The shop says which
regime it is under, Thelia taxes accordingly and freezes on each order line the
rate and the country that taxed it, and the back office follows the threshold and
gives the VAT of a period by country for the return.

This document is the map for developers who work on the feature. The behavior
itself is specified by the test suites named below.

## Settings

| Setting | Default | Meaning |
|---|---|---|
| `vat_regime` | `per_country_rules` | `per_country_rules`, `national` or `one_stop_shop` (`Thelia\Domain\Taxation\Enum\VatRegime`) |
| `oss_threshold` | `10000` | yearly threshold of the sales to consumers of other member states, excluding VAT, in the shop currency |

`per_country_rules` is the behavior of the earlier versions: every line is taxed
by the rules of its delivery country, whatever the shop declares. It is the
default of a new install and of an update, so nothing changes until the merchant
picks a regime. An unknown value reads as `per_country_rules`.

The back office refuses `national` and `one_stop_shop` for a shop whose country
(`store_country`) is not a member state.

## Where a line is taxed

`TaxationCountryResolver` (`Thelia\Domain\Taxation\Service`) gives the place of
taxation of a line, a `TaxationPlace` (country, state):

- a line that is shipped is located at its delivery address, a line that is not
  (`product.virtual`: a download, a service) at the invoice address; under
  `per_country_rules` every line keeps the delivery address;
- under `national`, a sale from a member state to a consumer of another member
  state is taxed in the country of the shop;
- every other sale keeps its destination: a sale in the country of the shop, a
  sale out of the Union, every sale of the `one_stop_shop` regime.

The tax rules then give the rate of that country: under the one-stop shop, a
member state that the tax rule of a product has no row for gets no tax at all.
The back office lists such rules on the one-stop shop screen.

`Calculator` reads the place when it prices the catalog, the cart and the
postage; `OrderFacade` and `OrderEditor` when they write an order, and
`OrderApprovalSubmitter` when it freezes an approval request. A cart that mixes
shipped and non-shipped lines taxes each line at its own place, and its discount
is untaxed at the rates of those places, in proportion of what each line weighs (`Calculator::computeCartTaxFactor()`).

An exempt sale to a business with a verified VAT number keeps its own rule
(`VatExemptionResolver`, setting `vat_exemption_mode`), whatever the regime.

## What an order keeps

Each frozen tax says the rate and the country that applied it:

- `order_product_tax.tax_rate` and `tax_country` (ISO alpha-2);
- `order_postage_tax.tax_rate` and `tax_country`;
- `order.tax_country` (and `order_version`): the country of the shipped goods and
  of the postage, also kept for an order that has no tax line (exempt, or
  postage under one rule).

The gift wrapping lines and the lines of an approved order (`ApprovedPlacement`)
keep them in their frozen taxes. All these columns are NULL on an order placed
before 3.5.0.

## The VAT by country

`OneStopShopLedger` (`Thelia\Domain\Taxation\OneStopShop`) reads the sales journal
(`SalesJournal::pieces()`, see [accounting-exports.md](accounting-exports.md))
with a chart that books any rate without accounts
(`AccountingChart::forTaxReturn()`), so the VAT by country adds up, to the cent,
to the sales journal and to the tax summary of the same period:

- `read($from, $to, $locale)` returns a `OneStopShopReport`: one
  `CountryRateTotal` per scope, country and rate, with the taxable amount, the
  tax, the number of invoices and credit notes, and how many of them were
  reconstituted;
- the scope (`SaleScope`) says what the row is: `domestic`, `other_member_state`
  (what the one-stop shop return declares), `intra_community_exempt` or
  `outside_union`;
- the period is the invoice date, as in the journal: an order is invoiced when it
  becomes paid (`Order::preSave`), a credit note at its own date;
- the amount of each rate of a piece is spread over the countries of its lines in
  proportion of their frozen amounts, in whole cents;
- a credit note takes the country of its order, else the country of its own
  address (`CreditNoteReader::origins()`);
- an order placed before 3.5.0 has no country of taxation: it takes its delivery
  country and is counted as reconstituted, and the report says how many.

The export "VAT by country" (`thelia.export.vat_by_country`, Orders category,
`OneStopShopExport`) writes these rows for a date range, from the back office or
with `php Thelia export`.

## The threshold

`OneStopShopLedger::threshold($year, $locale)` returns a `OneStopShopThreshold`:
the sales of the calendar year to consumers of other member states, excluding
VAT, postage included, less the credit notes, against `oss_threshold`.
The amount is read in the shop currency and no rate converts it: a shop outside
the euro area enters in `oss_threshold` the equivalent of 10,000 euros itself.

- The destination is the delivery address, the invoice address for a line that
  is not shipped. It does not read the country of taxation: under the national
  regime that country is the shop's own.
- A paid order counts by its invoice date whether or not it has an invoice
  reference: a shop that numbers no invoice has sales all the same. The rows by
  country stay those of the journal, numbered invoices only.
- Exempt sales to businesses (`order_address.vat_exempted`) are not counted.
- `state()` is `below`, `approaching` from 80% of the threshold
  (`APPROACHING_SHARE`), or `crossed` above it.
- The sales must stay under the threshold in the current year and in the previous
  one: crossed last year, it stays `crossed` until the end of this one, and
  `isCrossedByLastYearOnly()` says so.

Crossing the threshold changes no VAT by itself: the regime stays the one the
merchant chose.

## Back office

The default-twig theme (from the release that carries this feature) adds:

- the regime and the threshold in Configuration > Store;
- the screen Configuration > One-stop shop (`/admin/configuration/one-stop-shop`,
  resource `admin.configuration.tax`): the threshold of the year, the VAT of a
  period by country with quarter shortcuts and a CSV file, and, under the
  one-stop shop, the tax rules that leave a member state untaxed;
- a warning on the home page while the threshold is approached or crossed and the
  shop is not under the one-stop shop. The sales of the year are cached ten
  minutes and read again when an order changes status.

A theme release older than this core shows none of it.

## Known limits

- **A credit note is filed in one block** in the country of taxation of its
  order: its lines are not linked to the lines of the order.
- **An untaxed line of an order that kept its country takes `order.tax_country`.**
- **The threshold is read in the shop currency**, taken as the euro.
- **A module that replaces the calculator** (`TAX_GET_CALCULATOR`) does not apply
  the regime.
- The demo orders (`OrdersImporter`) are written without rate nor country.
- **A VAT exemption is decided on the invoice address, the sale is declared in the delivery country.** A Belgian
  business that has its goods sent to a warehouse in France appears under France, with the right amounts and no VAT.
- **An edited order placed under an older regime.** `per_country_rules` and `one_stop_shop` cannot be told apart on a
  line that was never shipped.

## Tests

- `tests/Unit/Taxation/TaxationCountryResolverTest.php`: the three regimes, shipped and non-shipped lines, a shop or a destination outside the Union.
- `tests/Integration/Domain/Taxation/VatRegimeOrderTest.php`: an order under each regime, a sale out of the Union, a line not shipped, the cart total against the order, the discount under the national regime and in a mixed cart, the gift wrapping, a rate changed after the order.
- `tests/Integration/OrderApproval/OrderApprovalVatRegimeTest.php`: an approval request freezes a line not shipped at the rate of the invoice country.
- `tests/Integration/Domain/Shipping/PostageTaxBreakdownTest.php`: the rate and country of the postage lines.
- `tests/Integration/Domain/Taxation/OneStopShopLedgerTest.php`: the scopes, postage, mixed cart, exempt and outside the Union, reconstituted orders, the totals against the journal, the export, the threshold over the years.
- `tests/Integration/Domain/Accounting/CreditNoteJournalTest.php`: a credit note in the country of its order and off the threshold.
- `tests/Unit/Domain/Accounting/AccountingChartTest.php`: the chart of the tax return.
- `tests/Integration/Domain/DataTransfer/AccountingExportsTest.php`: the export in the catalogue.
- Theme: `tests/Http/OneStopShopScreenTest.php` of default-twig.
