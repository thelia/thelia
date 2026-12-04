# 3.5.0

Not released yet.

## Customer cohorts, lifetime value and segments

- `CustomerLifetimeCalculator` (`Thelia\Domain\Report\Customer`) computes what customers bring over their life with the shop, on the orders of a `SalesReportCriteria` (status scope and sale units): `cohorts()` gives the cohort table (a row per month or quarter of first order, `CohortGranularity`, a cell per month or quarter elapsed since with the customers who ordered in it, their share of the cohort and the cumulated value per customer, null for a period that has not come yet), `lifetime()` the average lifetime value, lifespan in days and repeat rate (share of customers with more than one order) of the customers whose first order falls in the period, and `segments()` puts every customer who ordered up to the end of a period in one segment, dormant when their last order is older than the threshold at the end of the period (even if they ordered earlier in a longer period), otherwise new, returning or lapsing (no order in the period, not dormant yet), with their revenue of the period and since their first order, whose shares add up to the whole. A customer belongs to the cohort of their first order, looked for in the whole history of the shop, not of their sign-up: an account without an order is in no cohort, and an anonymized customer keeps their cohort and amounts. Cancelled and refunded orders, custom statuses standing for them included, are left out of both status scopes, as the total spent of the customer list leaves them out; the sales reports of every order still count them. Each order is totalled as it was charged by its rounding rule (`OrderAmountSql`), currencies summed without conversion as in the sales reports; the figures are revenue, not margin.
- The shop setting `customer_dormant_after_days` (180 by default, seeded by the install and by the 3.5.0 update) is the number of days without an order after which a customer is dormant (`CustomerDormancy::days()`, 180 when invalid).
- `ReportQuery` (`Thelia\Domain\Report`) runs the raw SQL of the sales and customer reports: criteria dates and rounding pivots bound, status scope and sale units as a condition.
- Ten exports in the `thelia.export.reports` category write those reports as CSV, for the period of the job (the period of the first orders for the cohorts and the lifetime value; without a start, from the first order of the shop; without an end, up to today): `thelia.export.customer_cohorts` (the cross table of the screen, a pair of columns per month elapsed: the customers and their share of the cohort), `thelia.export.customer_lifetime_value` (a column per month elapsed with the cumulated value per customer) and `thelia.export.customer_segments`. The cohort and lifetime value exports have `_quarter` variants, and each has a `_paid` variant that counts the paid orders only. They are restricted to the sale units of the administrator who runs them, and can be sent by e-mail as scheduled reports: the summary gives the new customers and the repeat rate, the average lifetime value and lifespan, or the size of each segment. Every order variant leaves the cancelled and refunded orders out.
- Back office (default-twig theme): a "Customer loyalty" screen beside the sales report (`/admin/reports/customers/cohorts`, `/lifetime`, `/segments`), read with the customer permission, shows the cohort table over 12, 24 or 36 months of first orders, by month or by quarter, the lifetime value of the cohorts with the average lifetime value, lifespan and repeat rate, and the segments of a preset period or free dates, for every order created or the paid orders only. Its top customers tab leads to the "By customer" tab of the sales report, over the days and on the orders on screen, and the dormancy threshold opens in the edit dialog of its variable. The figures are kept 15 minutes like those of the sales report. Measured on 60,680 orders of 15,010 customers over five years: the cohort table takes 0.4 s over 24 months and 1.1 s over five years, the lifetime summary 1.1 s, the segments 1.2 s, under 16 MB.

## Company accounts

- A company (`company`) groups several customer accounts, its buyers (`company_customer`, one company per customer). It carries a name, a registration number and a VAT number, an optional parent company (informative only), an e-mail address that receives a copy of the order e-mails, an internal note, a billing address and an active flag. A shop with no company runs the queries it ran before, with one more read of `company_customer` on the account lists of orders and addresses.
- Roles are lists of permissions (`company_role`, titled in `company_role_i18n`): `order.place`, `order.view_own`, `order.view_company`, `order.approve`, `address.manage_shared`, `buyer.manage`, `company.edit`. Three roles are shipped and read-only: `company_admin` (all but `order.approve`), `buyer` (`order.place`, `order.view_own`) and `approver` (`order.view_own`, `order.view_company`, `order.approve`). The back office creates shared roles or roles of one company. A module adds permissions with a service that implements `Thelia\Domain\Company\CompanyPermissionProviderInterface` (tag `thelia.company.permission_provider`, autoconfigured). `Thelia\Domain\Company\Service\CompanyPermissionChecker` is the one place that answers what a buyer may do; Symfony roles are unchanged.
- Spending limits per buyer: a limit per order and a limit per week, month or year (calendar periods), tax and postage included, in the default currency; cancelled and refunded orders do not count. A limit of 500 per order and 2,000 a month with 1,800 already ordered refuses an order of 600 and one of 300 and accepts one of 150. The checkout step `company.spending_limit` judges them, with the suspension of the company and the `order.place` permission; the placement judges them again under a lock on the buyer's row, so two orders placed at once cannot both pass the limit. The step has no screen and no row in `checkout_step` until the back office lists the steps.
- The order records its company (`order.company_id`) and the buyer who placed it (`order.placed_by_customer_id`); an order keeps them when the buyer later leaves the company. The billing address of the company replaces the one the buyer chose, at the placement, and a buyer whose company has no billing address yet cannot order (the checkout step says so, and the placement refuses with the violation `company-without-billing-address`). The order e-mails are copied to the e-mail address of the company.
- Shared addresses: an address with `address.company_id` set is shared with the company. Any buyer may share an address they created, use the shared addresses of their company in the checkout, and edit one only if they created it or hold `address.manage_shared`. Detaching, anonymising or deleting the buyer who created a shared address hands it over to the first active administrator of the company; the last administrator cannot be detached. Deleting or anonymising the last administrator, by hand or through the retention purge, makes the oldest active buyer an administrator, or suspends the company when it has no other buyer.
- Invitations: an administrator of a company invites a buyer by e-mail with a signed link valid seven days (message `company_invitation`), with a role and limits no higher than their own. The link is used once (`company_invitation_use`), and the person who sent it must still be allowed to invite when it is accepted. Invitations are limited to 20 an hour per company and 10 an hour per client (`company_invitation_per_company`, `company_invitation_per_client`).
- A suspended company keeps its buyers signed in and refuses their orders. A company that has orders cannot be deleted: suspend it instead.
- Events: `COMPANY_CREATE`, `COMPANY_UPDATE`, `COMPANY_SUSPEND`, `COMPANY_REACTIVATE`, `COMPANY_DELETE`, `COMPANY_CUSTOMER_ATTACH`, `COMPANY_CUSTOMER_DETACH`, `COMPANY_CUSTOMER_CHANGE_ROLE` and `COMPANY_CUSTOMER_CHANGE_LIMITS`.
- API. Admin: `/api/admin/companies`, `/api/admin/company_customers` (attach by customer id or e-mail, role, limits, detach) and `/api/admin/company_roles`, under the admin resource `admin.company`; deleting a company with orders or detaching its last administrator answers 409. Account: `/api/front/account/company` (read by a buyer, edited with `company.edit`; the registration and VAT numbers can no longer be changed once an order of the company was exempted from VAT), `/api/front/account/company/customers` and `/api/front/account/company/roles` (`buyer.manage`), `/api/front/account/company/invitations`, `/api/front/account/company/invitations/accept`, and `/api/front/company-invitations/{token}` that tells the name of the company and the invited address and nothing else. `/api/front/account/orders` takes `scope=own` or `scope=company`.
- The data of a buyer exported for the GDPR includes their company, role and limits.
- `Thelia\Core\Template\Helper\FormatService::price()` formats an amount the way a theme writes a price, with the currency pattern of the locale (`€99.90` in en_US, `99,90 €` in fr_FR); `money()` keeps the pattern stored on the currency. The refusals of the spending limits use it.
- The registration number and the VAT number of a company are checked by `Thelia\Domain\Legal\CompanyIdentifierRules` for the country of its billing address when they or the billing address change (`InvalidCompanyIdentifiersException`, 422 on the API).

## Catalog

- Decimal quantities in the quick order and the purchase lists (#521). A sale element sold by measure is ordered there with its decimals, 1.25 kg as on its product page, and its minimum, step and decimals apply through `QuantityPolicy`: 1.255 on a sale element sold with two decimals is refused with the number of decimals it takes, a decimal on a sale element sold by the piece with "The quantity must be a whole number.". The quick order no longer sends a sale element sold by measure to its product page. A cart or an order saved as a list keeps its decimals (they were rounded to the unit). `customer_list_item.quantity` moves from `INTEGER` to `DOUBLE`, a saved whole quantity is kept as it is. The quick order and purchase list endpoints of the front API take a decimal `quantity` and the purchase list reads return it as a number (`2.0`).
- `Thelia\Domain\Catalog\Quantity\QuantityScale` is no longer `@internal`: a theme or a module compares quantities in millionths (`isTheSameQuantity()`, `micro()`) and reads the finest decimals a sale element takes (`MAXIMUM_DECIMALS`) from it (#521).

## Picking slip

- Picking slip outside the browser, for one order or a batch. `Thelia\Domain\Order\Service\PickingSlipPdfService::render(array $orderIds, ?string $locale = null)` renders the `preparation` document of the active PDF theme once, with the whole list (template parameters `order_ids`, the ids found in the order asked, and `picking_slip_locale`, the default language of the shop unless given; the Twig engine overwrites `locale` with the language of the request), and returns a `PickingSlipPdf` (`content`, `fileName`, `orderCount`): `preparation-<ref>.pdf` for one order, `preparation-<YYYY-MM-DD>.pdf` for several. The template loops and breaks the page between orders. Ids that match no order are dropped; an empty list, a batch over `picking_slip_max_orders` (default 50, a batch of 200 orders takes about a minute to render) or a PDF theme without a `preparation` template throws `PickingSlipException` with a readable message, and `invoice` and `delivery` are untouched. `pdf:render preparation --order 1 --order 2` calls it (`--order` can be repeated for this document only). `isAvailable()` tells whether the active PDF theme has a `preparation` document, without changing the current parser, and `maxOrders()` gives the size limit of a batch: a screen hides its picking slip buttons on the first and checks a selection against the second.
- A Twig function `barcode_code128(value, barWidth = 2.0, height = 40)` returns the Code 128 barcode of a string as a `data:image/svg+xml;base64,…` URI to use as the `src` of an `<img>`, the form dompdf draws in its chroot without any remote fetch. A value Code 128 cannot encode (a character outside ASCII) gives null and no barcode, the template printing the value in clear. It brings the new dependency `picqer/php-barcode-generator` ^3.2 (pure PHP, no extension).
- The PDF hooks the picking slip template calls (`preparation.css`, `preparation.after-information`, `preparation.product-location`) are seeded by the install and by the 3.5.0 update.
- The shop setting `pdf_preparation_file` (`preparation` by default, seeded by the install and by the 3.5.0 update) names the picking slip view of the PDF theme, as `pdf_invoice_file` and `pdf_delivery_file` name the two other documents, and starts the name of the file downloaded. `PickingSlipPdfService::templateName()` reads it.
## Performance

- The storefront is measured with Lighthouse on every push to `main`, every night and every release. The `lighthouse` workflow installs the demo shop, switches it to production with its compiled and precompressed assets, serves it with Apache and PHP-FPM over HTTP/2 with the shipped `public/.htaccess`, and measures the pages of `setup/audit/lighthouserc.default.yaml` on desktop and mobile, three runs each, the account pages signed in as the demo customer. It checks first that Flexy is the active theme, that the debug toolbar is off and that a stylesheet comes from its `.br` copy. The medians of the four scores, FCP, LCP, CLS, TBT, the transferred weight and the request count fail the job when they are worse than the reference written in `setup/audit/lighthouse-budget.json` with its date and commits, moved by the tolerance of the metric and preset; the message names the page and the metric. The tolerances come from the gaps between measures of the same code, written next to them, and are tight. A metric that moves too much between two measures of the same code is measured and published without a threshold, with its reason written in the budget and repeated under the table of the summary: the FCP, the LCP and the performance score of the mobile preset, which jump between two values as the Google Fonts files fetched from the internet finish before or after the first paint (up to 92 % between two medians), and, on the product page, the desktop LCP and the mobile CLS, which depend on when its gallery images, lazily loaded and without dimensions, arrive. The reference is raised by hand when an improvement is acquired, never from the last run. A release gets the figures attached as `lighthouse.md` and two JSON files, with the date, the version, the commit, the runner, the Lighthouse version and the number of runs. `setup/audit/lighthouse.mjs` writes the effective configuration from the template (`config`), the assertions from the budget (`assertions`) and the medians (`summary`), and refuses a page that redirected, so an account page measured as the sign-in form fails; `setup/audit/sign-in.cjs` signs the customer in through the sign-in form. A shop measures itself with the same files and its own origin. The figures are lab figures of a demo shop on a shared runner: they compare versions with each other, not with a shop in production.
- The same workflow measures the eco-design of the storefront with the EcoIndex plugin of Lighthouse (`lighthouse-plugin-ecoindex-core`, on its own Lighthouse CI 0.16.1, as the plugin needs Lighthouse 13), on the same pages, with the same three runs and the account pages signed in. `node setup/audit/lighthouse.mjs config --preset ecoindex` writes its configuration and copies `setup/audit/ecoindex.config.mjs` next to it: the configuration of the plugin (a 1920 x 1080 desktop browser without throttling; the page is not scrolled, so an image loaded lazily below the first screen is not counted, where ecoindex.fr counts it), with the storage reset before every run, so each run is a first visit, a device pixel ratio of 1 and the desktop Chrome user agent of Lighthouse: the plugin sends the word `desktop` as its user agent, which Google Fonts answers with uncompressed TrueType fonts, 350 KiB more on the home page. The summary gives, per page, the median EcoIndex with its grade from A to G, the DOM elements, the transferred weight and the request count it is computed from; the water and greenhouse gas figures of the plugin are left out, as they are the EcoIndex converted by fixed factors, not a footprint of the shop. They hold thresholds in `setup/audit/lighthouse-budget.json` like the performance metrics, and a release gets them as `summary-ecoindex.json` and in `lighthouse.md`. `setup/audit/greenit.default.yaml`, a second list of the same pages for GreenIT-Analysis that nothing ran, is removed: the eco-design measure reads the list of `setup/audit/lighthouserc.default.yaml`.
- The PDF hooks the picking slip template calls (`preparation.css`, `preparation.after-information`, `preparation.product-location`) are seeded by the install and by the 3.5.0 update. A module answers `preparation.product-location` with the storage location of the line (argument `order_product`) as plain text: the template prints it escaped, and sorts the lines by it, then by reference, the lines without location last.
- The shop setting `pdf_preparation_file` (`preparation` by default, seeded by the install and by the 3.5.0 update) names the picking slip view of the PDF theme, as `pdf_invoice_file` and `pdf_delivery_file` name the two other documents, and starts the name of the file downloaded. `PickingSlipPdfService::templateName()` reads it; a value that is not a plain name (letters, digits, `-`, `_`) keeps `preparation`, so no path reaches the file `pdf:render` writes.
- The own stock of a sale unit has a low stock threshold and its signals (#532). `sale_unit_product_sale_elements.low_stock_threshold` sets it per sale unit and sale element; left empty, the threshold of the sale element applies, then the shop-wide `low_stock_threshold`. A change of that stock is dispatched on `TheliaEvents::SALE_UNIT_STOCK_CHANGED` (`thelia.sale_unit.stock_changed`, `SaleUnitStockChangedEvent`, a `StockLevelChangedEvent` whose changes carry `saleUnitId`) by the same writes as the national counter: an order, a change of order status (the `adjust_stock` action included), the reception of a return, a `PUT`/`PATCH` of `/api/admin/sale_unit_product_sale_elements` and `Thelia\Domain\SaleUnit\Stock\SaleUnitStockWriter`, which the back office calls; once committed, or at the end of the transaction of the caller, as `PRODUCT_SALE_ELEMENTS_STOCK_CHANGED`. That event keeps telling the national counter only. Crossing the threshold dispatches `PRODUCT_SALE_ELEMENTS_LOW_STOCK_REACHED` with `LowStockReachedEvent::getSaleUnitId()` set, and the `low_stock_alert` message receives `sale_unit_id`, `sale_unit_code` and `sale_unit_title`, the title in the default language of the shop. The admin API reads and writes `lowStockThreshold` on the stock of a sale unit. `setup/update/sql/3.5.0.sql` adds the column, empty: no shop changes behaviour until a threshold is set. `LowStockThreshold::ownOf()` reads a stored threshold as the core does: empty means inherited from the level above.
- A volume dataset and a measure of how the shop holds with it, for tests only (`setup/volume/README.md`). `thelia:test:volume:generate` writes a category tree, products with combinations, features, images, translations and a price in every currency, customers with an address and orders, by multi-row inserts and with identifiers and dates of its own, so the same options on the same database write the same rows (it prints their fingerprint, which reads the payment and delivery modules of the orders by their code, so that two fresh installs give the same one, and each identifier of the dataset by its position in the range it wrote, so that the rows a shop writes between two generations do not change it); it refuses `APP_ENV=prod`, and a database holding orders it did not write unless `--force`. `thelia:test:volume:purge` deletes the identifier ranges the dataset recorded in `meta_data` (`volume_dataset`) and its image files, nothing else, `--dry-run` counting first. `thelia:test:volume:measure` calls the pages of `setup/volume/pages.yaml` (read from the setup directory, the `thelia/setup` package on a project installed with Composer, unless `--plan` names another) on a running shop, signed in as a customer and an administrator where a page needs it, counts the queries the database server received for each (`Questions`, the fewest over the calls after a warm-up one), times them, the exports and an import of the prices of the dataset as they stand, writes the campaign to JSON and fails with `--compare` when a page gives another count than a previous campaign.

## Search

- The core carries a search indexing contract and no engine. A module plugs an engine by implementing `Thelia\Domain\Search\Contract\SearchEngineInterface` (index, remove, purge, search, availability); the one with the highest tag priority answers, and a warning is logged when more than one is installed. What is indexable is described by `SearchableDocumentProviderInterface`: the core provides products, categories, contents, folders and brands, each document carrying its locale, weighted fields, scope and visibility, and a module adds its own family the same way. An entity whose translation has no title has no document in that locale. An engine never returns a document the query excludes by visibility or scope, so an invisible product never reaches a shop search even when indexed. A locale gets a document only when the entity has a translation of its own there; the configuration key `search_exclude_locales` (comma-separated, empty by default) leaves locales out.
- The writes of the catalogue keep the index up to date whatever writes them (back office, admin API, import, module, cascade): the Propel saves and deletions of the products, their combinations, categories, contents, folders, brands and their translations are collected during the request, the command or the message, then sent as `IndexDocument` messages, or `RemoveDocument` messages for the products, categories, contents, folders and brands deleted, both routed to the `async` transport (handled at once when `MESSENGER_TRANSPORT_DSN` is empty). A message carries identifiers only: `IndexDocument` reads the database when it runs and removes what it no longer finds, `RemoveDocument` reads the database too in every indexed locale, so a replayed message leaves the same index, a deletion is applied even when the worker was stopped, and a deletion whose transaction was rolled back keeps its document. An identifier both saved and deleted in the same work is only removed. A save of a product or of a combination that changes none of what is indexed (reference, visibility, brand, EAN code) is not collected, so an import of prices or stock sends nothing. Renaming, translating or deleting a brand also reindexes its products; saving the brand row alone does not. A product document also carries the values of its features (`features`) and of the combinations of its sale elements (`attributes`) in the indexed locale, so a shopper finds a product by its material or its colour; giving a product a feature value or changing it, giving a sale element an attribute value, removing either (the back-office removal of a feature value and of the combinations of a last sale element included, though both delete by query), renaming a feature or attribute value, or deleting it or its whole feature or attribute reindexes the products that carry it, while moving a value or describing it without renaming it does not. Nothing is collected while no engine is installed. The messages leave once the work is over, never in the middle of a transaction, so a very large import holds its identifiers until it ends, in memory: a process that dies before the end of its request, command or message (fatal error, timeout, killed worker) loses them, and the documents it wrote stay as they were in the engine until their next write or a `thelia:search:reindex`; without a queue (`MESSENGER_TRANSPORT_DSN` empty) they are indexed at the end of the request or command and a failure of the engine is only logged, which `thelia:search:reindex` says when it starts. Writes made by a Propel query rather than a model (`ProductQuery::create()->...->update()`, a bulk `delete()`) dispatch no event and are not seen: run `thelia:search:reindex --purge` after them.
- `Product` and `Content` now dispatch `ProductEvent::POST_SAVE` and `ContentEvent::POST_SAVE` on every save: they called the parent hook without the connection, so a save that touched only the product or content row (visibility, reference, brand, position) reached no listener of these events.
- `thelia:search:reindex` rebuilds the index by batches (`--family`, `--locale` among the indexed locales, `--batch-size`), shows its progress (against the total of a family when its provider implements `CountableDocumentProviderInterface`, as the providers of the core do), refuses to run twice at once and exits with 1 when a family failed. It stops at once when it loses its lock. A provider returns from `idsAfter()` the identifiers above the one given, in ascending order; one that does not fails its family. An engine that rebuilds its index itself walks the providers the same way through `Thelia\Domain\Search\SearchDocumentWalk` (`batches()`, `idsAfter()`), which throws `UnorderedDocumentIdentifiersException` on identifiers that do not move on. It empties the index of a family only with `--purge`, which cannot be combined with `--locale`. Run again with the same families, locales, `--queue` and `--purge` within 24 hours, an interrupted run skips the families it finished and resumes the others after their last batch (`--restart` starts over). `--queue` sends the batches to the `async_heavy` transport in messages of at most 100 documents; the run then resumes after the last batch sent, not the last one the worker indexed, and a batch the worker fails is not retried: it is set aside with the failed jobs, to replay with `messenger:failed:retry`, as the command says when it ends. With `--queue --purge`, the family is emptied at once and filled as the worker goes: an engine that keeps answering meanwhile shows a partial or empty family, so it should report itself unavailable for a purged family until it is rebuilt (TntSearch does).
- `Thelia\Domain\Search\SearchService` is the single entry point of a search: it rewrites the term through the `SearchTermRewriterInterface` services, tells a redirection through the `SearchRedirectResolverInterface` ones, and queries the engine. A rewriter or a resolver that throws is skipped and logged, and a redirection is only followed to a path of the shop (starting with a single `/`). An empty term finds nothing without asking the engine. The hits of a search limited to visible documents are checked against the database, one query per family, through `SearchableDocumentProviderInterface::visibleIds()`, so an entity hidden since it was indexed is not shown. The check is made for the visitor of the request, as the front API makes it: a product must pass `ProductVisibility` (catalog restrictions, categories closed to the customer group, reserved sales and the rules of the modules), a category `CategoryVisibility`, a brand the catalog restrictions of the visitor, a content the publication of its default folder; a console command or a worker is the visitor with no account. The providers take these services as optional constructor arguments: one built with `new` and no argument checks the `visible` flag alone. That check is a safety net and works on the page only: the total it returns is lowered by the hits it removes from that page, and an engine keeps filtering the visibility itself, as the query asks. `SearchResult::$unfilteredTotal` keeps the total the engine counted, hidden hits included: a caller that reads the results page after page advances its offset in that count, and goes on past a page the check shortened or emptied (`SearchResult` takes it as an optional third argument, equal to the total when left out). A query asks for 100 hits at most (`SearchQuery::MAX_LIMIT`). It answers null when no engine is installed, is unavailable or fails, and logs why: the caller then searches the database as before.
- The shop keeps a dictionary of synonyms and of redirections per language (tables `search_synonym` and `search_term_redirect`), applied by the core whatever the engine, so a shop that changes engine keeps it. `SearchService::expand()` gives the equivalent terms of a search through the `SearchTermExpanderInterface` services, the dictionary first: the whole term, then, for a term of 8 words at most, each of its words replaced in turn, one step only (the synonyms of a synonym are not followed), at most 10 terms (`SearchQuery::MAX_ALTERNATIVE_TERMS`). A one-way synonym finds its equivalents; a two-way one also finds the term from each equivalent. `SearchService::search()` adds them to the `SearchQuery::$alternativeTerms` of the caller and hands them to the engine, which must look for them as well as the term: an engine that ignores them searches the term alone, and the synonyms do nothing. The caller that searches the database applies them itself, through `SearchService::termsOf()`: the term as the rewriters leave it, then its equivalents, as the engine path looks for them. A redirected term sends the visitor to a product, category, content, folder, brand or path of the shop before any engine is asked; a target hidden or deleted, or one the visitor may not see by the rules of `visibleIds()` above, is not followed, decided for each visitor when the term is searched, and the deletion of a target deactivates its redirections once the request, command or worker message ends, outside the transaction of the deletion, and only if the target is really gone. Terms are stored composed (NFC), lower case, trimmed and single spaced (no-break, zero-width and byte order mark spaces included), and compared without accents, as the database compares them. A redirection to a path is resolved under the base of the shop, as entity addresses are. The dictionary is kept in the shared configuration cache, one entry per language holding each group of synonyms once, dropped by every write through the model (events `TheliaEvents::SEARCH_SYNONYM_*` and `SEARCH_TERM_REDIRECT_*`) and rebuilt from the database on the next search, in a page, a command or a worker alike. `SearchDictionaryImporter` reads a dictionary from a CSV file (`;`, UTF-8, 1 MB and 5,000 lines at most): `locale;term;equivalents separated by |;bidirectional` for synonyms, `locale;term;type;id or path` for redirections, a line refused being reported without stopping the others, the file written in one transaction; an imported line keeps the state, active or not, of the row it updates. A redirection to another site is refused, the domain is not checked against a list. A bulk update or delete, or a row changed in SQL, bypasses the model: a target deleted that way leaves its redirection active but never followed, and the dictionary stays as it was until the next write through the model, or a cache clear when the shared cache lives in the cache directory (`THELIA_CACHE_DSN` empty): `cache:clear` does not reach a Redis or Memcached backend. A redirection to the search page itself (the `search` view, by its route, by a rewritten address, or by `?view=search`, under the base of the shop or through `/index.php`, dot segments resolved) is refused when written and not followed when read, so that a term cannot send the visitor round in circles. Importing redirections checks the first 100 lines (`SearchDictionaryImporter::MAX_COMMON_TERM_CHECKS`) for words that many product titles bear, and the report lists them (`SearchDictionaryImportReport::$commonTerms`).
## Payment refund

- An order is refunded, in full or in part, through its payment module when the module implements the optional `Thelia\Module\PaymentModuleWithRefundInterface`, or recorded as refunded outside the provider (a bank transfer, a cheque) whatever its module. `Thelia\Domain\Payment\Service\PaymentRefundService`, reached through `ORDER_PAYMENT_REFUND`, bounds the amount by what the journal says was collected and not given back, refuses the same amount asked again within a minute (`DuplicateRefundException`), writes the refund pending before the provider is called and records its answer as for a capture. The reason is one of a fixed list (`RefundReason`), with an optional comment. `ORDER_REFUNDED` (`OrderRefundedEvent`) is sent once per refund line, from the journal, when it is written succeeded or its pending answer arrives, whether the refund was asked from Thelia, recorded by hand or made from the provider's back office; it carries the reason and the comment when the refund was asked from Thelia and answered in the same request, null otherwise. It is not sent for the refund line written from the `refunded` status alone of a module that keeps no journal (error code `refunded_status`). Once everything collected was given back, a paid order moves to `refunded`. Refunding is a right of its own, `admin.order.payment-refund`, created by `3.5.0.sql` and granted to no profile; it is also the right that records by hand the outcome of a pending refund, which the capture right does not. A module whose provider can only give a payment back in full for now implements the optional `Thelia\Module\PaymentModuleRefundingInFullInterface` (`refundsOnlyInFull(Order)`): any other amount is refused before the provider is called, and the refund dialog of the back office offers the whole amount alone.
- The core calls a payment module about a refund (`supportsRefund()`, `refundsOnlyInFull()`, `refund()`) with the configuration of the sale unit the order was placed on (`PaymentModuleLocator::forOrder()`), as it does for a capture or a release; the journal lines a refund writes, and the status change they trigger, are announced with that configuration too.
- `OrderPaymentTransactionEvent::isReplay()` tells a line announced again from its first announcement.
- Back-office theme: a pending line of the payment journal offers, under the right that made the movement (the refund right for a refund, the capture right otherwise), to record the outcome read at the provider.
- Back-office theme: the refund dialog disables its button once sent, so a double click sends one refund, and a refund that went through is confirmed by a banner with its amount and the reference of the provider (the amount alone when it was recorded outside the provider); a refund left pending or refused by the answer of the module shows on its line of the journal only.

## Payment parts in templates

- The `order_payment_part` loop lists the payment parts of an order (argument `order`, required), in settlement order: `PAYMENT_MODULE_ID`, `PAYMENT_MODULE_CODE`, `PAYMENT_MODULE_DELETED_TITLE` (the title written on the part when its module was deleted), `AMOUNT`, `STATE`, `IS_PRIMARY` and `POSITION`. It returns the `pending` and `settled` parts by default; `state` takes a list. An order paid with one payment module has no part, so the loop returns nothing. The invoice of the PDF theme uses it to print every instant means that paid part of an order, and the balance left to the provider.

## Shop translations

- The framework translator reads the shop's own translations last, after the themes, the bundles and the email and PDF template packages: one YAML file per domain and locale in `local/I18n/symfony/` (`<domain>.<locale>.yaml`, not versioned). A key defined there replaces the wording of every catalogue, so the shop changes a label without touching a theme that Composer installs and overwrites.
- `Thelia\Core\Translation\Overlay\TranslationOverlayWriter::write()` changes the messages it is given and keeps the others of the file; a null message removes the override, and the file goes away with its last entry. It then drops the compiled catalogues of the translator, so the next request reads the new wording without a cache clear, debug or not. On several web servers that do not share their cache directory, the others keep the old wording until their cache is cleared.
- The overlay is registered for every locale the translator has a catalogue for, the enabled locales and the locales the directory already holds. A file for another locale is read once the container is rebuilt.
- `Thelia\Core\Translation\Layer\TranslationLayerReader::read()` lists the messages of a `TranslationSurface` (a catalogue domain, the directories of its Twig sources and its catalogue layers, the package first) in one locale: for each message, the reference wording (`en_US`), what each layer and the overlay say, whether a template translates it, and whether it is missing. Messages the templates translate and no catalogue defines are listed too. PHP sources are not extracted: their `trans()` calls mostly go through the Thelia translator, which the overlay does not reach. Reading Flexy takes about 0.9 s, the back office 1.3 s.

## Behaviour changes

- The account API answers 404, no longer 403, for an order or an address of another customer (`/api/front/account/orders/{id}`, `/api/front/account/addresses/{id}`): what the caller cannot reach reads as missing. These two resources are scoped by `Thelia\Api\Bridge\Propel\Extension\CompanyAccountOwnershipExtension` instead of the generic customer filter, also for the reads a theme makes in-process.
- The reads of an address by the checkout, the delivery, the cart and the account (`ShippingFacade`, the `OrderDelivery` and `OrderPayment` forms, the `Address` and `Delivery` loops, `BaseFrontController`) go through `Thelia\Domain\Addressing\Service\AddressAccess`: with a customer in context, an address of another customer is not found.
- `bin/install` writes the address of the shop (`url_site`), which a fresh install used to leave empty: the new `--url` option gives it (an address that is not absolute http or https stops the install before anything is created), else `DEFAULT_URI` when it names more than the machine itself. The install command without `--url` and with the `http://localhost` shipped in `.env` leaves it empty, as before.
- Placing an order through the checkout API (`POST /api/front/account/checkout/{cartId}/place`) when the price of lines moved still answers 409, now with the body of `GET .../validation`: a `cart-prices-changed` violation whose `details.cartItemIds` names the lines, instead of a bare error message.

## Breaking changes

- The web installation wizard is gone: the `THELIA_SETUP_WIZARD_DIRECTORY` constant (`core/bootstrap.php`, `public/install/`) is no longer defined, and the empty `public/install/bdd.php` is removed. Install with `bin/install`. Code that reads the constant, such as the "Thelia Installation Wizard" entry of the translations screen of the `default-twig` back-office theme, must drop it.
- The picking slip adds a constructor argument, without a default, to `Thelia\Command\PdfRender::__construct()` (`Thelia\Domain\Order\Service\PickingSlipPdfService`, last). In the `default-twig` back-office theme, `BackOfficeDefaultTwigBundle\Controller\Order\OrderController::__construct()` and `BackOfficeDefaultTwigBundle\Service\Order\OrderListRowPresenter::__construct()` take `BackOfficeDefaultTwigBundle\Service\Pdf\OrderPickingSlipRenderer` last. A class that extends or builds one of them passes it; a service read from the container needs nothing. `pdf:render` now fails on a `--locale` no language has, for every document, instead of printing in the default language, and fails when it cannot write the output file.
- Company accounts add a constructor argument with no default to two services: `Thelia\Action\Customer::__construct()` takes `Thelia\Domain\Company\CompanyFacade` last, and `Thelia\Domain\Order\Service\OrderFactory::__construct()` takes `Thelia\Domain\Company\Checkout\CompanyOrderAttacher` last. A subclass that declares its own constructor passes them on to the parent.
- Company accounts change three Flexy components and one form. `FlexyBundle\Components\Forms\Address\Base::__construct()` takes `Thelia\Domain\Addressing\Service\AddressAccess` last, `FlexyBundle\Components\Forms\Address\Account::__construct()` takes `AddressAccess` and `FlexyBundle\Service\CompanyAccount` last, `FlexyBundle\Components\Layouts\AccountOrders\Base::__construct()` takes an optional `CompanyAccount`, and `FlexyBundle\Form\AddressEditForm` gains a constructor that takes the translator after the arguments of `AddressCreateForm`. A child theme that overrides one of them passes the new arguments on to the parent.
- `Thelia\Domain\Catalog\DTO\ReferenceQuantity::$quantity` and `Thelia\Domain\QuickOrder\DTO\QuickOrderLine::$quantity` are a `float` (they were an `int`). Passing an integer still works; code that reads the property as an `int` (a typed parameter, a strict comparison with an integer) casts it or compares with `QuantityScale::isTheSameQuantity()`.
- Decimal quantities in the quick order change one Flexy component. `FlexyBundle\Components\Organisms\QuickOrderTable\Base::__construct()` takes `FlexyBundle\Service\SaleElementQuantityRules` as its last argument, to write the unit of a line sold by measure. A child theme that overrides this constructor declares the new argument and passes it to `parent::__construct()`; one that does not override it needs nothing, the component is autowired. The quantity field of the table is the quantity selector of the product page (`Molecules:Button:Quantity`): whole steps for a product sold by the piece, a decimal field with its unit for one sold by measure.

## Security

- `thelia/core` refuses the versions affected by the advisories published on 23 and 24 November 2026: Symfony 7.4 below 7.4.24 (`expression-language`, `framework-bundle`, `html-sanitizer`, `http-client`, `http-kernel`, `mailer`, `routing`, `security-core`, `security-http`, `serializer`) and `twig/twig` and `twig/html-extra` below 3.31.1. A project that kept an older `composer.lock` gets the fixed versions with `composer update`.
- `thelia/core` refuses `symfony/validator` below 7.4.23 ([GHSA-4qpf-57w4-m3wc](https://github.com/advisories/GHSA-4qpf-57w4-m3wc), 2 December 2026): the `public` and `private` modes of the `Ip` constraint accepted an IPv4 address written as an IPv6 one (`::ffff:127.0.0.1`), which let an address the constraint should refuse through an SSRF filter. `composer update symfony/validator` gets the fixed version.

## Fixed

- `TheliaTemplateHelper::getList()` leaves out a theme whose `template.xml` is invalid, and only that theme: the themes of the same type read after it are listed again (they used to drop out with it, from the translations screen and from the translation folders registered for a module).
- A theme whose `<parent>` names a theme with an invalid descriptor is refused with "The parent template … could not be found", as intended, instead of an error that stopped the listing of every theme of its type.
- The links of the e-mails (choosing a new password, for a customer or an administrator, confirming an account, leaving the newsletter) are built on the address of the shop, `url_site`, or the domain of the language of the mail when `one_domain_foreach_lang` is on, whenever the page that sent the mail was reached on a host the shop does not declare: its address, the domain of a language or of an active sale unit, or any host once `framework.trusted_hosts` is set. A shop with no `url_site` builds them on `DEFAULT_URI` unless it names the machine itself (localhost, a loopback IP); a shop with neither keeps building them on the host of the request, and logs a warning that names `url_site` (`Thelia\Mailer\MailLinkBaseUrl`).
- `AiGuardrailAvailabilityInterface` and `GuardrailAvailability` are no longer `@internal`: a guardrail of a module implements them to tell the back office it cannot run, and the debug class loader no longer logs a deprecation for it (TheliaCMS `ReferenceFileGuardrail`).
- `template:set` (so `bin/install`) writes every PSR-4 namespace of the theme `composer.json` into the project `composer.json`, `FlexyBundle\\Components\\` included, so the autoloader dump no longer drops it when Composer runs as root without `COMPOSER_ALLOW_SUPERUSER` (plugins disabled) and `admin:create` no longer fails with "Expected to find class FlexyBundle\\Components\\…" (#4263).
- Deleting a module in the back office no longer removes its files when Composer installed it (under `vendor/`): the module's data and its row go, its code stays until `composer remove <package>`, which a notice in the log names. Removing the files left `composer.json` requiring a package that was gone, and the next `composer install` brought the module back. `ModuleDeleteEvent::areFilesKeptForComposer()` tells a listener the files were kept, `getComposerPackage()` names their package (read from what Composer recorded, null when it cannot be read). A module Composer linked from a `path` repository counts as installed by Composer. A module of `local/modules/` is deleted with its files, as before (#4393).

## Upgrade notes

- Orders paid, processing or sent before the payment journal of 3.4.0, or in a status equivalent to one of them (such as `partially_shipped`), have none: `setup/update/php/3.5.0.php` writes for each of them the capture it was paid with (its total, its `transaction_ref` as reference, the shop as author, dated from its invoice), so what they collected can be refunded from Thelia. Refunded and cancelled orders, and orders that already have a line, are left alone; replaying the script writes nothing more.
- The payment refund right `admin.order.payment-refund` is created by `3.5.0.sql` and granted to no profile: grant it, with create access, to the profiles that refund.
- `PRODUCT_SALE_ELEMENTS_LOW_STOCK_REACHED` is also dispatched for the own stock of a sale unit, with `LowStockReachedEvent::getSaleUnitId()` set (null for the national counter, as before). A listener that acts on the national stock of the sale element (a restocking order, a back in stock notice) skips the events that carry a sale unit.
- `Thelia\Domain\OrderReturn\Service\StockIncrementer::incrementInAscendingId()` returns the changes of the own stock of a sale unit too, each with its `saleUnitId` (it returned those of the national counter only). A caller that hands them to `StockLevelAnnouncer` needs nothing; one that reads them as national levels skips those with a `saleUnitId`.
- The threshold of the stock of a sale unit changes two classes of the default-twig theme. `BackOfficeDefaultTwigBundle\Service\Product\SaleUnitValuesWriter::__construct()` takes `Thelia\Domain\SaleUnit\Stock\SaleUnitStockWriter` last, and `SaleUnitValuesContextBuilder::__construct()` takes `Thelia\Domain\Catalog\Stock\StockSettings` last. Both are autowired: code that builds them by hand passes the new argument.

# 3.4.1

Not released yet.

## Back-office hooks

- The install and the 3.4.1 update seed `product.combinations-table-header` and `product.combinations-table-row`, the two hooks through which the combinations tab of a product (default-twig theme) offers a column to modules. A module listens to a hook only if the hook has a row in the `hook` table: without these two, the listener was dropped when the container was built ("Hook ... is unknown.") and the column never showed.

# 3.4.0

Fourth minor of the 3.x line. 435 commits since 3.3.0. The version number follows the update script this release ships, `setup/update/sql/3.4.0.sql`, which creates the tables of the customer groups, the price lists and assortments, the subscriptions, the payment transactions, the product bundles, the promotion exclusions and the report mailings, and moves the quantities of the catalog, the carts, the orders, the returns and the shipments to double precision.

## Accessibility

- The storefront is audited on every pull request. `tests/Playwright/specs/accessibility.spec.ts` runs axe with the WCAG 2.1 A and AA rules, the base of RGAA 4.1, on the sign-in and sign-up forms, on the pages of `setup/audit/lighthouserc.default.yaml` and on each step of the checkout up to the confirmation, and fails on a serious or critical violation. axe waits for Turbo and the live components to settle before it reads a page. Each page logs how many rules reached its content, and a page where none did fails; a gone URL of the sample and an audit with the body excluded are tested to fail. The same spec checks the skip link, places an order with the keyboard alone and checks that nothing sticks out of a 320px viewport, a check `specs/rtl.spec.ts` now shares. The `accessibility` workflow serves a demo shop and runs it, with a router so that `php -S` hands rewritten URLs to Symfony. The page list of `lighthouserc.default.yaml`, which still named routes Flexy no longer serves, follows the theme again. `helpers/db.ts` reads its MySQL client from `MYSQL_COMMAND` when the shop is not served by DDEV.
## Orders

- A Twig function `order_customer_notes(orderId)` returns the notes of an order that an administrator marked visible to the customer, oldest first, as a list of `['comment' => string, 'created_at' => ?\DateTimeInterface]` (`Thelia\Domain\Order\Twig\OrderCustomerNoteExtension`). It applies the rule of the front API (`customerNotes` of the order): an entry that is a note and is marked visible, so an internal note or another kind of history entry never comes out. It gives an empty list for a missing order id. The PDF templates have no loop for the order history: the invoice and delivery note of the default PDF template use it to print these notes.
- Editing a placed order. `Thelia\Domain\Order\Service\OrderEditor::edit()` applies a set of changes to an existing order in one transaction: lines added, removed, resized or repriced, and the order discount. Taxes of a touched line are recomputed on the delivery country of the order, as at checkout, and left out when the billing address was frozen as VAT exempted; a line keeps the title and price it was written with, but a line whose price is forced is taxed under the tax rule its product has today, while its stored tax rule title stays the one of the order. Stock moves by the difference only, with the rule of an order status change (an order that holds its stock gives back or takes again, on the sale unit stamped on the order). The service takes no request, so a console command can call it.
- The service refuses a status the shop does not declare editable (`order_editable_status_codes`, comma separated, default `not_paid,paid,processing`), an order that carries an invoice number, whoever allocated it (automatic numbering, a status action or a third-party invoicing module, `invoice_ref_auto` on or off), the removal of the last line, a quantity of zero or less or above 9,999,999, a negative or over-precise price (a price of zero is allowed: a free line), a discount above the total of the goods (the postage does not absorb it), a service line (gift wrapping), a bundle line or one of its components, a bundle product added as a plain line (`bundle_line`), a line already in a shipment or a return, an offline or unknown sale element, an edit that moves nothing (`nothing_to_edit`: quantities and prices equal to the stored ones are left out of the edit before any check, so they never refuse it, and an edit left with nothing, or with a discount equal to the stored one, is refused before `ORDER_BEFORE_EDIT`; a postage equal to the stored one is refused once applied, after `ORDER_BEFORE_EDIT` and without history or `ORDER_AFTER_EDIT`), and an edit computed on a state the order no longer has (`OrderEdit::$expectedState`, read with `OrderEditor::stateOf()`). Every refusal is an `OrderEditRefusedException` carrying an `OrderEditRefusal`.
- On an order whose billing address was frozen as VAT exempted, the exempted VAT amount (`order_address.vat_exempted_amount`) moves by the difference the edit makes: the VAT of the goods (with the discount share) before and after the edit, and, only when `OrderEdit::$untaxedPostage` is given, the VAT of the old and the new postage quoted by the delivery module (or the breakdown when the shop spreads it). The postage VAT frozen at checkout is kept otherwise, and an order without a frozen amount keeps none. An edit of the lines never changes the postage, its tax or its breakdown rows; only `OrderEdit::$untaxedPostage` does, and when the shop spreads the postage tax (`postage_tax_strategy` `pro_rata` or `highest_rate`) the rows are rewritten from the edited lines then, so `order.postage_tax` stays the sum of the rows.
- `ORDER_BEFORE_EDIT` (a listener that throws stops the edit) and `ORDER_AFTER_EDIT` (after the commit, a failing listener is logged and ignored) carry the order and the edit. The edit is written in the order history as `order_edited` with the lines, quantities, prices and discount that moved.
- A line whose price is forced keeps the price it was written with: the new price goes in `promo_price` and the line is marked `was_in_promo`. The readers of the core that already tell a promotional line from a plain one (totals, taxes, the `REAL_*` fields of the `order_product` loop, invoice, exports, refunds, and now `unitTaxedPrice` of the API) take the forced price; a third-party template that reads the raw `PRICE` fields of the loop without `WAS_IN_PROMO` still shows the original price. A forced line is shown as a promotional line.
- An order edit can e-mail the customer. The automatic actions of an order status (#160) gain a third trigger, `edit` (`OrderStatusActionTrigger::EDIT`): an action declared with it on a status runs once an edit of an order standing in that status is committed, after `ORDER_AFTER_EDIT`. Only e-mail actions (`AbstractEmailAction`) run on it, the others are skipped by the runner and refused by the back office, since stock, invoice numbering and coupons already follow the edited lines. The message receives `order_edit`, what the edit changed (`added`, `removed`, `quantities`, `prices`, `discount`, `postage`, as written in the order history); `OrderEditEvent::getSummary()` and `OrderStatusActionContext::$editSummary` carry it. A failing action is recorded like any other and never undoes the edit. Nothing is sent until an action is configured, so an updated shop behaves as before.
- `OrderEditor::simulate()` runs the checks and the writes of `edit()` and takes them all back, then returns the totals before and after (`OrderEditPreview`; the tax of `OrderTotals` includes the postage). It writes no history and sends neither `ORDER_BEFORE_EDIT` nor `ORDER_AFTER_EDIT`: a listener of a module that refuses an edit refuses it at `edit()` only. It still dispatches `VIRTUAL_PRODUCT_ORDER_HANDLE`, whose listeners must not act outside the database. Inside a transaction opened by the caller it works under a savepoint, the nested rollback of Propel undoing nothing. It holds the row lock of the order until it ends. The order held by the caller is left as stored.
- The right to edit is `admin.order.edit` (`AdminResources::ORDER_EDIT`), distinct from updating orders and granted profile by profile. Existing profiles do not have it until it is granted.
- `Thelia\Model\Order::forgetCachedTotals()` drops the totals the model keeps for the process: they were cached per order for the whole request, so a total read after a write to the lines was the one read before it.
- The totals of an order are kept by the order instance, no longer by the class for the whole process: an export or a worker that reads the totals of thousands of orders keeps none of them once the orders are released (about 0.5 KB an order before). An instance reads its totals again after `reload()`, `addOrderProduct()`, `clearOrderProducts()` and serialization, where it answered the totals read before. `Order::forgetCachedTotals()` makes every instance read its totals again; its order id argument is kept and no longer used.
- Postage is never touched by an edit unless it is asked for: `OrderEdit::$untaxedPostage` gives the new untaxed postage, which the delivery module of the order taxes again on the delivery country (`buildOrderPostage()`), without tax when the billing address was frozen as VAT exempted. The tax breakdown of the postage is rewritten from the cart of the order, or left empty when the shop applies a single rule. A delivery module that cannot say its tax rule is refused (`postage_tax_unknown`); an invalid amount is refused (`invalid_postage`). The old and the new postage are written in the order history. The editor writes nothing in `admin_log`: it has no request, so the screen or command that calls it does.

## Checkout and payment

- An order the discount leaves nothing to pay is paid by the core. A coupon covering the whole order used to send it to the payment module chosen, a card gateway included, to charge 0.00. Before the module is asked (`MODULE_PAY`, at 160), `Thelia\Domain\Payment\Service\OrderWithNothingToPay` reads the total the payment modules read (`ORDER_PAY_GET_TOTAL`, postage and discount included), and when nothing is left the order goes paid through `ORDER_UPDATE_STATUS`, so the stock and the listeners of a paid order follow; `Action\Module::pay()` then leaves the module out. The order keeps the payment module the buyer chose, and the tunnel goes on to the confirmation. A module with a reason to have the payment module called all the same refuses it on `TheliaEvents::ORDER_NOTHING_TO_PAY` (`OrderNothingToPayEvent::refuse()`). An order paid in several parts is left to its parts, as before. The constructor of `Thelia\Action\Module` takes `OrderWithNothingToPay` as its last argument.
- Express payment at the payment step. A payment module that implements `Thelia\Module\ExpressPaymentModuleInterface` next to `PaymentModuleInterface` is listed among the payment methods, and once chosen its own button, a wallet sheet such as Google Pay or Apple Pay, takes the place of the order button. The buyer has gone through the tunnel as usual, so the wallet only pays for the addresses and the carrier already on the cart. The shop owns the two routes the button's script calls, `POST /checkout/express/{moduleCode}/amount` for the grand total the sheet charges (postage and gift wrapping included) and `POST /checkout/express/{moduleCode}/confirm`, which places the order through `CheckoutPlacementService::place()` once the module vouched for the payment and the total matches to the cent; a token signed for the cart and the module guards both. When nothing is placed after the module read its provider's answer, `ExpressPaymentNotPlacedEvent` lets it release the authorization. A module that answers `false` to `isAlsoOfferedAtCheckout()` is refused by the ordinary placement, in the front and through the API. The setting `express_payment_zones`, empty by default and added by `3.4.0.sql`, turns it on with `checkout`, so an updated shop shows nothing new. `GET /api/front/payment/express-buttons?zone=checkout` lists the buttons for a decoupled front. See `docs/express-payment.md`.

## Product bundles

- Product bundles: a product with `is_bundle` is sold as one cart line and one priced order line while its stock, its parcel and its weight are the ones of its components. A bundle keeps one technical sale element whose stock is ignored and holds components in the new `product_bundle_item` table, each a sale element of another product with a quantity, optional bounds and a `required` flag. A bundle holds no bundle, a sale element appears once in a bundle, and the model refuses a second sale element for a bundle whoever writes it (422 on `POST /api/admin/product_sale_elements`). Components are managed through `/api/admin/product_bundle_items` (right `product`), read through `/api/front/product_bundle_items` (sellable components of an online bundle only), and the back-office events `PRODUCT_BUNDLE_ITEM_ADD`, `_UPDATE`, `_DELETE` and `_UPDATE_POSITION`, all written by `BundleCompositionService`. `Product` gains `isBundle`, `bundlePriceMode`, `bundleDiscount` and `bundleDiscountType`; deleting a component sale element sets the line to NULL and the bundle with a required one becomes unsellable. An item keeps its sale element (422 to change it: delete it and add another), refusals of a composition are translated messages, and component stock is locked in ascending sale element id at the order, the cancellation, the adjustment and the return.
- Two price modes: `fixed` takes the price of the sale element of the bundle, `computed` the sum of the kept components less a discount in percent or in an amount (expressed in the default currency). With a 10 % discount on a 600 selection the price is 540, 550 with an amount of 50. The computed price enters `EffectivePriceResolver` (`EffectivePrice::$untaxedPrice`, source `bundle`, merged by `EffectivePrice::settle()`), so the loops, the API, the quick order, the cart and the order read one price; catalog rules and sales do not stack on a computed bundle. The availability is `min(floor(stock / quantity))` over the kept components, served in place of the quantity of the sale element of the bundle in the loops and the front API.
- The cart line stores the choice in `cart_item.bundle_composition` (canonical JSON `[{"bundleItemId":12,"quantity":"1"}]`, NULL elsewhere), which tells lines of the same bundle apart and is copied by `Cart::duplicate`; a product that becomes or stops being a bundle loses its cart lines on every path (`Product::postSave`), and `CartItem` refuses a line whose composition does not fit its product when it is inserted or moved. `POST /api/front/cart_items` takes `bundleComposition`; the addition refuses an out-of-bounds quantity, a missing required component, a component that is not sellable or hidden from the visitor, and a quantity the components cannot supply. `attr('cart', 'cart_items')` adds `bundle_components` and the `cart` loop `STOCK` follows the components.
- The order writes the bundle as a line of `order_product.line_type = 'bundle'` and each component as a `bundle_component` line with `parent` set to the bundle line, a price and a tax of 0; the tax is the rule of the bundle product, so a bundle of components at different rates is taxed at the rate of the bundle. The checkout checks the demand of the plain lines and the components together and decrements every component under the usual guard; the sale element of the bundle never moves. Components are shipped, a pack of the cart the catalogue no longer holds is refused at the cart step (`bundle-line-not-orderable`), returned through their bundle line (a component alone is refused) and restocked in proportion. `OrderProduct` gains `isBundleLine()`, `isBundleComponentLine()`, `isShippableLine()` and `movesStockOfItsOwn()`, and the front order read exposes `parent`. The weight is the one of the bundle sale element when above 0, the sum of the components otherwise (the default composition for a pack a coupon offers).
- The page of a bundle is shared like the page of a product: `/api/front/product_bundle_items` joins `SharedCacheKeyCollector::READABLE_PREFIXES`, a change of any product purges the `product_bundle_items` key, and the save or the delete of a `product_bundle_item` line (Propel `POST_SAVE`/`POST_DELETE`, so the admin API, the back office, the clone and the modules alike) purges the bundle product, which as for any product also purges every `product_bundle_items` page.
- A shop without bundle runs the queries it ran before: `catalog_has_bundles` (0, 1 or 2) lives in the configuration cache, costs no query to read and is kept up to date by `Thelia\Model\Product`. Known limits: SQL sorts and filters on price or stock read the sale element of the bundle, a reorder from a purchase list takes the default composition, and the displayed availability ignores a component reserved to a customer group, and a computed bundle takes the national price of its components even in a sale unit with its own prices. See `docs/bundle.md`.
## Stock: reservation, preorder and low stock threshold

- `product_sale_elements.quantity` stays the physical stock; what can be sold is computed beside it by `Thelia\Domain\Catalog\Stock\SellableStock`: the physical stock, plus what the sale element may sell below zero, less what the other carts hold. The cart, the order, the quick order, the loops, the availability facet and the front API all read it, so a product page, a product card, the cart and the API show the same number. `Thelia\Domain\Catalog\Stock\PreorderRule` is the one rule that tells a preorder apart.
- Selling at zero stock is set per sale element by `out_of_stock_policy`: `0` refuses the sale (the default, as before), `1` sells without limit, `2` sells up to `preorder_limit` units below zero (with a limit of 10 and a stock of 0, the 11th unit is refused). `restock_date` is the date the merchant expects new stock. An order line sold above the physical stock is flagged `order_product.is_preorder` and keeps the restock date of that moment in `order_product.restock_date`; the order confirmation and notification e-mails print it, and the back-office order list flags an order that holds such a line. The front API publishes `availableQuantity` (left out when unlimited), `isPreorder`, `outOfStockPolicy` and `restockDate` on the sale elements of a product, in the listings too, and `preorderLimit` on the product read; the `product_sale_elements` loop outputs `OUT_OF_STOCK_POLICY`, `PREORDER_LIMIT` and `RESTOCK_DATE`, the `order_product` loop `IS_PREORDER` and `RESTOCK_DATE`. `psesByProduct()` of the data access gains the same keys.
- Stock reservation, off by default (`stock_reservation_enabled` = 0): a shop that does not turn it on runs as before. Turned on, the lines of a cart hold their stock until `cart_item.reserved_until`, `stock_reservation_duration` minutes (15 by default) after the last step of the checkout (`stock_reservation_scope` = `checkout`, the default) or after each change of the cart too (`cart`). A held unit cannot be sold to another cart; a reservation past its time is never counted, whether or not the purge ran. `stock:reservation:purge` clears the past ones, scheduled every 10 minutes (`THELIA_SCHEDULE_STOCK_RESERVATION_PURGE`). The checkout steps and the order lock the stock rows of the cart by primary key before reading the reservations, so two payments of the last held unit end with one order and an explicit refusal (409 on the front API). `CheckoutFacade::holdStock()` holds the stock of a cart; a theme calls it when the buyer enters the checkout.
- The low stock threshold is a setting, `low_stock_threshold` (5 by default), that `product_sale_elements.low_stock_threshold` overrides per sale element. A stock change made by an order, a change of order status (the `adjust_stock` action included), the back-office edit of a combination, `PSEFacade` or a `PUT`/`PATCH` of `/api/admin/product_sale_elements` dispatches `TheliaEvents::PRODUCT_SALE_ELEMENTS_STOCK_CHANGED` (`StockLevelChangedEvent`) once its transaction is committed; inside a transaction of the caller it waits for the end of the request, the command or the message, is never sent when that transaction is rolled back, and carries the stock read back. Imports, returns, the own stock of a sale unit and the sale elements written inside a product through the API dispatch nothing yet; crossing the threshold dispatches `TheliaEvents::PRODUCT_SALE_ELEMENTS_LOW_STOCK_REACHED` (`LowStockReachedEvent`), on which the shop mails the `low_stock_alert` message to its notification addresses and a module can plug a restocking. The message is rendered from the active e-mail template: a shop on a template of its own adds `low_stock_alert.html.twig` and `low_stock_alert.txt.twig` to it, and until then the alert is logged ("Parser for template low_stock_alert not found") and not sent; the order is never affected. A shop whose StockAlert module also mails the shop owner under a threshold of its own gets both mails: keep one of the two. The back-office dashboard lists the sale elements under their own threshold. The back office edits the policy, the limit, the restock date and the threshold on the combinations of a product, and the reservation settings and the default threshold on the store settings.
- Reservation events: `TheliaEvents::STOCK_RESERVED` (`thelia.pse.stock_reserved`) and `STOCK_RELEASED` (`thelia.pse.stock_released`), one `StockReservedEvent` / `StockReleasedEvent` per cart (cart id, lines with cart item id, sale element id, quantity), dispatched once the change is committed, never on a rollback. A line is told reserved once and released once: an extension of its hold tells nothing; a change of the quantity of a held line tells the old quantity released, then the new one reserved (2 then 5: released 2, reserved 5). A line is released when it is deleted, its cart emptied, purged, replaced at login (`Cart::duplicate()`) or ordered, when a free product line is taken back, when a hidden line is removed, and when `stock:reservation:purge` clears its date. The quantity told is kept in `cart_item.reserved_quantity`, so a release tells what was told even when a module changed the quantity in between. So does a line that goes with its product, its sale element or its customer, or whose product becomes a pack or stops being one; a line held before the reservation (or the stock check) was turned off is still released, and told, when it goes (`stock_reservation_has_held` remembers that a shop ever held a line, so a shop that never reserved reads nothing). The demo import releases lines without an event. A listener that fails is logged and stops nothing.
- Holds are capped per cart (60 an hour) and per client address (300 an hour), tunable with `THELIA_STOCK_RESERVATION_RATE_LIMIT_PER_CART` and `THELIA_STOCK_RESERVATION_RATE_LIMIT_PER_CLIENT`; no address cap in CLI. Only a hold that reserves a new line spends the budget: extending or changing lines already held is free. A line stays held at most four reservation durations from its first hold (`cart_item.reserved_since`): past that, holding it again no longer pushes its date back, and once released a new hold spends the budget again. A line whose date ran out keeps its first hold when it is held again, and a hold past the bound dates it now, never later: holding again at each expiry does not restart the bound. A line left untouched for two reservation durations is held as a new one, without waiting for the purge: it starts a new bound and spends the budget, its old hold told released and the new one reserved. Over the budget, the checkout API and express checkout answer 429 with `Retry-After`; a cart change keeps the lines it could not hold unreserved and logs a warning; Flexy shows the delay at the step, never an error page. A line that is out of stock is refused as before, never as a rate limit.
- The low stock signals (`PRODUCT_SALE_ELEMENTS_STOCK_CHANGED`, `PRODUCT_SALE_ELEMENTS_LOW_STOCK_REACHED`) are also dispatched by the stock import (once, at the end of the import), by the reception of an order return, and by a `PUT`/`PATCH` of `/api/admin/products/{id}` that changes the stock of its sale elements (a `POST` tells nothing). The own stock of a sale unit has no threshold and dispatches no low stock signal.
- Back office: the combinations tab shows under the physical stock the sellable quantity ("unlimited" when the sale element sells without limit; nothing for a bundle) with, on hover, the quantity held by carts, the number of carts and the nearest expiry, read in one query by `Thelia\Domain\Catalog\Stock\ReservationDetailReader`. The order list filters on preorder lines (with, without). A preorder follow-up screen (`/admin/preorders`, `admin.product` view right, Catalog menu) lists the sale elements below zero that sell below zero, with the quantity to order (stock 3, orders of 2, 4 and 2: 5 to order), the open orders concerned and the restock date, sorted by restock date then shortage, 25 per page. The own stock of sale units is not counted there.
- `setup/update/sql/3.4.0.sql` adds the columns (`cart_item.reserved_quantity` included), the indexes `idx_cart_item_pse_reserved_until` and `idx_cart_item_reserved_until`, the four settings and the `low_stock_alert` message.

## Catalog

- Quantity rules and unit of measure of a combination. `product_sale_elements` gains `min_quantity` and `quantity_step` (DECIMAL, 1 by default), `quantity_decimals` (0 to 3, 0 by default: sold by the piece; more: sold by measure), and `unit_quantity`, `reference_unit_quantity` and `unit_code` (null by default), which say what one unit sold contains for a reference price such as a price per litre. The defaults are the behaviour every combination had, so nothing changes for a shop until a combination is given rules. `order_product` gains `unit_code` and `quantity_decimals`, to freeze the unit sold on the order line. `Thelia\Domain\Catalog\Quantity\UnitCode` lists the units (`pc`, `kg`, `g`, `l`, `ml`, `m`, `cm`, `m2`, `m3`) with their symbol and translated name, and `QuantityRule::fromProductSaleElements()` reads the rules of a loaded combination without a query, refusing a rule that cannot decide a quantity (`InvalidQuantityRuleException`). The rules are written through `PSEUpdateDTO::$quantityRule` and `ProductSaleElementUpdateEvent::setQuantityRule()` (null leaves them as they are) and through the API, where `/api/admin/product_sale_elements` and the combinations of `/api/admin/products` write `minQuantity`, `quantityStep`, `quantityDecimals`, `unitQuantity`, `referenceUnitQuantity` and `unitCode`, a step or a minimum that is not positive, more than 3 decimals, a step or a minimum with more decimals than `quantityDecimals`, a unit quantity that is not positive and an unknown unit code answering 422, and the front API reads them. `FixtureFactory::productSaleElement()` takes the same names as overrides.
- `Thelia\Domain\Catalog\Quantity\QuantityPolicy` decides a quantity against the rules of its combination, without a query or a session, comparing quantities as whole numbers of the smallest decimal sold. `assertAcceptable()` returns the quantity or throws `QuantityRefusedException`, whose translated message gives the smallest quantity or the valid ones ("Sold by 6: 6, 12, 18…"), for the paths where the buyer can change the quantity. `normalize()` returns a `QuantityDecision` that brings a line read back to the valid multiple below it, or removes it (`removesTheLine()`) when that multiple is below the smallest quantity sold, with the reason (`QuantityAdjustment`) and a translated `message()`. Both throw `NotPositiveQuantityException` for zero or less. `parse()` reads "1,25" as well as "1.25" and refuses (`UnreadableQuantityException`) an input that could be read two ways, such as "1.250" on a combination sold with fewer than three decimals. `ReferenceUnitPriceCalculator::compute()` brings the price a page shows to the reference unit of the combination (9.99 for 75 cl gives 13.32 per litre), and `QuantityFormatter::format()` writes a quantity with its decimals in the language asked for, and with its unit only when the combination is sold by measure ("1,25 kg" in French, but "1" for a bottle of 0.75 l sold by the piece), for the themes to call from their own `format_quantity` Twig filter; `formatMeasure()` always writes the unit, for a content or the reference unit of a price ("100 g"). Nothing calls the policy yet: the cart, the API and the imports will.
- A cart line carries the decimals of a combination sold by measure. `CartItemAddDTO` and `CartItemUpdateQuantityDTO` take a float quantity (an int still goes in), and `CartEvent` keeps it as it is, where it cut it to a whole number. `POST` and `PUT /api/front/cart_items` judge the quantity by the rules of the combination: 7 on a combination sold by 6 answers 422 with the valid quantities ("Sold by 6: 6, 12, 18…"), 1.25 on a combination sold to the hundredth is taken, 1.5 on a combination sold by the piece answers 422, and zero or less still answers 422.
- The quantity rules of a combination hold on every cart write. Where the buyer asks for a quantity, the cart refuses one off the rules: `Action\Cart::addItem()` (judged on what the line will hold once the addition joins it) and `changeItem()` throw `Thelia\Domain\Cart\Exception\CartQuantityRefusedException`, an `InvalidCartException` whose message gives the valid quantities, so every caller (the `CartAdd` form, which also reports it as an error of its `quantity` field, `CartFacade`, the front API, a theme) gets the same refusal. Where a cart is read back, nothing is refused: `Thelia\Domain\Cart\Service\CartQuantityReconciler` brings a line off the rules down to the valid quantity below it, or removes it when even that is below the smallest quantity sold, and dispatches `TheliaEvents::CART_ITEM_QUANTITY_ADJUSTED` (`CartItemQuantityAdjustedEvent`, with the `QuantityDecision` and a translated message). It runs on a cart restored from its cookie or duplicated at sign-in, on a quantity cut to the stock of another sale unit, and in the cart step of the checkout, which then refuses the order once with `CartQuantitiesAdjustedException` (code `cart-quantities-adjusted`) so that the buyer sees the new quantities before paying. The lines a promotion offers are held to no rule, and neither is the gift of a free product coupon (`CartEvent::setOfferedByAPromotion()`). An amount per article (products, categories, attribute values) comes off once from a line sold by measure and off every unit of a line sold by the piece, as before. The quick order and the purchase lists refuse a line off the rules (`quantity_refused`, with the message in `refusalReason`) and a combination sold by measure, to be ordered from its product page.
- An order keeps the quantities of a combination sold by measure. The order line freezes the unit and the decimals of the combination when the order is placed (`order_product.unit_code` and `quantity_decimals`, like `mpn`), read by the `order_product` loop (`UNIT_CODE`, `QUANTITY_DECIMALS`: empty and 0 on a line placed before) and by the API order lines (`unitCode`, `quantityDecimals`, read only), for the documents to write "1,25 kg" with `QuantityFormatter` once the combination is sold otherwise. `Order::getTotalAmount()` charges in cents, as the cart rounds its totals: 1.25 kg at 14.82 is charged 18.53 with 3.09 of tax, where the order stated 18.525; the order export states the same rounded totals, and the order line export writes the quantity with its decimals and a new `unit` column. The stock moves on the thousandth (`StockDecrementer`): the single precision column kept 0.7 as 0.69999998, which refused the last 0.7 kg in stock and let ten orders of 10 g taken from 10 tonnes leave 9999.902 kg. A stock written by the stock import, the back office (`ProductSaleElementUpdateEvent`, `PSEFacade::update()`, `updateStock()`, `increaseStock()`, `decreaseStock()`), the generation of combinations or `PATCH /api/admin/product_sale_elements` holds the decimals of its combination, judged by `QuantityPolicy::assertStockFits()`: 12.5 of a combination sold by the piece is refused with the reason (an import refuses the row, the API answers 422 on `quantity`), and neither the minimum nor the step of a cart line apply to a stock. The back office and `PATCH /api/admin/product_sale_elements` judge a stock only when the write changes it: a combination holding 37.75 can be sold by the piece from then on, while a stock typed at 37.5 in the same write is refused. A cloned combination keeps the quantity rules of its original. `/api/admin/cart_items` does not write the quantity of a line, which only the front API writes, through the rules.
- Quantities and stocks are stored in double precision. `product_sale_elements.quantity`, `cart_item.quantity`, `order_product.quantity`, `order_return_line.quantity` and `quantity_received`, and `order_shipment_item.quantity` are `DOUBLE` columns, where they were single precision `FLOAT`s that gave six significant digits back: a stock or a line of 1234.567 kg was read as 1234.57 by the models, the loops and the API. The getters and setters stay `float`. The `3.4.0.sql` update script converts the columns and brings each converted value back to the seven significant digits a `FLOAT` held, never past the thousandth (0.7 stays 0.7 instead of becoming 0.699999988079071); it leaves a column already in `DOUBLE` alone. A module that reads these columns in SQL gets the double precision value. The quantities of the stock feature (`product_sale_elements.preorder_limit` and `low_stock_threshold`, `cart_item.reserved_quantity`) are `DOUBLE` too. What may still be sold (`SellableStock`), the preorder rule (`PreorderRule`), the stock check of a cart line and the availability facet count on the millionth a quantity is stored to: 0.7 kg less 0.4 kg held by other carts leaves 0.3 kg to a buyer, and 0.1 kg then 0.2 kg added to a line make 0.3 kg. `PreorderRule::nextUnitIsPreorder()` (the `isPreorder` of the front API) is true once nothing physical is left, as the facet reads it: unchanged for a stock sold by the piece, but 0.5 kg left of a product sold by measure is no longer shown on preorder. A held line that the quantity rules remove (a cart read back, a switch of sale unit) is told released by `STOCK_RELEASED`; `CartQuantityReconciler` takes a last optional `?StockReservationService`. The order editor refuses a quantity with more decimals than the line was sold with (`order_product.quantity_decimals`; the combination's for an added line) with `OrderEditRefusal::InvalidQuantity`, the refusal of a quantity that is not a number above zero: 2.5 of a line sold by the piece, 1.2345 kg of a line sold to the hundredth. The minimum and the step of the combination are not applied to an edit. An edited postage is split over the tax rules on the line totals the order charges (`OrderProduct::getLineTotals()`), and rounded with `MoneyRounding::toTheCent()`. The `low_stock_alert` message receives `quantity_decimals` and `unit_code`, for the template to write the stock left with its unit.
- Flexy sells by the rules of a combination. The product sheet starts at the smallest quantity sold, offers a lot as a list (6, 12, 18…), steps a quantity sold by measure by its step with its decimals and its unit, puts the add-to-cart under the field of such a quantity, and shows the price per reference unit, promotion included, on the sheet and on the product card ("13,32 € / l"). The cart moves a line by its step and takes a typed "1,5" as well as "1.5"; the cart, the checkout, the account and the shipments write a quantity with its decimals, and with its unit when it is sold by measure (`format_quantity` filter of the theme, from `QuantityFormatter`), and the number of articles becomes the number of lines once a line is sold by measure. The cart page and the identification page bring the lines of a cart read again to their rules for a visitor the shop does not know, and the cart and the checkout tell the shopper which lines were adjusted. From the Flexy release that follows this one.
- The return document writes the quantity of a line as it was sold. The context `OrderReturnPdfService` hands to `order_return.html.twig` gains `quantity_decimals` and `unit_code` on each entry of `lines`, read from the order line the return refers to (0 and null on a line placed before), for the template to write "1,25 kg" with its `format_quantity` filter.
- The core declares the `format_quantity` Twig filter (`Thelia\Domain\Catalog\Quantity\Twig\QuantityExtension`, same arguments as the one of the themes: `quantity|format_quantity(decimals, unitCode, locale)`, the locale of the current request when none is given), so the e-mail and PDF templates, which depend on the core only, no longer fail with "Unknown filter" when the back-office theme is not up to date. A theme that declares its own filter keeps it: Twig uses the last one registered.
## Subscriptions

- Subscriptions with recurring billing (#211). A merchant sells a product by subscription through **plans** (`subscription_plan`, with a title per language and one price per currency, `subscription_plan_price`): the period an installment pays for (`week`, `month`, `quarter`, `year` times `period_count`), a trial in days, an optional number of installments (`installment_count`, none: until cancelled), an optional commitment (`commitment_count`: the installments owed even if the customer cancels), whether the customer may pause (`pausable`) and whether the plan is shown (`visible`). The first order goes through the checkout as usual; each installment that follows is an ordinary order, billed without the customer. The shop keeps the calendar, the retries and the states: a subscription is `trial`, `active`, `payment_failed`, `suspended`, `paused`, `cancelled` (served until its paid period or its commitment ends) or `ended`, every change goes through `SubscriptionStateMachine` and leaves a line in `subscription_history` with who did it (customer, admin or system). The plan is copied onto the subscription when it is taken (price, currency, period, commitment): editing or deleting a plan changes nothing for a running subscription. One subscription is one sale element, a quantity and a plan.
- Cart and checkout. `CartItemAddDTO` and `CartEvent` carry an optional `subscriptionPlanId`, stored on `cart_item.subscription_plan_id`. `SubscriptionCartGuard` (on `CART_ADDITEM`) refuses, with `SubscriptionCartRefusedException` (an `InvalidCartException`, 422 on the front API, translated message), a plan line in a cart that holds anything else, any other line in a cart that holds a plan line, a second plan line, a plan that is not visible or not the product's, and a visitor who is not a signed-in customer. A plan line is priced by `SubscriptionPlanPricing` in the currency of the cart, or at 0 while the plan has a trial (`CartLinePricer`: the prices of the catalog, of the groups and of the rules do not apply to it, so `CartPriceGuard` does not refuse it as stale). Only a payment module that implements `RecurringPaymentModuleInterface` and answers `supportsRecurringCharges()` is offered for such a cart, FreeOrder included (`SubscriptionPaymentOptionsListener` on `MODULE_PAYMENT_IS_VALID`, which `CartGuard::checkValidPayment()` and the payment options share); `CheckoutPaymentService::payAndReturnOutcome()` refuses a guest (`GuestCheckoutNotAllowedException`) and any other module (`InvalidPaymentException`), whatever path places the order. When the order turns paid (`ORDER_UPDATE_STATUS`), `SubscriptionActivationListener` creates the subscription from the plan line of the cart of the order, once (an order that already is the initial order of a subscription, or an installment order, creates nothing). The method installments are charged to is the stored method chosen on the cart; failing that, the most recent method of the customer that the payment module of the order registered from the moment the order was placed; failing that none, and the first charge fails until the customer gives one.
- Currency of the cart. When the visitor picks another currency, the plan line of the cart is priced again at the price of the plan in that currency (the price typed for it, or the price in the default currency at the rate of the currency, as `SubscriptionPlanPricing` reads it), with no pricing feature to turn on. A plan with no price in either currency leaves the line at the price it holds, as a sale element nothing prices does.
- Payment module contract. A module implements `Thelia\Module\RecurringPaymentModuleInterface`, which extends `PaymentModuleWithStoredMethodsInterface`: `supportsRecurringCharges()` (can it charge right now) and `chargeOffSession(Order $order, CustomerPaymentMethod $method, string $idempotencyKey): RecurringChargeResult`. The call is made outside any request and any database transaction, once per attempt; the idempotency key is the same for every attempt of the same installment and should be passed to the provider so that a charge retried after a timeout is not taken twice. The answer is one of four outcomes: `RecurringChargeResult::paid($transactionRef)` (the shop turns the order paid), `declined($reason)`, `actionRequired($reason)` (the issuer asks for an authentication the customer must do: treated as a decline) and `retryable($reason)` (the provider could not be reached: tried again an hour later, without counting as a failed attempt). A module never changes the status of an installment order nor sends anything to a browser, and answers `retryable()` rather than throwing. The reason is for the merchant and the logs, never a token nor a card number. The order of the checkout (the first one) must leave a stored method behind (`CustomerPaymentMethodService::register()`) even when it costs nothing because of a trial: the module then registers the method at an amount of zero and turns that order paid itself, as FreeOrder does, since nothing is charged and no notification will follow. `tests/Support/Payment/RecurringTestPaymentModule` is the reference implementation, with the four outcomes. Known limit: no module of the core implements it; the PayZen implementation is a follow-up.
- Billing. `subscription:bill-due` bills what is due, one message `BillSubscriptionInstallment` per subscription on the `async` queue (run in place without a worker); it is a recurring task of `TheliaSchedule`, every 15 minutes by default (`THELIA_SCHEDULE_SUBSCRIPTION_BILLING`, empty to leave it to a crontab). An installment is at most one order, whatever the retries: its row in `subscription_order` has a unique key on (subscription, installment number), and a declined charge is tried again on the same order. A declined charge is tried again every `subscription_retry_interval_days` days (2 by default), up to `subscription_retry_attempts` charges (3 by default); then the subscription is `suspended`, the order of the installment is cancelled and its stock goes back. The customer gives another method (`SubscriptionLifecycle::changePaymentMethod()`) or the shop reactivates the subscription (`reactivate()`): the installment is charged again at once, on a new order. Paid after a suspension, or once the period it was due for is over, it starts a new period on the day of the payment, anchored on that day: the months of the suspension are neither charged nor placed as orders.
- Gestures. What a customer or an administrator may do in each state is one rule, `Thelia\Domain\Subscription\Enum\SubscriptionAction::allowedIn()` (`SubscriptionLifecycle::allowedActions()` for a subscription): pause an active subscription whose plan allows it, resume a paused one only, reactivate a suspended or payment-failed one, cancel what the state machine lets become cancelled, change the method of any subscription still billed but a cancelled one. `SubscriptionLifecycle` refuses anything else with `SubscriptionActionRefusedException`, and the themes offer what the rule lists. `SubscriptionFactory::firstBillingDateOf($plan)` gives the date the first installment billed by the shop will be due, the one `fromInitialOrder()` writes, for a theme to tell the buyer before they pay.
- Messages. `subscription_payment_failed` (to the customer, when a charge is declined or needs an authentication and the subscription goes on retrying, not when the provider could not be reached), `subscription_suspended` (to the customer and to the notification addresses of the shop, variable `recipient`: `customer` or `shop`, each with its own subject) and `subscription_cancelled` (to the customer, not when the system cancels, as when the customer data is erased), in the language of the subscription, rendered from the active e-mail template: a shop on a template of its own adds `subscription_payment_failed`, `subscription_suspended` and `subscription_cancelled` as `.html.twig` and `.txt.twig` files, and until then the mail is logged and not sent; billing is never affected. Variables of the three: `subscription_id`, `subscription_ref`, `subscription_status`, `customer_id`, `product_title`, `quantity`, `unit_price`, `currency_code`, `period_unit`, `period_count`, `payment_method_label`, `next_billing_date`, `current_period_end_date`, `cancel_at_date`, plus `order_id` and `order_ref` when the installment has an order; `installment_number`, `failure_count`, `failure_kind` (`declined` or `action_required`) and `retry_date` for the failure; `failure_count` and `recipient` for the suspension; `actor_type` for the cancellation.
- API. `GET /api/front/account/subscriptions` and `/{id}` (own subscriptions only: another customer's id answers 404, a guest, an administrator or no token reads none) with the installments on the detail, `POST /api/front/account/subscriptions/{id}/cancel`, `/pause`, `/resume` and `/payment_method` (`{"paymentMethod": "/api/front/account/payment_methods/12"}`, one of the customer's own methods), `409` for what the state refuses; the payment method is shown by its label only. `GET /api/admin/subscriptions` (filter `status`, `customer.id`), and the plans: `/api/admin/subscription_plans` (create, update, delete; `prices` lists the price per currency and replaces them when sent) and `GET /api/front/subscription_plans?product.id=12` (visible plans of an online product the visitor may see, private drops, categories closed to a group and module rules included, with the price of one installment in the currency being browsed, left out when the product shows no price to the visitor). The administration right is `admin.subscription` (`AdminResources::SUBSCRIPTION`), granted profile by profile: existing profiles do not have it until it is granted.
- Personal data. The export of a customer gains a `subscriptions` section (`CustomerPersonalDataExporter::CORE_SECTION_NAMES`): the values of each subscription, its installments with the reference of their order, its history and the label of its method, never the token. The anonymization of a customer cancels and ends their running subscriptions through the state machine (actor `system`), with nothing left to bill, and leaves the orders they emitted as they are; a customer who has orders (every subscriber has) cannot be deleted, so the cascade of the foreign keys of the subscription tables only concerns a customer without any.
- Known limits: no proration when a plan changes, no usage-based tiers, no deferred revenue, one subscription per cart and alone in it, a customer who is not signed in cannot subscribe, and the unpaid order of an installment of a customer who is erased is left as it is.
- Back office (`default-twig`). A "Subscriptions" entry (`admin.subscription`, view right) opens the list, filterable by state, plan, next billing date and a search on the reference and the customer's name or e-mail, with the counters of the active and payment-failed subscriptions as shortcuts. The detail (`/admin/subscriptions/{id}`) shows the terms frozen on the subscription, the payment method by its label only, the dates, the history with who made each change and the installments, 12 per page, each with a link to its order. With the update right the merchant cancels, pauses (when the plan allows it), resumes or reactivates (suspended or payment failed) a subscription: each gesture is a POST with its token and a confirmation, goes through `SubscriptionLifecycle` as an administrator, and a refusal of the state machine comes back as a message. The product sheet gains a "Subscription plans" tab, with the product right: title per language, price per currency (the default currency is required), period, trial, installments, commitment, pausable, online, position. The dashboard shows the monthly recurring revenue (active and payment-failed subscriptions, in the default currency) and the customer sheet lists the subscriptions of the customer. On a core without the subscriptions none of this appears and the routes answer 404.
- Flexy. The product sheet offers the visible plans of a product next to the one-time purchase (period, price of one installment as the group of the visitor reads prices, trial, commitment; a visitor who is not signed in sees them with an invitation to sign in; none on a product whose price is on request), the cart line of a plan states its period and, with a trial, the date of the first installment as billing will write it (`SubscriptionFactory::firstBillingDateOf()`), and the payment step reminds the next installments. The customer account gains "My subscriptions" (`/account/subscriptions`): list, detail with the installments and their orders, the gestures the state allows (`SubscriptionAction`): pause, resume, cancellation confirmed with the date it takes effect, and change of the payment method among the customer's own; every page answers `no-store`. On a core without the subscriptions the theme is unchanged and these routes answer 404.
- E-mail template (`default`): `subscription_payment_failed`, `subscription_suspended` (with a version for the shop that links to the subscription in the back office) and `subscription_cancelled`, as `.html.twig` and `.txt.twig`, in English and French; the customer mails link to `/account/subscriptions`.

## Promotions

- A promotion carries a priority, a request to stop the evaluation and a list of promotions it does not combine with. The promotions of a cart are evaluated by increasing priority, then, at equal priority, the automatic promotions before the codes, then by increasing identifier, whatever the order the buyer typed the codes in. A promotion excluded by one already kept is set aside when its conditions are met, a promotion that asks to stop leaves the following ones unevaluated, and neither consumes its usage. The exclusions are written in both directions: declaring A incompatible with B makes B incompatible with A. The free shipping follows the same selection as the discount, and the selection is computed once per cart state. Every existing promotion gets the priority 0 and no exclusion, and a promotion that is not cumulative applies alone: it is set aside when a promotion is already kept, and stops the evaluation otherwise. A cart with no code or a single code and any automatic promotions keeps its discount while none of them has a priority, a stop or an exclusion; a cart that held several codes, one of them not cumulative, no longer depends on the order they were typed in. Saving the exclusions locks the promotions they touch, and a concurrent edit that still collides is refused instead of failing. The priority is not readable nor sortable from the front API. `setup/update/sql/3.4.0.sql` adds the columns `coupon.priority` and `coupon.stop_processing` and the table `coupon_exclusion`.
- The promotion screen of the back office offers one choice instead of the cumulative checkbox (combines with the others, stops the following ones, applies alone), the priority, and the incompatible promotions in a filterable list. The list of promotions shows and sorts the priority.
- The cart summary of Flexy names a code the buyer typed that was set aside, and the promotion applied in its place. An automatic promotion set aside is never shown. The cart attribute `excluded_promotions` gives these codes to a theme.

## Payment

- A payment journal on every order. `order_payment_transaction` keeps one line per money movement — authorization, capture, refund, void — with its amount, currency, outcome (pending, succeeded, failed), the reference the provider gave it, the provider's error code and message when it failed, who did it (the module, an administrator or the shop) and when. Lines are only ever added; a pending line is settled once with its answer. `Thelia\Domain\Payment\Service\PaymentTransactionRecorder` writes them (`recordAuthorization()`, `recordCapture()`, `recordRefund()`, `recordVoid()`, `settle()`, `attachReference()`), every check under a lock of the order's journal (`PaymentJournalLock`, on the new shared `Thelia\Domain\Order\Service\OrderLock`): a capture never exceeds what the authorization holds, nor a refund what was taken, once the movements still waiting for the provider's answer are counted as done. An authorization is recorded with its provider reference, and so is the outcome of a capture or a refund a module reports (`MissingProviderReferenceException`); only the capture the shop writes for a module that keeps no journal goes without one. A movement reported again is answered with the line already written and announced again, so a notification that failed half way heals on replay; a notification whose reference the journal does not know settles the single pending line of that movement and amount still waiting for one, as a call that timed out leaves; a reference the journal holds with another outcome or amount is refused (`ConflictingPaymentReferenceException`). `PaymentTransactionTotalsReader` adds the journal up in one query, pending lines apart. Each write raises `ORDER_PAYMENT_TRANSACTION_RECORDED`, possibly twice for the same line, once the journal lock is released and with the order read afresh; a listener that fails surfaces as `PaymentAnnouncementFailedException`, carrying the line, which stays written. A line settled again with the same outcome is answered as it is. A void the journal knows is answered with its own amount. `order.transaction_ref` is untouched. See `docs/payment-transactions.md`.
- The core calls a payment module about an order (`supportsDeferredCapture()`, `capture()`, `voidAuthorization()`, `capturesOnce()`, `cancelsOrderOnRelease()`, `managesOrderStatus()`, `manageStockOnCreation()`) with the configuration of the sale unit the order was placed on (`PaymentModuleLocator::forOrder()`), from the back office and the admin API as from the checkout; the journal lines a capture or a release writes, and the status change they trigger, are announced with that configuration too, as is the line a merchant records by hand.
- A payment module may separate the authorization from the capture by implementing `Thelia\Module\PaymentModuleWithCaptureInterface` (`supportsDeferredCapture()`, `capture()`, `voidAuthorization()`), optional so that every published module keeps working untouched. `Thelia\Domain\Payment\Service\PaymentCaptureService`, reached through the `ORDER_PAYMENT_CAPTURE` event, captures all or part of what the authorization holds: under the journal lock it refuses an amount that is not positive, has more decimals than the order currency or exceeds the remainder, and the same amount asked again within a minute (`DuplicateCaptureException`), then writes the line as pending, calls the module outside the lock and settles the line. A module refusing with a `PaymentRefusedException` leaves a failed line; any other exception leaves it pending, the outcome being unknown, with the technical message in the log only, and reaches the caller as a `PaymentProviderUnreachableException`. Once the provider has answered, a listener that breaks or a journal busy past the wait no longer reports the capture as failed: the line keeps the answer, or waits for the notification. A succeeded authorization moves an unpaid order to the new `awaiting_capture` status, a custom status equivalent to `not_paid` seeded at install and by `3.4.0.sql`; once the authorization holds nothing more and nothing waits for an answer, the order is `paid` if anything was taken, `not_paid` if all was released. A move the transition graph refuses is logged, never thrown at the provider's notification. Cancelling an order releases what its authorization still holds, and an authorization confirmed after the cancellation is released as soon as it is recorded; an administrator cancels such an order only with the capture right, and the order sheet and the order list of the back office offer the cancellation only with it. An order on hold for capture keeps its stock as the placement left it. `Order::isPaymentSecured()` tells the checkout that an authorized order, or one whose authorization awaits its answer, is not waiting for a payment; a cancelled order never is.
- A payment module that moves the order status itself, from its own configuration, implements the optional `Thelia\Module\PaymentModuleManagingOrderStatusInterface`: the core then leaves the status of its orders alone. An authorization that lapsed at the provider is recorded with `PaymentTransactionRecorder::recordExpiry()`, a void of what it still held annotated `expired`; the back office reads it as an expired authorization.
- Two more optional capabilities of a payment module. `Thelia\Module\PaymentModuleCapturingOnceInterface` (`capturesOnce()`): its provider takes a single capture per authorization, so once one is asked the back office, the admin API (`remainingToCapture`) and `PaymentCaptureService` (`leftToCapture()`) offer no other; while it waits for its answer no administrator cancels the order (`CancellationWaitsForCaptureException`, 422 on the admin API), and once it is taken cancelling no longer needs the capture right. `Thelia\Module\PaymentModuleCancellingOnReleaseInterface` (`cancelsOrderOnRelease()`): the module cancels the order itself once its provider ended the authorization, and the core does not move it back to not paid first. A module that stops authorizing first still has the authorizations its journal holds open captured and released from Thelia.
- The outcome of a pending line the provider never confirmed can be recorded by hand through `ORDER_PAYMENT_TRANSACTION_SETTLE` (`OrderPaymentSettlementEvent`), the line annotated `settled_by_hand`.
- The capture is a right of its own, `admin.order.payment-capture` (`AdminResources::ORDER_PAYMENT_CAPTURE`), distinct from editing orders. It is also asked to cancel an order whose authorization still holds an amount and to record by hand the outcome of a pending line.

## Customer groups

- Every customer belongs to a customer group (`customer_group`, titled and described in `customer_group_i18n`). Exactly one group is the default: a new account joins it unless an administrator names another one, and a visitor, a console command and a guest account are priced and served as members of it. The default group can be neither deleted nor stop being the default (`DefaultCustomerGroupProtectedException`); flagging another group as the default releases the previous one. The update creates a group with the code `default`, puts every existing customer in it and makes `customer.customer_group_id` required (also in `customer_version`).
- A group carries a discount rate (percent, applied to every price its members pay), a way of showing prices (`display_taxed_price`: with or without taxes) and a position. Groups are managed through `/api/admin/customer_groups` (collection, item, creation, `PUT`, `PATCH`, deletion) under the new `admin.customer.group` right. The same write sets the payment modules and the categories the group is restricted to (`paymentModules`, `categories`, as IRIs; a list left out of the write keeps its links, an empty one clears them). The customer reads their own group, code and title only, through `customerGroup` on `/api/front/account/customers/{id}` and `GET /api/front/customer_groups/{id}`, which answers for the group of the bearer and refuses any other one. An administrator restricted to a sale unit reads the groups, the group prices and the group of a customer, and gets a 403 on any write of them. A code is made of letters, digits, dots, dashes and underscores, starting with a letter or a digit, 64 characters at most (`Thelia\Model\CustomerGroup::CODE_PATTERN`): the admin API refuses any other with a 422 on `code`, as the back office does.
- An administrator moves a customer to another group through `customerGroup` on `/api/admin/customers` (`PUT`, `PATCH`; `customerGroup.id` is also an exact filter of the collection), the back office, or `Thelia\Domain\Customer\Service\CustomerGroupAssignment::assign()` from a module or a command. A move dispatches `TheliaEvents::CUSTOMER_GROUP_CHANGED` (`CustomerGroupChangedEvent`, with the previous and the new group ids); a customer created in a group raises nothing. The customer can never write the group through the front API. `CustomerCreateOrUpdateEvent` and `Customer::createOrUpdate()` / `createOrUpdateWithoutAddress()` take an optional last `customerGroupId`; a group the shop does not have is refused (`UnknownCustomerGroupException`) before anything is written.
- Deleting a group moves its customers to the default group in the same transaction; the default group cannot be deleted (`DefaultCustomerGroupProtectedException`). The group's category and payment module lists go with it, so nothing else changes for the other groups. `Thelia\Domain\Customer\Service\CustomerGroupLinks` is the one writer of these lists, for the API and the back office.
- Group prices. A group can have a price and a promotional price of its own for a combination, in a currency (`customer_group_product_price`, both amounts nullable), managed through `/api/admin/customer_group_product_prices` under the `admin.customer.group` right. A `POST` with neither amount answers 422; a `PUT` or a `PATCH` that empties both deletes the row and answers 204. A group price missing in the browsed currency is converted from the default currency one, else the standard chain applies.
- What a customer pays is resolved in one place, `Thelia\Domain\Pricing\CustomerPrice\CustomerPriceContextInterface::resolve()`, for a batch of combinations in three statements at most: the price of the sale unit first (less the group discount, never a promotion), then the price of the group, else the catalog base price less the group discount, which applies to the base price only and never to a catalog promotional price: the customer pays the lower of the discounted base price and the promotional price, and the line is no longer a promotion when the discounted base price wins (base 100, group 15 %, customer 10 %: a promotional price of 80 gives 72.00, one of 90 gives 76.50); a catalog price rule or a reserved sale competes with what the group pays and the lower price wins; the discount of the customer applies last, multiplied with the group's. Nothing is rounded until a cart line is written (6 decimals) or a price displayed. The product and product_sale_elements loops, the front API (products, combinations, `ProductPrice`), the data access of the themes, the price facet, the quick order and the cart all read it, so a product card, its page and the cart line show the same price; the front API now applies the discount of the customer, which it left out before. The price orders and `min_price` / `max_price` of the `product` loop stay on the public catalog price. A shop where no group has a price nor a discount, and no customer a discount, runs the queries it ran before. See `docs/customer-groups.md`.
- A bundle priced by its components is priced for the group too: the sum of its components less the discount of the bundle, then the discount of the group on both figures and the discount of the customer last; a price the group has of its own for the sale element standing for the bundle does not reach it, and no rule competes with it. A cart line is priced from the composition it holds, through `CustomerPriceContextInterface::resolveBundlePrices()` (new), which `CartLinePricer` calls for the lines that hold a composition. `CartLinePricer::reprice()` takes an optional `$bundleLinesOnly`, and `PricingActivityChecker::mayPriceBeyondCatalogAsideFromBundles()` is new: a cart of a shop whose only pricing beyond the catalog is such a bundle refreshes its bundle lines alone, as before groups.
- `untaxed_price_order` on `GET /api/front/products` sorts on the untaxed price the visitor pays for the default combination, in the currency browsed: the price of their group, the promotional price, the rules and reserved sales in force, the sale unit, the discounts of their group and of their own. Where nothing prices the catalog differently for the visitor, the database sorts on the public price, which now follows the promotional price and the public catalog price rule in force (the promotion was ignored before): the group of the visitor (the default group for a visitor with no account) has no price or discount of its own, no rule or reserved sale names them, and no sale unit prices. A group that prices for its own members does not move the order of the others, and the discount of the customer alone, a rate every price gets alike, does not move it either. Otherwise the narrowed collection is priced by `VisitorPriceReader`, sorted and paginated (`hydra:totalItems` unchanged, a page past the last one answers the last one as the database does), up to `THELIA_API_PRODUCT_PRICE_SORT_MAX_PRODUCTS` products (5000 by default); beyond that the collection is sorted in SQL on the public price. Combined with another `order[...]`, the price is the first key. The price facet now prices only the products the listing holds. On `/api/admin/products` the order stays on the catalog `price` of the default combination, neither the promotion nor the rules. `PricingActivityChecker::mayOrderDifferFromThePublicPrice()` is new, and the constructor of `PricingActivityChecker` takes a `CustomerGroupResolver` as its third argument. A result extension of the Propel collection provider can now answer `null` to leave the collection to the next one, and the first one that answers wins (`getDefaultPriority()` orders them).
- The discount of a customer is read from the database, once per request, and no longer from the copy the session keeps since sign-in: a discount an administrator withdraws applies at once. A rate outside 0 to 100 is refused at write, for customers and groups: a 422 on the admin API, an `InvalidCustomerDiscountException` on the account events. A rate already stored outside that range counts for nothing. `CustomerDiscountRate::rateOf()` reads the rate of a customer; the static `CustomerDiscountRate::effectiveRate()` normalizes a value already in hand, with no query.
- One currency conversion for every price that falls back on the default currency, `Thelia\Domain\Pricing\CurrencyConverter` (`amount × rate / default rate`): `ProductSaleElements::getPricesByCurrency()`, the product loops, the price facet and the price sort, the sale unit prices, the catalog price rules and the product shipping surcharges use it. The loops and the facet multiplied by the rate alone, which was only right while the default currency rate was 1.
- Prices with or without taxes. The way the group shows prices is frozen on the order with the group and its discount rate (`order.customer_group_id`, `customer_group_discount_rate`, `customer_group_display_taxed_price`, also in `order_version`; the group id goes to NULL if the group is deleted). The order API publishes them (`customerGroupId`, `customerGroupCode`, `customerGroupDiscountRate`, `customerGroupDisplayTaxedPrice`), with the figures a recap without taxes needs, each to the cent and adding up: `totalGoodsWithoutTaxes`, `totalGoodsWithTaxes`, `amountDiscountWithoutTaxes`, `totalAmountWithoutTaxesAfterDiscount`, `totalShippingWithoutTaxes`, `totalAmountWithoutTaxesWithShipping` and `totalTaxAmount`; an order line publishes `unitTaxedPriceBeforePromotion`, `taxedPromoPrice`, `lineTotalWithoutTaxes` and `lineTotalWithTaxes`. The `order` loop outputs `CUSTOMER_GROUP_ID`, `CUSTOMER_GROUP_CODE`, `CUSTOMER_GROUP_DISCOUNT_RATE`, `CUSTOMER_GROUP_DISPLAY_TAXED_PRICE`, `TOTAL_GOODS_AMOUNT`, `TOTAL_TAXED_GOODS_AMOUNT`, `TOTAL_AMOUNT_AFTER_DISCOUNT` and `TOTAL_TAXED_AMOUNT_AFTER_DISCOUNT`, read through the same methods of `Order` as the API (`getTotalGoodsWithoutTaxes()`, `getTotalGoodsWithTaxes()`, `getTotalAmountWithTaxesWithShipping()`, `getAmountDiscountWithTaxes()`, `getTotalShippingWithTaxes()` and `getTotalShippingTaxAmount()` among them). The front `ProductPrice` gains `taxedPrice` and `taxedPromoPrice`, taxed for the delivery country of the visitor by `Thelia\Domain\Catalog\Product\ProductTaxedPriceResolver`; every delivery option publishes `postageUntaxed`; the cart lines of `attr()` gain `offered_discount`, `offered_effective_taxed`, `offered_effective_untaxed`, `line_total_taxed`, `line_total_untaxed`, `line_total_after_discount_taxed` and `line_total_after_discount_untaxed`; `GiftWrappingProvider::untaxedPrice()` gives the untaxed price of the service. A theme prints these figures and computes none.
- Catalog restricted by group. Each group can carry a whitelist of categories (`customer_group_category`, read while the group is flagged restricted, see the flags below). A restricted group opens the listed categories and their descendants, and every other category is closed to it; the ancestors of a listed category stay browsable as a way through. A product is visible when it has at least one open category or no category at all. A list never opens nor closes anything to another group. What a group cannot see is left out of the `category`, `category-path`, `category-tree`, `product`, `product_sale_elements`, `image`, `document` and `associated_content` loops, of the front API collections and items (categories, products, combinations, product and category images and documents, links between a combination and an image), of the listing facets and of the search; the page of a closed category answers 404 like an invisible one. `CHILD_COUNT` and `PRODUCT_COUNT` of the category loop count what the visitor sees; `Category::countAllProducts()` takes an optional `ProductVisibility` and the ids of the closed categories for that (counting DISTINCT products). The back office and the admin API are never narrowed. See `docs/product-visibility.md`.
- Payment modules restricted by group, by a whitelist per group (`customer_group_payment_module`, read while the group is flagged restricted: the listed modules and no other one; a list never affects another group). A module outside the list of the group of the cart's customer is left out of the `payment` loop and of the payment options of the API, and refused by `CartGuard`, at order placement and when an unpaid order is presented again to it (`InvalidPaymentException`). The check is an explicit call of `Thelia\Domain\Customer\Service\CustomerGroupPaymentPolicy`, so a module that stops `MODULE_PAYMENT_IS_VALID` cannot skip it. `OrderPaymentComposer` and `OrderPaymentPartSettlement` filter the payment modules of the parts by group through the same policy (`CustomerGroupPaymentPolicy::refuseUnlessAllowed()`).
- Whether a customer group is restricted is a flag of the group, `customer_group.restricts_categories` and `customer_group.restricts_payment_modules`, set by `Thelia\Domain\Customer\Service\CustomerGroupLinks::replace()` only (API and back office): a non-empty list sets it, an empty list clears it, a list left out of the write leaves it. A restricted group sees and pays with what its list holds and nothing else, an empty list included: deleting the one category or payment module a group lists no longer opens the catalog or every module to it. The group then sees no category (a product filed in no category stays visible) and can pay with no module until an administrator edits the list; the back office offers a button to lift the restriction. The flags are read-only on `/api/admin/customer_groups` (`restrictsCategories`, `restrictsPaymentModules`). The update script derives them from the existing lists once, when the columns are added.
- Catalog price rules and reserved sales can target customer groups: audience mode 2 (`AUDIENCE_MODE_CUSTOMER_GROUPS`) reads the groups of `catalog_price_rule_customer_group` and `sale_customer_group`. `CatalogPriceRuleCreateEvent` and `SaleCreateEvent` take them through `setCustomerGroupIds()`, and the admin API reads them on a single rule or sale (`customerGroupIds`). A rule or a sale reserved to groups with none left applies to nobody. A guest account is never a member of a group for them. See `docs/catalog-price-rules.md`.
- A coupon condition restricts a promotion to some groups or excludes them: `Thelia\Condition\Implementation\ForSomeCustomerGroups` (service `thelia.condition.for_some_customer_groups`, field `customer_groups`, operators `in` and `out`).
- Prices that changed before the payment. When a group, a group price, a rule or a sale moved the price of a cart line since it was added, the payment prices the lines again first and stops: `CheckoutPaymentService` throws `Thelia\Domain\Cart\Exception\CartPricesChangedException`, the checkout API answers 409 Conflict with the message of the exception and no amount, and the cart already holds the new prices. The code `cart-prices-changed` (`CheckoutViolationCode::CartPricesChanged`) and the ids of the lines that moved (`CartPricesChangedException::$cartItemIds`, `violationDetails()`) are available to the PHP code that catches the exception, not in the HTTP response. The repricing dispatches `TheliaEvents::CART_LINES_REPRICED`, which computes the discount of the automatic promotions again, and the postage is quoted again; for a cart no session holds the discount is priced through `CouponManager::discountOfCartWithoutSession()`. The same request, posted again, is placed on the new total. `OrderFactory` refuses the same way a line that still does not match when the order is written. A shop where no group prices anything keeps the lines as they were written.
- The customer loop takes a `customer_group` argument and outputs `CUSTOMER_GROUP_ID`, `CUSTOMER_GROUP_CODE` and `CUSTOMER_GROUP_TITLE`. The customer export adds `customer_group` and `customer_group_title`; the personal data export of a customer names their group, and each of their orders its group and the two discount rates applied. Anonymizing a customer puts the account back in the default group, announced by `CUSTOMER_GROUP_CHANGED` once the erasure is committed; their orders keep the group frozen on them.
- Customer groups: registration link. A group other than the default one can open a secret registration link (`customer_group.registration_token`, unique, NULL when closed). An account that registers with the token of an open link joins the group instead of the default one; without a token it joins the default group. The group is resolved on the server from the token: it is never a field of the registration data. A guest account completed by the registration keeps its group.
  - API: `POST /api/admin/customer_groups/{id}/registration_link` opens the link (returns the existing token if open), `POST .../registration_link/regenerate` replaces the token, `DELETE .../registration_link` closes it. They require the right to update customer groups and an administrator not restricted to a sale unit; the default group answers 409. `registrationToken` is readable on the single item by the administration only and is never written with the group.
  - API: `POST /api/front/customers` accepts `registrationToken` (write only). A token that opens no group (unknown, closed, regenerated or malformed) answers 422 on `registrationToken` with one message for every case and creates nothing.
  - Domain: `CustomerGroupRegistration` (`open`, `regenerate`, `close`, `groupForToken`); `CustomerFacade::register()` and `CustomerRegistrationService::registerCustomer()` take an optional `?string $registrationToken`; `CustomerCreateOrUpdateMinimalEvent::joinGroup()`.
  - Back office and Flexy: the group page opens, regenerates and closes the link; Flexy serves the standard registration form at `/register/{token}`.
  - Update script `3.4.0.sql` adds the column and its unique index, replayable.
- The front reads of the product prices, attribute combinations, feature values and associated contents follow the visibility of their product: a product hidden from a customer group answers 404 on them, and the collection leaves it out.
- Choosing a payment module the customer's group does not list is refused when it is posted (422, `payment-invalid`) as well as at the validation.
- The Flexy sitemap lists what the default group reaches whoever regenerates it (`ProductVisibility::visibleProductClauseForDefaultVisitor()`): the categories of a restricted member no longer shape the shared file.
- Deleting a category, through the API or the back office, flushes the data access cache and the shared HTTP cache, since it changes what the groups restricted to categories see.
- The cart now holds only what the catalog shows its visitor. Adding a product the visitor's customer group or a catalog rule hides is refused whatever the path (`CartFacade::addItem()`, live components, modules dispatching `CART_ADDITEM`) with a `ProductNotAvailableException` (an `InvalidCartException`: 422 on the front API). Lines a customer no longer sees are removed from the cart when they sign in or when the cart is restored from its cookie, and a notice is left in the session flash bag. The checkout refuses a cart that still holds such a line with the new violation code `cart-line-unavailable` (`CheckoutViolationCode::CartLineUnavailable`). Lines offered by a promotion are not concerned. A free-product gift the customer cannot see is not offered.
- Sign-in and cookie restore settle the cart. A customer who signs in with the cart of the session has its lines taken out when the catalog hides them, then priced again for them (the price of their group), before the promotions are read: the discount and the lines a promotion offers follow the new prices. A cart found again by its cookie that loses lines no longer keeps the old discount: `TheliaEvents::CART_LINES_REMOVED` (`CartEvent`) is dispatched once the session holds the cart, the coupon action prices the discount again, and the carrier quotes the postage again. `CartRestoreEvent::markLinesRemoved()` and `haveLinesBeenRemoved()` carry the information from the restore listener to the session.
- A cart line the visitor can no longer see cannot grow: `CART_UPDATEITEM` (and `PUT /api/front/cart_items/{id}`) refuses a higher quantity with `ProductNotAvailableException`; reducing or removing the line stays allowed. `CheckoutPaymentService::payAndReturnOutcome()` refuses such a line with `CartLineUnavailableException`, for the callers that pay without validating the checkout. The cart lines of a customer are judged on the product of their sale element, not on the `product_id` the line carries. The destination guard of the cart addition judges the product of the sale element, not the product id of the request. `FreeProduct` does not offer a gift nothing prices.
- Data access cache. The price paths (`/api/front/products`, `/api/front/product_sale_elements`) are keyed by the group of the one asking, the country and state the taxed price is computed for, and the currency; the categories, the products and their images are keyed by group while a category is closed to some group. A customer with a discount of their own, or reachable by a rule or a sale reserved to named customers or groups, is not served from the cache. Writing a group, its prices, its categories or its payment modules flushes the pool, and every flush now happens at the end of the request, of the command or of the Messenger message, once the write is committed. The shared cache (proxy) keeps the pages of anonymous visitors, who all belong to the default group, whatever the groups price.
- `Cart::duplicate()` keeps the signature of 3.3: `$customer`, `$currency`, `$dispatcher` and `$saleUnitStockResolver` default to null as before, and the new arguments come last and optional, `?CartLineAvailability $cartLineAvailability` then `?CartLinePricer $linePricer`. With the pricer, the lines of the copy take the price of the group of the customer; without it, as a 3.3 caller does, they are priced as in 3.3 (catalog price less the discount of the customer) and a deprecation is triggered.
- `Action\Cart::doAddItem()` keeps the signature of 3.3, `ProductPriceTools $productPrices` included, and still returns a `CartItem`: a module that redefines it with the 3.3 signature loads and serves the additions. The line is priced by the `CartLinePricer`, so `$productPrices` (the catalog prices less the discount of the customer, as in 3.3) is no longer read; a sale element nothing prices throws `Thelia\Domain\Cart\Exception\ProductWithoutPriceException` from `doAddItem()`.
- The price of a composition of a bundle shown on the product page (`BundleQuoter`) applies the discount of the group of the customer as the cart line does (`CustomerPriceContextInterface::resolveBundlePrices()`), and `BundleQuote::$displaysTaxedPrices` tells whether the group is shown the taxed or the untaxed figures.

## Price lists, assortments and price display

- Price lists. A named list (`price_list`, titled in `price_list_i18n`) carries a currency, a priority, a validity period, an active flag and an exclusive flag; its lines (`price_list_item`) give, for a sale element and a minimum quantity, either a price or a discount in percent of the catalog price. A list is assigned to customer groups or to single customers (`price_list_assignment`). Managed through `/api/admin/price_lists`, `/api/admin/price_list_items` and `/api/admin/price_list_assignments` under the new `admin.pricing` resource, and in the back office under Catalog.
- Resolution. The lists that apply to a customer are the active ones, within their period, assigned to them or to their group, sorted by priority (lowest first), a list assigned to the customer before one assigned to the group at equal priority. The first list that holds a line for the sale element and the quantity sets the price, the line with the highest minimum quantity not above the quantity asked: with a group list (priority 30: A 50, B 60) and a customer list (priority 10: A 45), the customer pays 45 for A, 60 for B and the catalog price for anything else. A list price is final: no group price, group discount, catalog rule, reserved sale or customer discount applies on top of it. A list in another currency than the one browsed prices nothing.
- Exclusive lists. A customer with an exclusive list can buy only the sale elements it holds, whatever the currency browsed; the others stay visible with their catalog price and cannot be added to the cart (422 on `POST /api/front/cart_items`). Below the first quantity a line of the exclusive list states, the element is priced by the rest of the chain.
- Quantity tiers. `Thelia\Domain\Pricing\CustomerPrice\CustomerPriceContextInterface::resolve()` takes an optional `array $quantities` (sale element id => quantity) as last argument; the cart prices each line at its quantity and prices it again when the quantity changes. `ResolvedPrice` gains `purchasable`, `priceListId` and `tiers`. The front API publishes `priceTiers` on a sale element, and Flexy shows them as a table on the product page.
- The cart line keeps the list that priced it (`cart_item.price_list_id`): disabling or deleting that list, or signing in a visitor whose customer has a list, prices the cart again before the payment.
- Import and export of the lines of a list as CSV (`pse_ref` or `pse_id`, `min_quantity`, `price` or `discount_percent`; 5 MB at most), with a preview that counts the creations, the updates and the errors with their reason before anything is written, through `Thelia\Domain\Pricing\PriceList\Import\PriceListLineImport`, the back office, or `php Thelia thelia:price-list:import <code> <file> [--dry-run]`. The export is logged.
- Assortments. A catalog restriction (`catalog_restriction`) opens (`allow`) or closes (`deny`) a category, with its subcategories, a brand or a product to a customer group or to a single customer, through `/api/admin/catalog_restrictions` or the back office. A deny wins over an allow; once a customer has an allow rule, everything it does not open is closed, and a product without category is closed unless it or its brand is allowed. A brand stays listed while it carries a product open to the customer. Restrictions add to the category whitelist of customer groups: a product is visible when both open it. The rule applies wherever the catalog is read: lists, search, sitemap, the front API (404 on the item), the `brand` loop and the cart (refused on addition, removed when the cart is loaded again).
- Price display mode. The shop setting `price_display_mode` (`visible`, `logged_in`, `on_request`) can be overridden by product (`product.price_display_mode`, NULL follows the shop). In `logged_in` a visitor sees products without price nor add to cart button and is invited to sign in; in `on_request` nobody sees the price and a price request button leads to the contact form, prefilled with the reference only. A price that cannot be shown is `null` in the front API (`priceDisplayMode` and `purchasable` are published on the sale elements), in `ProductSaleElementsAccessService::psesByProduct()`, in the `product` and `product_sale_elements` loops and in the quick order; sorting and filtering by price do not reveal it; adding such an element to the cart is refused, even by a direct call.
- The back office product page shows the effective price of each combination for a chosen customer or for a visitor: the price, the list or rule that produced it, whether it can be bought and its tiers. It needs the right to view `admin.pricing` and `admin.customer`.
- Caches. The data access cache keys the price paths by signed in or anonymous visitor while some price is hidden, and a customer with a list or a restriction of their own is not served from it; writing a list, a line, an assignment, a restriction or a price display mode flushes it and the shared cache. Anonymous pages are not shared while a list or a restriction is assigned to the default group or a price is hidden. A shop without list, restriction or hidden price runs no more queries than before: one existence probe reads them all with the other catalog activity.
- `Thelia\Domain\Catalog\Product\ProductVisibility` takes the restriction rule as a new constructor argument; it is not a tagged `ProductVisibilityRuleInterface`, so `hasModuleRules()` still answers for the modules alone.
## Exports and imports

- A sales journal and a tax summary for the accountant, in the Orders category of the exports. The sales journal books the invoices of a period, by invoice date and invoice reference: the customer debited of the total of the invoice, the products, the shipping and the tax collected credited by tax rate, the discount spread over the rates, each invoice balanced to the cent, whatever the rounding rule of the order. Its columns are the 18 fields of the French accounting entries file; the new FEC serializer (`thelia.fec`) writes that file (tab separated, decimal comma, YYYYMMDD dates); it is made for the sales journal only (`ExportOnlySerializerInterface`: any other export asked in that format is refused, `SerializerManager::getExportSerializers()` lists what an export can be written with) and no import reads it. The tax summary gives, per month and per rate, the amount taxed, the tax and the number of invoices, from the same pieces. Both need the chart of accounts of the new `accounting_*` settings, seeded empty and labelled by the install and by `3.4.0.sql`, and refuse to run until the accounts are filled, the back office naming the settings to fill in. Both exports can be scheduled as report mailings, and the mail opens with their totals: the number of pieces, of which credit notes, and the debit and credit of the journal; the amount taxed, the tax collected and the number of pieces of the tax summary. An export may now report what it produced and left out (`ReportingExportInterface`), which the export command prints: the sales journal counts the orders of the period it has no piece for, without invoice reference or without invoice date. See `docs/accounting-exports.md`.
- The sales journal books the credit notes of the `CreditNote` module while it is active: each credit note with an invoice reference and an invoiced status (accepted, used) is a piece that reverses the sales, shipping and tax it gives back, by rate, at its invoice date, merged with the invoices in date order; the tax summary takes them off the month. The core reads the tables of the module (CreditNote 4.4.0) in SQL and does not depend on it. A credit note in another currency is booked at the exchange rate of its order when the credit note has none (the module never writes it), so that it reverses its invoice at the same rate. The discount of a credit note is untaxed from its amount in tax. The new optional `accounting_commercial_credit_account` setting, seeded empty by the install and by `3.4.0.sql`, receives the commercial credit notes (rebate, discount, refund of a difference); the sales account of their rate does when it is empty.
- An export job keeps what its export reported, the counts of the sales journal and the orders it left out among them, once the worker is done: `export_job.report`, added by `3.4.0.sql`, read with `ExportJob::getExportReport()`. A replayed job starts with an empty report. A report lists at most 100 warnings and ends with how many were left out, and is cut to the size of the column, so that a journal with many faulty orders still ends done with its file. A job whose row could not be saved is now marked failed instead of staying running.

## Newsletter

- A shop can turn its newsletter off. The configuration variable `newsletter_enabled` (`ConfigQuery::isNewsletterEnabled()`) is seeded at `1` on a fresh install and by `setup/update/sql/3.4.0.sql` on an updated shop (replayable, a value already set is kept), so nothing changes until it is set to `0`. At `0`, the `NEWSLETTER_SUBSCRIBE` listener records nothing and stops the propagation, so the listeners behind it (confirmation email, module synchronisations) do not act, `NEWSLETTER_UPDATE` no longer sets `unsubscribed` back to 0 (the rest of the update is saved), and `CustomerCreateForm` and `CustomerProfileUpdateForm` have no `newsletter` field: a theme or a module that reads `$form->get('newsletter')` checks `$form->has('newsletter')` first. Unsubscribing, the back-office actions and `/api/admin/news_letters` keep working whatever the value. When the newsletter is off the event carries no row: the code that dispatches `NEWSLETTER_SUBSCRIBE` checks the new `NewsletterEvent::hasNewsletter()` before it calls `getNewsletter()`, which fails on the uninitialised property.

## Reports by e-mail

- A report mailing (`report_mailing`) sends an existing export, by its ref, over a period relative to the day it goes out (`yesterday`, `last_7_days`, `previous_week`, `previous_month`, `month_to_date`, from the first to the last second of the period in the timezone of PHP) to a list of recipients, daily, weekly (day of the week) or monthly (day 1 to 28), from an hour of the day. `report:send-due` (`--dry-run`) sends what is due, each period once to every recipient, under one lock per mailing (`ReportMailingLock`, key `report_mailing.<id>`, a locked mailing is skipped). The period and its waiting list are saved before the first mail and each recipient served leaves the list at once, so a run killed midway leaves the next one only the recipients not yet served. The recipients a send failed for are kept in `pending_recipients` and tried again on their own by the next runs, those the merchant removed from the mailing since left out, three tries in all over a period (`pending_attempts`, a send that fails as a whole, such as one without a sender address, counting as a try), then given up until the next period with a warning that gives a count; the command exits with 1 so the scheduler can alert. A schedule outside its bounds (hour 0 to 23, day of the week 1 to 7, day of the month 1 to 28) is refused when it is built. `report:mail <id>` and the back office send one now (`ImmediateReportSender`), over the period relative to today, under the same lock (refused while a run sends the mailing), and move only `last_sent_at`. Both print ids and counts, never an amount, a name nor an address. `report:send-due` is a recurring task of `TheliaSchedule` (`THELIA_SCHEDULE_REPORT_MAILS`, every 15 minutes by default, empty to leave it to a crontab). The update script `3.4.0.sql` creates the table and the `report_mail` message; `Thelia\Domain\Reporting\Mailing` holds the periods, the due resolver, `ReportMailer` and `ImmediateReportSender`.
- The CSV travels attached, or, above `report_mail_attachment_max_mb` (5 by default, 0 for always a link), behind a link signed with the application secret that expires after `report_mail_link_lifetime_days` (3 by default): `GET /report-download/{file}` (`report_mail.download`, under the `report_mail_download_per_client` limit, an altered or expired link answering 403, never cached) reads `var/report-mail` only, and `maintenance:purge` removes the files whose link has expired. The e-mail is sent at once, one message per recipient, so a refused address never reaches the others. An export opens the e-mail with key figures by implementing `Thelia\Domain\DataTransfer\Export\MailableReportInterface` (`OrderExport`: orders, paid orders, then the revenue with taxes and the average order value of the paid orders, by `OrderStatusQuery::getPaidStatusIdList()` as the dashboard counts them; `ConversionFunnelExport`: carts and orders created, orders paid, paid share), and an empty period still gets a mail that says so. The `report_mail` e-mail template of the mail theme and the back-office screen that manages the mailings come with their own theme pull requests.

## Sales by category, product and customer

- `SalesReportCalculator` (`Thelia\Domain\Report\Sales`) computes the sales of a period by category, by product and by customer, and how they add up to the revenue (`reconciliation()`: the goods, the discounts, the shipping and the total). It is the one computation the back-office screen and the exports read, so a file holds the rows the screen shows. Every order line is totalled with its taxes by the rounding rule of its order (`OrderAmountSql`), the amounts are summed as the orders store them, without converting their currency, as the dashboard does, and each figure comes with the one of the previous period of the same length. A category sums its subcategories, once each even when the tree holds a parent loop (the core saves any parent), a product is filed in its default category, a deleted or uncategorized product and the service lines (a gift wrapping) are listed apart, and the components of a bundle, priced at zero, are not counted as sold. The quantities are summed as sold, with their decimals for the goods sold by weight or volume (0.4 kg). The orders are every order created in the period by default, as the dashboard counts them, or the paid ones (paid, processing or sent, the statuses of the shop included through their equivalent code), narrowed to the sale units of an administrator who is restricted to some. `OrderAmountSql` (`Thelia\Domain\Order\Sql`) holds the SQL of an order line total, of an order total and of a unit price, by the rules `Order::getTotalAmount()` applies, for the sales reports, `OrderExport` and `OrderLineExport`.
- Three exports, in the `thelia.export.reports` category, write that calculation as CSV for the period of the job (without a start, from the first order of the shop; without an end, up to today): `thelia.export.sales_by_category` (one line per category with its path, "Parent > Child", then the discounts, the shipping costs and the total, so that the root categories, the discounts and the shipping add up to the total), `thelia.export.sales_by_product` (every product sold, best seller first) and `thelia.export.sales_by_customer` (every customer who ordered, biggest total first). They count every order of the period; their `_paid` variants (`thelia.export.sales_by_category_paid`, `thelia.export.sales_by_product_paid`, `thelia.export.sales_by_customer_paid`, classes `Sales…PaidExport`) count the paid orders only. They give the previous period, the change in percent and the share of the revenue, and write what a customer or an administrator typed as text so that a spreadsheet does not run it. They can be sent by e-mail as scheduled reports (`MailableReportInterface`): the summary gives the revenue, its change and the top category, product or customer. A period without any sale is an empty export (`DataTransferNoDataFoundException`).
- An export can be restricted to the sale units of the administrator who runs it. `ExportHandler::export()` takes the allowed sale unit ids as a last argument and hands them to an export that implements the new `SaleUnitScopedExportInterface` (`restrictToSaleUnits()`; `null` restricts nothing, an empty list reaches no order, and an order placed on no sale unit is left out). `RunExportJobHandler` computes them from the administrator the job row names (`AdminSaleUnitScope::allowedSaleUnitIds()`), so a job run by a worker, or at once without a queue, is restricted as the administrator is; its constructor takes an `AdminSaleUnitScope` as its last argument. The console command and the scheduled reports have no administrator and cover the whole shop. The three sales exports implement the interface, and so do `OrderExport` and `OrderLineExport`: an administrator attached to some sale units no longer exports the orders of the others.
- Back office (default-twig theme): a "Sales" screen beside the conversion report (`/admin/reports/sales/category`, `/product`, `/customer`) shows the three reports over a preset period or free dates (up to three years), compared with the previous period, for every order created by default or the paid orders only, with the category tree folded under its roots and the discounts and shipping that bring the categories to the revenue of the dashboard. The category and product tabs need `admin.order`, the customer tab `admin.customer` alone (the Reports menu then shows the sales report only), and the export button, shown with `admin.export`, exports the exact days and the orders on screen. Three years of orders take seconds to add up: the figures of a screen are kept fifteen minutes, under a key that changes as soon as an order is placed, updated or deleted, and the screen says when they were computed, with a link to compute them again. The dashboard revenue now reads the promotional price of the orders placed before `last_text_promo_price_order_id` as the order model does, so it matches the invoiced totals of those orders to the cent.

## AI gateway

- The purpose of a usage a module declares is shown in the language of the reader when the module translates it in its own catalogue (`I18n/<locale>.php`, domain of the module code in lower case), then in `core`, else as written (`AiTextTranslator::transFromModule()`). The register of usages, its export and `/api/admin/ai/usages` read it.
- A reasoning effort per tier and per usage. `ai_tier_assignment.effort` and `ai_usage_setting.effort` (`setup/update/sql/3.4.0.sql`, replayable) hold `low`, `medium`, `high`, `xhigh` or `max`; empty means nothing is sent and the provider keeps its default, which is what every existing shop runs. A usage takes its own effort, else the one of its tier, and the call of the core (`core.*` usages: connection test, guardrail judge) takes none. It is exposed on `/api/admin/ai/tiers` and `/api/admin/ai/usage-settings` as `effort`.
- Only the Anthropic adapter translates it, into `output_config.effort`. A native `effort` or `output_config.effort` in `providerOptions` still wins. The default on thinking is unchanged (off from `low` to `high`, kept at `xhigh` and `max`); on a model that cannot stop thinking (claude-opus-5-5, claude-fable-5), the effort of the tier now replaces the lowest effort the adapter used to force, so such a model thinks at the effort set.
- OpenAI, Mistral, Ollama and the OpenAI-compatible providers ignore it and send nothing. OpenAI is left out until the accepted values and the models that take `reasoning.effort` are known: the catalogue flags no reasoning model, and a blind send would break `gpt-4o` and `gpt-4.1` calls. `AiEffort::isTranslatedFor()` tells a screen whether a provider uses the setting.

## Back-office search

- The search box of the back office (theme `default-twig`, `/admin/search`) finds a product by its reference, by the reference or the GTIN of one of its combinations (typed in full, spaces and dashes allowed) and by its title in any language, a customer by reference, name, full name, email address or phone number, and an order by reference, invoice reference or transaction reference. Five groups join the seven of before: combinations, coupons (code and title), sales, administrators (login, name, email address) and modules (code and title).
- Each group is ranked by the database before it is cut to 25 rows: a reference, a code or a title equal to the term first, then one starting with it, then one holding it, so a truncated group keeps its best rows. The header of a truncated group gives the total ("25 of 30"); products, customers and orders link to their list filtered on the term (`q`), the other groups to the search narrowed to that group, page by page (`?group=`). A product found through a combination names it. `%`, `_` and quotes are searched as typed.
- A term that is, as a whole, the reference of a product or of a combination, or the GTIN of a combination, is first looked up through the indexes of `product.ref`, `product_sale_elements.ref` and `ean_code`, without scanning the catalogue: the exact match and the references starting with it are read from those indexes only (about 10 ms on 50,030 products). The products and combinations groups list them first, in that order, then the references and titles that merely hold the term, found by a scan of the catalogue, each row once, within the same 25 rows per page and with one total. Any other term is searched anywhere in the references and the titles.
- Titles are read in the language of the administrator's interface, then in the default language of the shop when they are missing or empty there, then in any language that has one.
- A group is only searched when the administrator may view its resource (`admin.product` for products and combinations, `admin.sales`, `admin.configuration.administrator`, and so on): a profile restricted to the catalogue sees no customer, order, coupon or administrator, and those tables are not read. Orders keep the restriction to the sale units of the administrator. Searches are limited to 120 a minute per administrator (`admin_search` limiter of the theme); above that the page answers 429.
- "/" moves the focus to the search box from any screen, unless the administrator is typing in a field.
- When the TntSearch module is active, its own page still answers `/admin/search`.

## API

- `BrandI18n` exposes `postscriptum`, the text a brand page shows under its products, on the admin and front brand reads (`/api/admin/brands`, `/api/front/brands`), as `CategoryI18n` does. It is written with the other texts of a locale on an admin POST, PUT or PATCH; a PATCH that leaves it out keeps the stored text.
- A module narrows the products the facets of a listing are read from, apart from the visibility rules, with a class that implements `Thelia\Api\Bridge\Propel\Filter\CustomFilters\FacetScopeInterface` (autoconfigured, tag `api.thelia.facet_scope`). `FilterService` calls `restrict(ModelCriteria $query, string $resource)` of each scope next to the product visibility, for the narrowed set and for each set relaxed of a checked group, so that a value held only by a product the listing does not show is neither offered nor counted. The condition is added with `where()` and costs no statement of its own; a shop that declares no scope runs the statements it ran before. `FilterService` takes the scopes as a new last constructor argument, optional.
- `Thelia\Api\Bridge\Propel\FrontOperation::isFront()` tells whether an API Platform operation is served under `/front/`, for a processor, a provider or an extension that behaves differently there than on the admin side.
- `AdminApiPermissionListener` refuses the admin API, with a 403, to any user that is not an administrator, a customer token or no user at all, instead of leaving that to the `ROLE_ADMIN` rule of the firewall: a firewall rule edited, reordered or shadowed by a module no longer opens the admin API to a customer. With the shipped firewall nothing changes for a caller: the rule still answers first.
- The payment journal of an order is read on `GET /api/admin/orders/{orderId}/payment_transactions`, latest movement first, paginated by twenty, with the fields of the line (`type`, `state`, `amount` as a decimal string, `currencyId`, `pspReference`, `parentId`, `paymentModuleId`, `actorType`, `actorLabel`, `adminId`, `errorCode`, `errorMessage`, `createdAt`). `GET /api/admin/orders/{orderId}/payment` adds it up — `authorized`, `captured`, `voided`, `refunded`, `pendingCapture`, `remainingToCapture` — and says whether the module `supportsCapture`. Both answer to the `admin.order` right. Nothing of it is exposed on the front API.
- `POST /api/admin/orders/{orderId}/capture`, with an optional `amount` (`{}` or `{"amount": null}` for everything still held), captures through the module and answers 201 with the journal line, succeeded, failed with the provider's code and message, or pending. It answers to the `admin.order.payment-capture` right (create), not to the order one; 404 for an unknown order; 422 when the module takes the price at once, when nothing is left to capture (a capture waiting for its answer counts as taken), when the amount is not positive, has more decimals than the currency or exceeds the authorization, or when the provider refused; 409 when the same amount was captured on the order within the last minute or another worker is writing its journal; 429 with `Retry-After` past the captures an administrator account may ask per minute (10 by default, `THELIA_API_RATE_LIMIT_ORDER_CAPTURE`), the module not called; 502 when the module could not reach its provider, the capture staying pending; 500 for anything else, which is a fault of the shop, not the provider's silence. The back office and the API share these guards, so neither a double click nor a retried call takes the money twice. An administrator authenticated by a JWT is now the author of the journal and order history lines it writes, where the session-less call used to be attributed to the module or the system.
- `PUT`/`PATCH /api/admin/orders/{id}` refuses, with a 422, to change the `transactionRef` or the `paymentModule` of an order whose payment journal holds a line: a refund or a release would go to another order's transaction. An order without journal takes them as before; the orders paid before 3.4.0 get a journal line on update, so an integration that rewrites their `transactionRef` is refused too. No reference and an empty one count as the same.
- `PUT /api/admin/orders/{id}` with a new status checks the transition graph, and the capture right when the status cancels an order whose authorization still holds an amount (403), before anything of the request is written. The other fields are then written by the core in the transaction that writes the status, under the row lock of the order, and the listeners of the status change run once it is committed, no longer inside a transaction of the request: they call payment modules and write the payment journal, which a rollback of the request would leave behind. The stock a payment or a status action takes is locked and moved in the transaction of the core, right after the order, as before; a listener that fails after the core leaves the status and the stock written, as from the back office, and the client gets the error.

## Tests

- `FixtureFactory::customerGroup()`, `assignCustomerGroup()` and `customerGroupProductPrice()` create a group, move a customer into it and give it a price of its own, and `FixtureFactory::customer()` takes a `customerGroup` option. A customer made without one is in the default group.

## Themes

- Back-office theme: an action that fails on a technical error — database, HTTP client, PHP error, or an exception wrapping one — shows the administrator a generic message and writes the detail to the log, instead of flashing the raw message with its table names, queries, URLs or file paths. A refusal worded by a rule, such as a capture above the authorization or a forbidden status transition, is still shown as it is worded.
- Back-office theme: the payment card of the order sheet shows the payment journal — each movement with its date, its amount, its outcome, the provider reference, the author and, when it failed, the provider's code and message — and, for a module that separates the authorization from the capture, what was authorized, what was captured, what waits for the provider, what is left, a notice that marking the order paid by hand takes nothing while the authorization holds an amount, and a *Capture payment* dialog prefilled with the remainder rounded down to the smallest coin, that accepts a smaller amount. The dialog only appears to an administrator holding the `admin.order.payment-capture` right (create) while something is left to capture; the capture goes through `POST /admin/order/update/{order_id}/payment-capture` with the CSRF token and is written to the administration log. An order without a journal, such as every order placed before the update, shows an empty journal. A pending line offers, under the same right, to record the outcome read at the provider; amounts follow the decimals of the order currency. A failed capture shows the payment rules' own messages only, any other failure as an internal error.

## Security

- [GHSA-g445-rq89-gwjx](https://github.com/thelia/thelia/security/advisories/GHSA-g445-rq89-gwjx) — the guard of the MCP endpoint compared the path as the client wrote it with `/api/mcp`, while the router matches it once decoded. A request to `/api/%6Dcp` reached the endpoint without the guard, so the holder of an MCP token could send a JSON-RPC batch, run every call of it for one request counted by the rate limiter of the token, and send a body over 256 KiB. The guard now reads the decoded path through `Thelia\Core\HttpFoundation\RequestPath`, and a test of the core fails on any new decision taken on `Request::getPathInfo()`. The shared cache reads the decoded path too, so a never shared address stays personal whatever letter is encoded.
- Account registration is rate limited per address and per caller (5 and 20 per hour, same figures as guest registration), on `POST /api/front/customers` and on the storefront sign-up forms. Every attempt counts, successful or not, and is spent before the address is looked up, so "This email already exists." can no longer be used to list registered accounts. The API answers 429 with a `Retry-After` header, the storefront a neutral "Too many attempts" message. Behind a proxy or a CDN, declare it in `framework.trusted_proxies` (`TRUSTED_PROXIES`): without it every visitor shares the address of the proxy, and the limit per client becomes the limit of the whole shop.
- A guest registration refused by its rate limit (`POST /api/front/guest-customers`, 429) now carries `Retry-After`, like the account registration. `GuestRegistrationLimiter::attempt()` returns the seconds to wait, `allows()` keeps its contract.

- The front API no longer exposes the promotions: the operations `GET /api/front/coupons`, `GET /api/front/coupons/{id}` and `GET /api/front/coupons/{code}/by-code` are removed, and the `front:coupon:read` and `front:coupon:read:single` serialization groups with them.
## Fixed

- A project that does not turn `use_symfony_listeners` on in its `api_platform` configuration no longer gets a 500 from the file upload endpoints (`/api/admin/*_images`, `*_documents` and their translations) after the file was stored, nor from `GET /api/front/cart`: API Platform then leaves no `_api_operation` on the request. The core now sets `use_symfony_listeners: true` as a default a project can still override, and `Thelia\Api\Routing\RequestOperationResolver` finds the operation from the route (`_api_resource_class` and `_api_operation_name`) when the attribute is missing; the upload controllers, the cart controller and `AdminApiPermissionListener` use it.
- `report:send-due` says why a mailing could not be sent when the exception is meant for the administrator (`UserFacingFailure`, such as a sales journal without chart of accounts, which names the settings to fill). Any other exception still prints its type alone, so no SQL, value or address reaches the output.
- The summary at the top of the order export mail (`Paid orders`, `Revenue incl. tax`, `Average order value`) is translated in Spanish, Italian and German like the rest of the mail, instead of showing in English.
- The FEC format of the accounting exports is named in the language of the back office, and the report of the sales journal agrees its counts with their nouns: « 1 pièce », « 1 commande … n'est pas facturée » (and « 1 piece », « 1 order » in English) instead of « 1 pièces », « 1 commandes ». The messages use the Symfony plural form, the French catalogue taking 0 as a singular; the French, English, German, Italian and Spanish catalogues carry both forms.
- An asset a module ships through `module_asset()` follows its source outside debug mode. `AssetManager::processAsset()` copied it to `public/assets/` the first time a page asked for it and never again, so after a module update its screens kept the scripts and stylesheets of the previous version until the copy was deleted by hand. The copy is now replaced when its size or its date no longer matches its source; an up-to-date copy costs two reads of the disk.
- A form whose file field sits at the top level of the request (`<input type="file" name="archive">`) and is left empty no longer answers a 500: the request taken over from Symfony leaves the empty field out instead of refusing it.
- An anonymous visitor of a `public` AI usage is counted by his IP address as well as by his session. A session starts with each request that comes without its cookie, so a visitor who never sent the cookie back started a new count at each request, past the limits of the usage (10 requests a minute and 100 a day by default) and up to its monthly budget. The address is the one `Request::getClientIp()` gives, behind the trusted proxies, kept as an HMAC like the session, and both counts take the figures of the usage: visitors behind one shared address (an office, a mobile network) share its count. `AiActor::visitor()` takes the HMAC of the address as an optional second argument (`AiActor::$addressHash`); an actor a module sets in `AiRequest::$actor`, a command and a worker are counted as before.
- A `pattern` of the JSON Schema of an AI answer or of the arguments of an AI tool no longer accepts a line break after the value it ends on: `$` matched before a final `\n`, which JSON Schema does not allow, so `"14.90\n"` passed the pattern of the price `thelia_update_product_price` takes.
- An AI connection allowed to reach the private network no longer reaches the metadata service of the cloud through another address than the link-local one: an IPv4 address written as IPv6, mapped (`[::ffff:169.254.169.254]`) or compatible (`[::169.254.169.254]`), the address AWS serves it at over IPv6 (`fd00:ec2::254`) and the one of Alibaba Cloud (`100.100.100.200`) are refused like `169.254.169.254`. A connection to the LAN, to `localhost` or to `[::1]` works as before; an IPv4 address of the LAN written as a mapped IPv6 address is refused, write it as IPv4. Webhooks and the connections that stay on the public network already refused all of these.
- An MCP token stops working as soon as its administrator loses the right to create one (CREATE on `admin.configuration.ai-mcp`): the right was only checked when the token was created, so the tokens made before kept their access until they expired. The endpoint answers 401, as for a revoked token, and gives the access back if the right is given back before the token expires.
- The HTML an AI model writes keeps an image, a video or a sound only when it comes from a relative address or from a host of the shop: the host of `url_site`, of each sale unit, and of each language when every language has its own domain (`one_domain_foreach_lang`), their subdomains included. The browser loads a media as soon as the page shows and sends its address to the host that serves it, so a model that wrote data into the address of an image on another host handed it over without anyone clicking. `srcset`, which the sanitizer does not check, is dropped. An image the merchant wants from a CDN of another domain goes through the media library of the shop, or is added by hand after the generation. A project whose images are served by a CDN on another domain lists its host in the parameter `thelia.ai.media_hosts`.
- An API key an AI connection reads from a `THELIA_AI_*_KEY` or `THELIA_AI_*_TOKEN` environment variable is only sent to the address of the provider, or to the base URL the server sets next to it: `THELIA_AI_X_BASE_URL` for `THELIA_AI_X_KEY` and `THELIA_AI_X_TOKEN`, compared without its final slash. An administrator who held the AI right could name such a variable on a connection to an address of their choice, or move an existing connection there, and test it: the key the server holds left for that address, where a key saved in the settings has to be typed again when the address changes. The settings, the admin API, the connection test and the calls refuse any other address and say which variable to set.
- An AI connection code, the name of a tool a model or an MCP client calls and the name of a guardrail an administrator sets no longer accept a line break at their end: `$` matched before a final `\n`, so `"search_products\n"` passed as a tool name.
- `POST /api/front/customers` always answered 500 ("customer password is mandatory on creation"): the route now registers an account through the same path as the storefront registration form. Its body is `firstname`, `lastname`, `email`, `password` and the optional `langId` and `registrationToken`; the answer no longer carries the e-mail confirmation token.
- The sitemap no longer adds the products of a private drop to the shared file when a customer named on that drop regenerates it: the reserved sales are read for a visitor named on nothing, like the categories and the module rules.
- Front API: `confirmationToken` (e-mail confirmation token) is no longer returned by `GET/PUT /api/front/account/customers/{id}` nor by the `POST /api/front/customers` answer, and no longer appears in the front customer read schema of the OpenAPI document. The token now travels by e-mail only.
- The postal code rules of delivery zones (3.3.0) compare codes and patterns in one normal form: Unicode NFKC (full-width digits are digits), without spaces, dashes (`\p{Pd}` and the minus sign) or invisible format characters (`\p{Cf}`), with the digits of every script written in ASCII and the ASCII letters in upper case; what is left must be `A` to `Z` and `0` to `9` only, or the code has no normal form. A pattern holds the same characters, with `*` and `...`, and is 50 characters long at most. A typed code made only of spaces and dashes (a buyer typing `-` for no code), or an empty one, is a placeholder: a zone with an inclusion does not take it, a zone with exclusions only or without a rule does, and it is never named to the buyer; no postal code at all (no address yet, a cart estimated without one) is still taken by every zone. A code that cannot be checked, because it has no normal form or because PCRE gives up on a pattern with `*`, is refused by an exclusion and not taken by an inclusion; a rule written straight to the table with a pattern that cannot be read matches no code. Both are logged at the `WARNING` level, written once `tlog_level` is WARNING or lower. A rule refused for what was written (a pattern that can match nothing, a country the zone does not hold, a zone that does not exist) throws `Thelia\Domain\Shipping\ZipCode\Exception\InvalidZipCodeRuleException`, an `InvalidArgumentException` whose message a back office shows as is. See `docs/zip-code-delivery-zones.md`.
- `ShippingFacade::postalCodeWithoutCarrier()` names the postal code as it was typed but without its invisible format characters (direction marks and overrides, zero-width spaces), controls and line and paragraph separators, and does not name a code that holds a right-to-left character (a digit of N'Ko or Adlam), which would carry the text of the message around it. As in 3.3, it asks the price (`TheliaEvents::MODULE_DELIVERY_GET_POSTAGE`) of the carriers the postal code turned away as well as of those it lets through, to know whether the postal code is why no carrier is offered.
- A page rendered without an HTTP request (an e-mail sent by a Messenger worker, a console command or a script that boots the kernel, such as the order confirmation) no longer fails on its first loop without a `lang` argument with `BaseLoop::getMainRequest(): Return value must be of type Request, null returned`, which left the mail unsent. The loops fall back to the default language and the default currency of the shop, read the route parameters (`current`, `exclude_current`) as absent, and the loops that read the cart or the delivery choice of the visitor (`cart`, `payment`, `delivery`, `coupon` with `in_use`) answer empty. `BaseLoop::getMainRequest()` keeps its signature, in line with the compatibility promise; `findMainRequest()` and `findSession()` are its null-safe counterparts for loops of modules that may run in the same contexts. Without a session, the loops read the language the translator is set to, and `MailerFactory::createEmailMessage()` sets it to the language of the message for the time of the render (the customer's language for `sendEmailToCustomer()`), then puts back the previous one: a German customer of a French shop receives the texts of the loops in German. In an HTTP request nothing changes.
- A country added to a shipping zone from the back office is stored as a whole country (`country_area.state_id` NULL) instead of state 0, so delivery modules find the zone and the country can be removed again. `Action\Area::addCountry()` reads a state of `0` or none as no state. `3.4.0.sql` repairs the rows already stored with state 0.
- German catalog: the salutation of a customer reads `Anrede` (`Customer title`), not `Titel`, and the refusal of an administrator with an e-mail address already in use reads « mit dieser E-Mail-Adresse ». `Title` stays `Titel`.
- The refusals of a shipment (`ShipmentNotAllowedException`: quantity beyond what is left, line not shippable, shipment already left, order cancelled or refunded, unknown delivery module) are translated into the language of the back office or of the request, with French wording in the core catalog, and the French title of the refunded order status is « Remboursée ». `3.4.0.sql` changes the title only where the install wrote « Remboursé ».
- An order placed with a payment module that takes the stock at payment (such as Cheque) freezes the preorder state of its lines when it is placed, with the same rule as the stock movement (`PreorderRule`), so the confirmation e-mail carries the preorder mention and its restock date. Lines on the same sale element count what the lines before them take, in the order the payment takes them. Before, the line was only marked once the order was paid, after the e-mail had gone.
- `IntegrationTestCase::setUp()` forgets what an earlier test left in memory (default currency, language and country, session cart, order statuses, configuration), as `tearDown()` already did, so the unit and integration suites pass in a random order (`--order-by=random`) whatever test comes first.

## Performance

- The cart lines `attr()` serves (`offered_*`, `line_total_*`) read the products of the cart in one query, tax rule and title included, and take the ones the Propel instance pool already holds as they are instead of reading them again.

## Behaviour changes

- The provenance mark of a generative usage (AI Act, Article 50(2)) is off by default: a usage marks what it writes once the merchant turns **Mark generated content as made by an AI** on in Configuration > Artificial intelligence > Usages, and shows as not compliant until then. `ai_usage_setting.provenance_mark` defaults to 0 (`setup/update/sql/3.4.0.sql`, replayable); a usage whose settings were saved keeps the value saved. The notice of an interactive usage (Article 50(1)) stays on by default.
- `ShippingFacade::listValidMethods()`, `listValidMethodsAsResourceApi()` and `postalCodeWithoutCarrier()`, given no country and no address, read the country and the state on the cart's copy of its delivery address too, as `CartGuard::checkValidDelivery()` judges the order, where 3.3 read them on the customer address behind the copy: a customer address edited since it was chosen (another country, from the account) listed the carriers of a place the order does not leave for. `estimateCartPostage()` resolves the address as they do: it reads the state of the copy, estimates for the country, the state and the postal code of an `addressId` of the cart's customer given without a country, and ignores a `$state` given without a country, as the lists of carriers always did. `GET /api/front/delivery_modules` (`DeliveryModuleProvider`) lists on the copy for a cart that has a delivery address, unless the request names another address of the cart's customer than the one the copy was taken from; an address of someone else, any address for a guest (whose row other buyers share), or an id that names none leaves the list on the copy, and without a copy an address that is not the customer's lists the carriers of the shop's default country. A delivery module still receives the customer address behind the copy in `DeliveryPostageEvent::getAddress()`: a module that prices on the address (postal code, city, coordinates) reads the cart's copy, `$cart->getCartAddressRelatedByAddressDeliveryId()`, as GeolocatedDelivery does.
- `AddressService::getDeliveryAddress()` reads the `addressId` of the request through `AddressService::requestedAddressId()`: the first of the route, the body and the query string that holds a value, a strictly positive decimal integer (an int above zero, or digits without a sign, a space or a leading zero). An id it cannot read (zero, negative, signed, with leading zeros or spaces, a boolean or a float of a JSON body, text) now falls back on the address the cart's copy of the session was taken from, as a request without an id does, where it gave the default address of the customer; an empty route attribute no longer hides the id of the body or the query string.
- An `addressId` passed to `ShippingFacade::listValidMethods()`, `listValidMethodsAsResourceApi()` or `estimateCartPostage()` gives its postal code to the postal code rules only when it is an address of the cart's customer other than the one the cart's copy was taken from, which the copy judges as `CartGuard` does. A guest's own row no longer counts: a guest row is reused by whoever types the same e-mail address. Given without a country, such an address is no longer handed to the modules in `DeliveryPostageEvent` either: the list is the one of the cart, as without an `addressId`.
- Removing a country from a delivery zone (`TheliaEvents::AREA_REMOVE_COUNTRY`) deletes its postal code rules in the same transaction as the removal, and logs the rules deleted at the `NOTICE` level, written once `tlog_level` is NOTICE or lower ("Country 12 left shipping zone 3: 2 postal code rule(s) deleted with it (excluded 20*, included 75001...75020).").
- An order that reaches a paid status coming from an unpaid one now gets a succeeded capture line of its total in `order_payment_transaction`, authored by the payment module named on the event or on the order, even when an administrator marks it paid by hand (the line then names that administrator in `admin_id`), carrying `order.transaction_ref` as its provider reference. Cheque, FreeOrder and every module that does not implement `PaymentModuleWithCaptureInterface` get it without a change; a module that does, and answers `supportsDeferredCapture()`, is left to write its own lines, and no line is written when the journal already holds an authorization or a capture. An order of such a module that reaches a paid status again after a refund gave all of it back, with a net captured amount of zero, gets a new capture of its total. Refunded, it gets a refund of everything the journal still counts as taken, even when a partial refund exists already, unless a refund still awaits its answer; that line carries the error code `refunded_status`. The listener runs at priority 4, after the core listeners of the status, and logs its failures instead of throwing. A fresh install seeds an eighth order status, `awaiting_capture`, equivalent to `not_paid`; a theme or a module listing the statuses sees one more.
- The checkout (`OrderFacade::findUnpaidOrderOf()` and the session's paid-cart check) now reads `Order::isPaymentSecured()` instead of `isPaid(false) || isRefunded(false)`: an order on hold for capture, or whose journal still holds an authorized or pending amount, is no longer handed back as the unpaid order of its cart, and its cart is consumed.
- `OrderHistoryActorResolver`: outside the back office, a module that names itself is now the author of the order history and payment journal lines over an administrator in session; a back-office gesture made through a module stays the administrator's. `OrderHistoryActorResolver::__construct()` takes an optional `Symfony\Component\HttpFoundation\RequestStack` as a third argument.
- A move between two statuses that both stand for `not_paid` (`not_paid` and `awaiting_capture`) no longer touches the stock, and the stock-on-creation flag of the payment module now holds until the order leaves those statuses, where any second status used to drop it (`Order::isStockStillGovernedByCreation()`, which an order edit reads too).
- The failed-payment cancellation of the checkout (`CheckoutPaymentService::cancel()`) refuses an order whose payment is secured, an order on hold for capture included.
- A `PaymentException` thrown by a module's `capture()` or `voidAuthorization()` no longer settles the line as failed: only a `PaymentRefusedException` does, with the code of the provider when the module builds it with `PaymentRefusedException::withProviderCode()` and no error code otherwise. Any other exception leaves the line pending and reaches the caller wrapped in a `PaymentProviderUnreachableException`.
- `recordCapture()`, `recordRefund()` and `recordVoid()` refuse an outcome, succeeded or failed, reported without the provider reference, and `settle()` a succeeded one; a reference a line carries is never replaced, and one longer than 100 characters, or carrying a line break, a control or a formatting character, is refused.
- `Thelia\Action\Order::updateStatus()` reads the status of the order under a row lock and decides the transition and the stock on it, not on the object the event carries. `OrderEvent::expectStatus()` makes a status change conditional: when the order no longer has the expected status, nothing is written and the event stops. The payment journal moves orders this way.
- The order object given to `PaymentTransactionRecorder` is no longer reloaded: listeners of `ORDER_PAYMENT_TRANSACTION_RECORDED` receive a fresh copy, and a caller that reads the status after recording a line reads the order again.
- When the order object carried by `ORDER_UPDATE_STATUS` holds a status the order no longer has, `Thelia\Action\Order::updateStatus()` sets the current one on it before deciding, and the order history records that one as the status left. A transition the graph refuses no longer rolls back the transaction it opened (nothing was written), so a caller dispatching inside a transaction of its own can still commit it; an order that no longer exists is refused with an `InvalidArgumentException`. Dispatching `ORDER_UPDATE_STATUS` inside an open transaction is discouraged: the order row stays locked until the caller commits.
- `Order::isPaymentSecured()` also answers true when the journal holds money taken and not given back, whatever the status: a payment marked paid by mistake is corrected by a refund, not by setting the order back to not paid.
- One rounding rule for the lines of an order, written once in PHP (`Thelia\Domain\Pricing\OrderLineRounding`, read by `Order::getLineAmounts()` for the sales journal and by `RefundAmountCalculator`) and once in SQL (`Thelia\Domain\Order\Sql\OrderAmountSql`, read by `Order::getTotalAmount()`, the order exports and the sales report). `OrderAmountSql::lineTotalUnderRule()` writes a line under a rule known in advance: refunding every line of an order gives back, to the cent, the goods it charged, on PHP 8.3 and 8.4 alike. Three amounts change. Under the sum of roundings, a refund rounds each tax of a line to the cent, as the order did, where it rounded their sum: a line of 10.00 with two taxes of 0.125 was charged 10.26 and refunded 10.25. An order frozen by the 2.4 upgrade is refunded without rounding its unit price or its line, as it was totalled: 300 g at 0.005678 with 0.000312 of tax was charged 1.80 and refunded 3.00. The order export and the sales report read the quantity of such an order as stored, as `Order::getTotalAmountLegacy()` does, where they rounded it to three decimals. `Order::getLineAmounts()` reads the quantity at three decimals and rounds through `MoneyRounding`, as the order total does.

## Breaking changes

- Price lists, assortments and price display. These services take new arguments with no default, after their existing ones: `Thelia\Api\EventListener\EffectivePriceListener` and `Thelia\Api\Service\DataAccess\ProductSaleElementsAccessService` (`PriceVisibilityResolver`, `PriceTierPublisher`), `Thelia\Api\EventListener\EffectivePriceCollectionWarmer` and `Thelia\Api\Bridge\Propel\Filter\CustomFilters\ProductFilter\ProductPriceOrderFilter` (`PriceVisibilityResolver`), and the `brand` loop `Thelia\Core\Template\Loop\Brand` (`CatalogRestrictionResolver`, `CurrentCustomerProvider`). A module that builds or extends one of them passes the new arguments. A headless client reads `price`, `promoPrice` and their untaxed figures of a sale element as nullable: they are `null` when the shop does not show the price to the caller, with `priceDisplayMode` and `purchasable` telling why. For the same reason `Thelia\Api\Resource\ProductPrice::getPrice()` and `getPromoPrice()` return `?float` instead of `float`, and their setters accept `null`.
- `Thelia\Domain\Order\EventListener\RecordOrderHistoryListener::rememberStatusBeforeChange()` is removed. The order history reads the status an order left from `OrderEvent::getPreviousStatusId()`, which `Thelia\Action\Order::updateStatus()` sets from the status read under the row lock of the order. A module that called the method, or relied on that listener at priority 192 of `ORDER_UPDATE_STATUS`, reads `getPreviousStatusId()` once the status has changed.
- Stock signals and reservation events. `Thelia\Domain\OrderReturn\Service\StockIncrementer::incrementInAscendingId()` returns the list of `StockLevelChange` it made (it returned nothing); a subclass that overrides it returns them. `Action\OrderReturn`, `Model\Cart::duplicate()`, `FreeProduct`, `StockReservationPurger` and `CartPurger` take an optional last argument (the announcer or the reservation service): a caller that does not pass it dispatches no reservation event.
- Stock reservation and preorder. `StockDecrementer::decrement()` returns a `?StockMovement` (it returned nothing) and takes a last `float $reservedByOtherCarts = 0.0`; `decrementAll()` is added and the protected `applyTake()` is the method a subclass overrides. `Thelia\Action\Order::updateQuantity()` (protected) returns the `list<StockLevelChange>` it made. The constructors of `PSEFacade` (`StockLevelAnnouncer`), `CheckoutFacade` (`StockReservationService`), `ProductSaleElementsAccessService` (`VisitorSellableStock`) and `TheliaSchedule` (the cron of the purge) take a required argument: a subclass that overrides one declares it and passes it to `parent::__construct()`. Optional arguments are added last to the constructors of `Action\Cart`, `Action\Order`, `Action\ProductSaleElement`, `OrderFacade`, `OrderProcessor`, `AdjustStockAction`, `AvailabilityFilter`, `FrontCartItemProcessor`, `QuickOrderFacade`, `OfferedCartLineService`, `CartLineAvailability`, `BundleComponentReader`, `Form\CartAdd` and the `cart` loop, and to `CartLineAvailability::forLine()` and `BundleComponentReader::read()`. `StockShortageException` is no longer final and takes an optional message; `BundleComponent` takes a last `bool $unlimited = false`. When the reservation is on, the steps of `CheckoutFacade` (addresses, modules, `validateForOrder()`) may throw `StockReservationRefusedException` or `StockReservationConflictException`, both `StockShortageException`, and `holdStock()` called inside a transaction of the caller throws a `LogicException`. The `adjust_stock` decrease of an order status leaves to the other carts what they hold and flags the line as a preorder. The admin operations of `/api/admin/product_sale_elements` write through `ProductSaleElementsStockProcessor`. A change of order status locks the `order` row first, then the stock rows in ascending id, on every path (one more query), and a deadlock (1213), or a row changed since it was read on MariaDB 11.6 and later (1020), is refused with `OrderStatusChangeConflictException` (409 on the API) instead of failing; a change of status another request already made is not applied twice; `Action\Order::updateQuantity()` takes an optional fourth `?GetStockUpdateOperationOnOrderStatusChangeEvent`, which an override declares too, and the constructors of `Action\Order` (`?PaymentStockLock`) and `AdjustStockAction` (`?EventDispatcherInterface`) take one more optional argument. Through the admin API the stock rows an `adjust_stock` decrease takes are locked before any read; another caller that opens a transaction and reads before changing the status still locks them after its reads. `product_sale_elements.quantity` may go below zero for a sale element on preorder; a module that read it as what can be sold reads `SellableStock` instead. The `cart` loop `STOCK` is what the line can still be raised to, and `CartLineAvailability` answers unlimited when the shop does not check its stock, packs included. `Action\ProductSaleElement` refuses a negative preorder limit or threshold. `LOW_STOCK_THRESHOLD` is only output by the `product_sale_elements` loop in the back office.
- `Thelia\Domain\Promotion\Coupon\Type\CouponInterface` declares `getPriority(): int` and `isStopProcessing(): bool`. A promotion type that extends `CouponAbstract` inherits them (priority 0, no stop); one that implements the interface directly has to add them. `CouponManager::__construct()` takes an optional `PromotionSelector` as its last argument.
- The promotion stacking changes one Flexy component. `FlexyBundle\Components\Organisms\Summary\Checkout::__construct()` takes `FlexyBundle\Service\ExcludedPromotionsReader` as its last argument. A child theme that overrides this constructor declares the new argument and passes it to `parent::__construct()`; one that does not override it has nothing to change.
- A headless client that read the promotions from `GET /api/front/coupons`, `GET /api/front/coupons/{id}` or `GET /api/front/coupons/{code}/by-code` no longer finds them (404): those operations are removed. A customer enters a code through the cart. `Thelia\Api\Resource\Coupon` is no longer an API resource, and its constants `GROUP_FRONT_READ` and `GROUP_FRONT_READ_SINGLE` are removed: a module that cites them, extends the resource through a resource addon or builds its IRI has to drop that use.
- An AI connection that reads its key from a `THELIA_AI_*_KEY` or `THELIA_AI_*_TOKEN` variable and calls a base URL of its own (an OpenAI-compatible server, a self-hosted Ollama, a proxy) stops at its next call, its next test and its next save, with a message that names the variable to set. Set `THELIA_AI_X_BASE_URL` to the base URL of the connection, next to `THELIA_AI_X_KEY` (or `THELIA_AI_X_TOKEN`), where the server sets its variables. A connection that calls the usual address of its provider, or whose key is saved in the settings, has nothing to do.
- Express payment adds a constructor argument to two services. `Thelia\Domain\Checkout\CheckoutFacade::__construct()` and `Thelia\Api\State\Processor\CheckoutPlacementProcessor::__construct()` take `Thelia\Domain\Checkout\Service\ExpressPaymentCheckoutGuard` as their last argument, without a default. A module instantiating one of them itself has to pass it; a module reading it from the container has nothing to do.
- Express payment changes one Flexy component. `FlexyBundle\Components\Organisms\NextButton\Base::__construct()` takes `Symfony\Component\DependencyInjection\ContainerInterface` after `FlexyBundle\Service\DeliveryDateBridge`, before the `stepProviders` iterable. A child theme that overrides this constructor declares the new argument and passes it to `parent::__construct()`; one that does not override it needs nothing, the component is autowired.
- Product bundles add constructor arguments, with no default, to services a module may build itself: `Thelia\Action\Product::__construct()` takes `Thelia\Domain\Catalog\Bundle\BundleCompositionService`; `Thelia\Domain\Order\OrderFacade::__construct()` takes `Thelia\Domain\Order\Service\BundleOrderPlanner` and `Thelia\Domain\Catalog\Bundle\BundleComponentReader`; `Thelia\Api\Service\DataAccess\AttributeAccessService::__construct()` takes `BundleOrderPlanner` and `Thelia\Domain\Catalog\Bundle\BundleCatalogState`; `Thelia\Domain\Pricing\PricingActivityChecker::__construct()` takes `BundleCatalogState`; `Thelia\Api\Service\DataAccess\ProductSaleElementsAccessService::__construct()` and `Thelia\Domain\QuickOrder\Service\ReferenceResolver::__construct()` take `Thelia\Domain\Catalog\Bundle\BundleDisplayedStock`; `Thelia\Api\State\Processor\FrontCartItemProcessor::__construct()` takes `Thelia\Domain\Cart\Bundle\CartLineAvailability` and `Thelia\Domain\Cart\Bundle\CartCompositionResolver` in place of the optional `SaleUnitAvailableStock`. The other constructors the bundles touch only gain optional arguments at their end. Services built by the container need nothing.
- Front API: the `confirmationToken` field is removed from the customer read representation (`/api/front/account/customers/{id}`). A client that read it from there must use the link sent by e-mail.
- The result extensions of the Propel collection provider (`QueryResultCollectionExtensionInterface::getResult()`) no longer all run, the last answer winning: the first one that answers something other than `null` is served, in the order of `getDefaultPriority()`. The pagination extension has the priority -100, so it is asked last: an extension of a module at the default priority (0) is asked, and served, before it.
- Every customer row needs a group: `customer.customer_group_id` is required and has no default in the database. A customer created through the model gets the default group (`Customer::preInsert()`); a module or an import that inserts into `customer` with SQL must set the column. The new `admin.customer.group` right is granted to no existing profile: only super administrators reach the customer groups until it is given.
- New constructor arguments. A project or a module that extends, decorates or builds one of these classes passes the new arguments: `Action\Cart` (`CartLinePricer` instead of `EffectivePriceResolver`, and an optional `CartLineVisibility`), `Action\Customer` (`CustomerGroupAssignment`), `Action\Order` (`CustomerGroupPaymentPolicy`), `Action\Category` (`CategoryVisibility`, new constructor); the loops `Category`, `CategoryPath`, `CategoryTree`, `AssociatedContent`, `Image`, `Document` and `Payment` (new constructors), `Product` and `ProductSaleElements` (`VisitorPriceReader` instead of `EffectivePriceCatalog`, and `CurrencyConverter`); `EffectivePriceListener` and `EffectivePriceCollectionWarmer` (`VisitorPriceReader` and `ProductTaxedPriceResolver`, the activity checkers and the customer provider removed), `ProductPriceCurrencyListener` (`CurrencyConverter`), `PriceFilter` (`VisitorPriceReader` only), `ProductPriceOrderFilter` (new constructor), `ProductSaleElementsAccessService` (`VisitorPriceReader` and `ProductTaxedPriceResolver` instead of `TaxEngine`, `SecurityContext` and `EffectivePriceCatalog`); `ResourceCache` (`CatalogActivityProbe` and `CustomerGroupResolver`, required, inserted before the optional arguments, which also gain `CategoryVisibility`, `CurrentCustomerProvider`, `ProductTaxedPriceResolver` and `ProductPriceCurrencyListener`), `SharedCacheInvalidator` (`ResourceCacheInvalidationListener` instead of `ResourceCache`), `SharedCachePolicy` (`CatalogActivityProbe` instead of `PricingActivityChecker`); `CartGuard` (`CustomerGroupPaymentPolicy` and `CartLineVisibility`), `PaymentModuleService` (`CustomerGroupPaymentPolicy`), `CheckoutPaymentService` (`CustomerGroupPaymentPolicy`, `CartPriceGuard`, `RequestStack`, `CartGuard`), `CheckoutSelectionProcessor` (`CustomerGroupPaymentPolicy`), `CartProductVisibilitySubscriber` (`CartLinePricer`, `PricingActivityChecker`, `PostageHandler`), `OrderFactory` (`CustomerGroupResolver`, `CartPriceGuard`, `CustomerDiscountRate`), `OfferedCartLineService` (`CartLinePricer`, before the optional checker), `ReferenceResolver` (`CustomerPriceContextInterface` instead of `EffectivePriceCatalog`); `EffectivePriceCatalog` (no more `SaleAudienceChecker` nor `SaleUnitPricingActivityChecker`), `PricingActivityChecker` (`CatalogActivityProbe` and `CustomerDiscountRate` instead of `SaleAudienceChecker`, and the optional `SaleUnitPricingActivityChecker`), `SaleAudienceChecker` (`CatalogActivityProbe`, `CustomerGroupResolver`), `ReservedSalePriceResolver` (`CurrencyConverter` and `SaleAudienceChecker`), `SaleUnitPriceResolver`, `BasePriceLoader` and `ProductShippingRuleQuoter` (`CurrencyConverter`); in the Flexy theme, `FlexyBundle\Service\SitemapGenerator` (`ProductVisibility` and `CategoryVisibility` instead of `ReservedSaleVisibility`).
- `PricingActivityChecker` answers from `CatalogActivityProbe`, and its `reset()` forgets what the probe and the discounts of the customers read. `hasVisitorDependentPricing()` is also true when a group has a price of its own or a discount. `mayPriceBeyondCatalog()`, `pricesDependOnWhoIsAsking()`, `hasCustomerGroupPrices()`, `hasDiscountedCustomerGroup()` and `hasDiscountedCustomer()` are new.
- `FilterService::filterTFilterWithRequest()`, `filterTFilterWithContext()`, `filterWithTFilter()`, `getCategoriesRecursively()` and `CategoryFilter::filter()` take an optional last `bool $openToVisitorOnly`; `Category::countAllProducts()` two optional arguments after `$productVisibility`, `?ProductVisibility $visibleToVisitor` and `array $closedCategoryIds` (the signature was `countAllProducts($productVisibility = true)` before 3.4.0; callers are unaffected, a subclass overriding it declares them). A subclass that overrides one of them declares the argument.
- Prices change for customers who have a discount or a group that prices anything: the product loops, the front API and the cart apply the group price, the group discount and the discount of the customer read from the database, and the front API applies the discount of the customer, which it left out. A price converted from the default currency follows `rate / default rate` everywhere, which moves the loops, the price facet and the price sort of a shop whose default currency rate is not 1.
- The `order` loop computes `TOTAL_AMOUNT` (untaxed, postage included, discount taken off) and `TOTAL_TAX` through `Order::getTotalAmountWithoutTaxesWithShipping()` and `Order::getTotalTaxAmount()`, each rounded to the cent so that `TOTAL_AMOUNT + TOTAL_TAX = TOTAL_TAXED_AMOUNT`; they may differ by a cent from the figures of earlier versions. `BEST_PRICE_TAX` of the `product` loop returned a wrong amount for a product not on promotion (an operator precedence error), and is fixed.
- The payment of a cart whose line prices moved since they were written is refused once with `CartPricesChangedException` (409 Conflict with the message on the checkout API) after the lines, the discount of the automatic promotions and the postage are priced again. A front office that places orders shows the message and the cart again; the next attempt goes through.
- `CustomerGroup::preDelete()` throws `DefaultCustomerGroupProtectedException` for the default group; a module that deletes groups catches it. The categories and payment modules of a deleted group go with it and nothing else is refused.
- The data access cache (`ResourceCacheInvalidationListener::clear()`) and the purge of `SharedCacheInvalidator` no longer flush the pool at once: they mark it, and it is flushed at `kernel.terminate`, at `console.terminate` or at the end of a Messenger message (handled or failed). The keys of the price paths change, so the pool starts cold after the upgrade.
- A discount rate outside 0 to 100 on a customer or a group is refused at write (`InvalidCustomerDiscountException` on `CUSTOMER_CREATEACCOUNT`, `CUSTOMER_UPDATEACCOUNT` and `CUSTOMER_UPDATEPROFILE`, 422 on the admin API) and ignored at read (it used to be capped, or applied as stored). A module that dispatches those events with a rate outside the range catches the exception.
- The back-office themes and the document templates read figures that exist from 3.4.0 only (`TOTAL_AMOUNT_AFTER_DISCOUNT`, `TOTAL_TAXED_AMOUNT_AFTER_DISCOUNT`, `TOTAL_GOODS_AMOUNT`, `TOTAL_TAXED_GOODS_AMOUNT`, `CUSTOMER_GROUP_*`). The four official themes, Flexy 1.4.0, back-office (`default-twig`) 1.4.0, e-mail 1.4.0 and PDF 1.5.0, require `thelia/core ^3.4` and are updated together with the core.
- The body of `POST /api/front/customers` is `firstname`, `lastname`, `email`, `password` and the optional `langId` (an integer) and `registrationToken`; `customerTitle` and a `lang` IRI are no longer read. The route used to answer 500 on every call, so no working client sends the old body.
- A module that dispatches `TheliaEvents::CART_ADDITEM` for a product the customer's group or a catalog rule hides now receives a `ProductNotAvailableException`, as an addition by any other path does.
- `Thelia\Api\Resource\ProductSaleElements::$quantity` is a float, and `getQuantity()` and `setQuantity()` return and take a float, since a combination sold by measure keeps a stock with decimals: a class that extends the resource and overrides them, or reads the getter into an `int`, has to follow. The JSON `quantity` of a combination may carry decimals, and the front read of a combination under a sale unit serves the stock of the unit as it is, no longer cut down to a whole number.
- `Thelia\Core\Event\Cart\CartEvent::getQuantity()` returns `?float` instead of `?int`, and `setQuantity()` no longer cuts the quantity to a whole number: a listener that compares it with `===` to an integer, or passes it to a parameter typed `int`, has to follow. `CartItemAddDTO` and `CartItemUpdateQuantityDTO` take a `float` quantity, so callers passing an `int` are unaffected.
- `Thelia\Model\Order::getTotalAmount()` rounds the total and the tax of an order to the cent (orders frozen by the 2.4 upgrade excepted), and the order export rounds its totals the same way. An order of whole quantities totals the same amounts; an order whose quantities carry decimals is charged as the cart showed it, 18.53 where 18.525 was returned. The line totals of a cart (`CartItem::getTotalPrice()`, `getTotalTaxedPrice()`, their promo and real variants, hence the `cart` loop and the `calculated*` totals of the API cart lines) and the refunds of a return (`RefundAmountCalculator::lineRefundForProduct()`, `compute()`, the `refund_amount` of a return line) are rounded half up to the cent as well, so that 1.25 kg at 14.82 shows and refunds the 18.53 charged, where a currency formatter rounding half to even printed 18.52. A total of several lines still rounds their sum, as the order does: two such lines show 18.53 each and total 37.05, the amount charged and refunded. Code that adds up cart lines reads `CartItem::getSummedTotalRealPrice()` and `getSummedTotalRealTaxedPrice()`, and a return of several lines is priced by `RefundAmountCalculator::linesRefund()`; adding up the rounded line totals can come one cent above what was charged. The cart, the order and its lines, the coupons, the postage tax breakdown, the refunds and the price per reference unit round to the cent through `Thelia\Domain\Pricing\MoneyRounding::toTheCent()`, which brings it back to six decimals before rounding it half up, as the order total does in SQL: PHP 8.4 dropped the pre-rounding of `round()`, and 0.7 kg at 0.75 (0.52499999… as a float) came to 0.52 there where PHP 8.3 charged 0.53. The cart, the order, the refund and the documents now give the same cent on PHP 8.3, 8.4 and 8.5, orders placed before the line totals were rounded included. `Thelia\Model\Product::createProductSaleElement()` takes a `float` stock. A stock with more decimals than its combination is sold with is now refused (`QuantityRefusedException`) by `Thelia\Action\ProductSaleElement` and `PSEFacade`, where it was stored, or cut to a whole number by the generation of combinations: a module that writes stocks with decimals gives the combination its decimals first. The order line export has a `unit` column after `quantity`.
- Under rounding of sums (`order_rounding_mode`), `Order::getTotalAmount()` and the order export round each line total as a decimal. The quantity column is a binary floating point number, and 3 x 1.005 or 1.25 x 14.82 were rounded from 3.01499… and 18.52499… to 3.01 and 18.52, where the cart charges 3.02 and 18.53. An order placed after the update totals such a line as the cart showed it. The orders already placed keep the total they were invoiced with: the `3.4.0.sql` update script writes the highest order id in the new `last_float_line_rounding_order_id` variable (0 on a new shop), and `ConfigQuery::isOrderWithFloatLineRounding()` tells the orders up to it; an order read with a text promotional price keeps its total too.
- The quantities sold by measure change Flexy classes. `FlexyBundle\Components\Layouts\ProductDetails\Base::getRemainingStock()` returns an `int|float`, a `float` once the combination is sold by measure, and `CartItemDto::$stock` loses its type for the same reason (a live prop cannot be typed `int|float`). `FlexyBundle\DTO\ProductSaleElementDTO::$quantity`, `CartItemDto::$quantity`, `OrderProductDTO::$quantity` and `FlexyBundle\Components\Organisms\AddToCartToast\Base::$quantity` (now `?float`) are floats. `FlexyBundle\Components\Organisms\Cart\Base` takes the quantity as a `float` in `onQuantityChanged()`, `minus()`, `plus()`, `restoreCartItem()` and the protected `dispatchQuantityChange()`, and moves a line by the step of its combination where it moved it by one. `Cart\Base::getTotalItems()`, `Summary\Order::getItemCount()` and the counts of `CartButton\Base` and `Summary\Checkout` give the number of lines, not the sum of the quantities, once a line is sold by measure. A child theme that overrides one of these methods or reads one of these properties into an `int` has to follow. The constructors of `Cart\Base`, `CartButton\Base`, `Summary\Checkout`, `AddToCartToast\Base` and `Layouts\ProductDetails\Base` take one new optional argument last, so a child theme that overrides them needs nothing.
- The back-office search changes the public methods of two classes of the `default-twig` theme. `BackOfficeDefaultTwigBundle\Repository\SearchRepository::findProducts()`, `findCustomers()` and `findOrders()` are private, and `findCategories()`, `findFolders()`, `findContents()` and `findBrands()` are removed: a module reads a group with `find(SearchGroup $group, SearchTerm $term, string $locale, string $fallbackLocale, int $offset = 0)`, which returns a `SearchGroupResult` (the rows of the page as arrays, and the total) instead of a Propel collection. `SearchResultsPresenter::buildResults()` takes the fallback locale as a third argument, with no default, then an optional `?SearchGroup $only` and `int $page`, and its `groups` entry holds `SearchGroupResult` objects. `findSellableCombinations()`, used by the order editor, keeps its signature.
- `Thelia\Action\Cart::refreshCartItemPrices()` (protected, in a class that is not final) takes an optional third argument, `bool $bundleLinesOnly = false`. A subclass that overrides it with the 3.3 signature, `(CartModel $cart, CurrencyModel $currency)`, no longer loads: it declares the argument.
- `Thelia\Domain\Sale\ReservedSaleProductRule::visibleProductClause()` takes an optional second argument, `bool $defaultVisitor = false`. A subclass that overrides it declares the argument.
- `Thelia\Core\EventListener\ModelConfigListener` is no longer `readonly`. A subclass declared `readonly class` no longer loads: drop the modifier on the subclass.
- The protected property `Thelia\Core\Event\Cart\CartEvent::$quantity` is a `?float` where it was a `?int`. A subclass that redeclares it declares `?float`.

## Deprecations

- `Thelia\Domain\Shipping\ZipCode\ZipCodePattern::normalize()` is deprecated and keeps its 3.3 behaviour (spaces and dashes removed, ASCII letters in upper case, always a string). Use `ZipCodePattern::normalForm()`, which folds compatibility characters and returns `null` for a code that has no normal form: empty once its spaces and dashes are removed, keeping a character outside `A` to `Z` and `0` to `9` once folded, or not valid UTF-8. A caller that uses it checks for `null`, or calls `matches()`, which judges such a code itself. See `UPGRADE-3.4.md`.

# 3.3.3

Patch release of the 3.3 line. It adds an extension point that lets a module narrow the products the facets of a listing are counted on, so that they match a listing that shows only part of the catalogue. It ships `setup/update/sql/3.3.3.sql`, which only records the version.

A module that implements `FacetScopeInterface` requires `thelia/core` `>=3.3.3`: the interface does not exist in 3.3.0 to 3.3.2.

## API

- A module narrows the products the facets of a listing are read from, apart from the visibility rules, with a class that implements `Thelia\Api\Bridge\Propel\Filter\CustomFilters\FacetScopeInterface` (autoconfigured, tag `api.thelia.facet_scope`). `FilterService` calls `restrict(ModelCriteria $query, string $resource)` of each scope next to the product visibility, for the narrowed set and for each set relaxed of a checked group, so that a value held only by a product the listing does not show is neither offered nor counted. The condition is added with `where()` and costs no statement of its own; a shop that declares no scope runs the statements it ran before. `FilterService` takes the scopes as a new last constructor argument, optional.

# 3.3.2

Patch release of the 3.3 line. It narrows two more resources of the admin API to the sale units of a restricted administrator and stops the tax calculator from reading the same tax titles again and again. It ships `setup/update/sql/3.3.2.sql`, which only records the version.

## Security

- An administrator restricted to some sale units no longer reads the cart addresses and the order payment parts of the other units. `GET /api/admin/cart_addresses` listed the delivery and invoice addresses of every cart, carts of other units and carts with no unit included, and `GET /api/admin/order_payment_parts` the payment parts of every order. Both are now bounded like the other resources of the restriction: a collection leaves the other rows out and an item answers 404. An administrator attached to no unit and a superadministrator see everything, as before.

## Performance

- Listing the taxes of a line reads the title and description of each tax by primary key, which Propel answers from its instance pool after the first read of a request. Each call used to query `tax_i18n` again: a cart of 5 lines on a shop with a custom cart total read it about 160 times. The title falls back on the default language, then on the `DEFAULT TITLE` placeholder, as before.

# 3.3.1

Security release of the 3.3 line. It closes a way around the guard of the MCP endpoint, tightens the AI layer (limits of anonymous visitors, keys read from the environment, MCP tokens, media in generated HTML, private network, JSON Schema patterns) and stops an empty file field from answering a 500. It ships `setup/update/sql/3.3.1.sql`, which only records the version.

## Security

- [GHSA-g445-rq89-gwjx](https://github.com/thelia/thelia/security/advisories/GHSA-g445-rq89-gwjx) — the guard of the MCP endpoint compared the path as the client wrote it with `/api/mcp`, while the router matches it once decoded. A request to `/api/%6Dcp` reached the endpoint without the guard, so the holder of an MCP token could send a JSON-RPC batch, run every call of it for one request counted by the rate limiter of the token, and send a body over 256 KiB. The guard now reads the decoded path through `Thelia\Core\HttpFoundation\RequestPath`, and a test of the core fails on any new decision taken on `Request::getPathInfo()`. The shared cache reads the decoded path too, so a never shared address stays personal whatever letter is encoded.
- An anonymous visitor of a `public` AI usage is counted by their IP address as well as by their session. A session starts with each request that comes without its cookie, so a visitor who never sent the cookie back started a new count at each request, past the limits of the usage (10 requests a minute and 100 a day by default) and up to its monthly budget. The address is the one `Request::getClientIp()` gives, behind the trusted proxies, kept as an HMAC like the session, and both counts take the figures of the usage: visitors behind one shared address (an office, a mobile network) share its count. `AiActor::visitor()` takes the HMAC of the address as an optional second argument (`AiActor::$addressHash`); an actor a module sets in `AiRequest::$actor`, a command and a worker are counted as before.
- A `pattern` of the JSON Schema of an AI answer or of the arguments of an AI tool no longer accepts a line break after the value it ends on: `$` matched before a final `\n`, which JSON Schema does not allow, so `"14.90\n"` passed the pattern of the price `thelia_update_product_price` takes.
- An AI connection allowed to reach the private network no longer reaches the metadata service of the cloud through another address than the link-local one: an IPv4 address written as IPv6, mapped (`[::ffff:169.254.169.254]`) or compatible (`[::169.254.169.254]`), the address AWS serves it at over IPv6 (`fd00:ec2::254`) and the one of Alibaba Cloud (`100.100.100.200`) are refused like `169.254.169.254`. A connection to the LAN, to `localhost` or to `[::1]` works as before; an IPv4 address of the LAN written as a mapped IPv6 address is refused, write it as IPv4. Webhooks and the connections that stay on the public network already refused all of these.
- An MCP token stops working as soon as its administrator loses the right to create one (CREATE on `admin.configuration.ai-mcp`): the right was only checked when the token was created, so the tokens made before kept their access until they expired. The endpoint answers 401, as for a revoked token, and gives the access back if the right is given back before the token expires.
- The HTML an AI model writes keeps an image, a video or a sound only when it comes from a relative address or from a host of the shop: the host of `url_site`, of each sale unit, and of each language when every language has its own domain (`one_domain_foreach_lang`), their subdomains included. The browser loads a media as soon as the page shows and sends its address to the host that serves it, so a model that wrote data into the address of an image on another host handed it over without anyone clicking. `srcset`, which the sanitizer does not check, is dropped. An image the merchant wants from a CDN of another domain goes through the media library of the shop, or is added by hand after the generation. A project whose images are served by a CDN on another domain lists its host in the parameter `thelia.ai.media_hosts`.
- An API key an AI connection reads from a `THELIA_AI_*_KEY` or `THELIA_AI_*_TOKEN` environment variable is only sent to the address of the provider, or to the base URL the server sets next to it: `THELIA_AI_X_BASE_URL` for `THELIA_AI_X_KEY` and `THELIA_AI_X_TOKEN`, compared without its final slash. An administrator who held the AI right could name such a variable on a connection to an address of their choice, or move an existing connection there, and test it: the key the server holds left for that address, where a key saved in the settings has to be typed again when the address changes. The settings, the admin API, the connection test and the calls refuse any other address and say which variable to set.

## Fixed

- A form whose file field sits at the top level of the request (`<input type="file" name="archive">`) and is left empty no longer answers a 500: the request taken over from Symfony leaves the empty field out instead of refusing it.

## Upgrading from 3.3.0

- An AI connection that reads its key from a `THELIA_AI_*_KEY` or `THELIA_AI_*_TOKEN` variable and calls a base URL of its own (an OpenAI-compatible server, a self-hosted Ollama, a proxy) stops at its next call, its next test and its next save, with a message that names the variable to set. Set `THELIA_AI_X_BASE_URL` to the base URL of the connection, next to `THELIA_AI_X_KEY` (or `THELIA_AI_X_TOKEN`), where the server sets its variables. A connection that calls the usual address of its provider, or whose key is saved in the settings, has nothing to do.
- The HTML an AI model writes no longer loads an image, a video or a sound from a host that is not the shop's. A shop whose media live on a CDN under another domain lists that host in `thelia.ai.media_hosts`.
## Upgrade notes

- The payment capture right `admin.order.payment-capture` is created by `3.4.0.sql` and granted to no profile: after the update only the superadministrator captures payments. Grant it, with create access, to the profiles that should.

# 3.3.0

Third minor of the 3.x line. 746 commits since 3.2.0. The version number follows the update script this release ships, `setup/update/sql/3.3.0.sql`, which creates the tables of the sale units, the order shipments, the delivery dates and slots, the shipping rules of the products, the payment parts of an order, the background jobs, the webhooks and the AI layer with its tools.

## Multi-shop (sale units)

- Sale units: one Thelia instance and one database sell from several places, a storefront on its own domain, a pick-up store, a logical outlet an API consumer names, over a catalog that stays national and shared. Each unit carries its own prices, its own stock and the orders placed on it. The current unit is resolved on every front request by a priority chain (domain, then session, then the `X-Sale-Unit` header, which only ever names an active unit) and held in `SaleUnitContext`, null for a single shop and for a request that resolved no unit. Units are managed through `/api/admin/sale_units` and read through `/api/front/sale_units`, which serves the active ones only, under the new `admin.sale-unit` right.
- A unit prices a sale element by a row of `sale_unit_product_price`, aligned on `product_price` and resolved first in `EffectivePriceResolver`, so the product loops, the front API, the cart and the order read the same price; a sale element the unit never priced keeps the national price. A unit keeps a stock by a row of `sale_unit_product_sale_elements`: the checkout decrements it with the same atomic conditional UPDATE as the national counter, and a cancellation, a paid transition when the stock was not taken at creation, an `adjust_stock` status action and a received return move the stock of the order's unit the same way. A sale element without a row for the unit moves the national counter. The cart (`CART_ADDITEM`, `CART_UPDATEITEM`, `POST /api/front/cart_items`) refuses a quantity beyond the unit's own stock even when the national counter covers it, and the front read of a sale element serves the unit's quantity. Both tables are managed through `/api/admin/sale_unit_product_prices` and `/api/admin/sale_unit_product_sale_elements`, filtered by `saleUnit.id` and `productSaleElements.id`.
- Every order carries `order.sale_unit_id`, stamped by the server from the resolved unit at checkout, never from the request, and NULL for a national order.
- An administrator can be restricted to some sale units (`admin_sale_unit`; no row means every unit, as before; a superadministrator is never restricted; a shop with no active unit restricts nobody and runs no query for it). For now the restriction applies to the admin API, the back-office screens following in the back-office theme. A restricted administrator reaches the orders of its units and everything they hold (lines and their taxes, addresses, coupons, shipments and their lines, returns and their lines, history), the carts of its units and their lines, their prices, their stocks and the units themselves: a collection leaves the others out, an item and a shipment or return transition answer 404, a write naming another unit or one of its orders is refused, and it can neither create nor delete a unit. A national order (no sale unit) belongs to none of its units: it is out of its reach, and the administrator cannot create one through `POST /api/admin/orders`. A unit an administrator is restricted to cannot be deleted (`SaleUnitStillAssignedException`, 409). `Thelia\Domain\SaleUnit\Access\AdminSaleUnitScope` gives the back office the units of the current administrator (`allowedSaleUnitIds()`, `allows()`, `restrictQuery()`), and `TheliaEvents::ADMINISTRATOR_UPDATE_SALE_UNITS` with `AdministratorSaleUnitsEvent` replaces the attachment of an administrator, refusing a list that names no existing unit.
- The cart carries its sale unit (`cart.sale_unit_id`). When the visitor reaches another unit, the session checks the cart against it before handing it out: the lines the unit cannot sell are removed, the quantities beyond its stock reduced, every line takes the unit's price, and `TheliaEvents::CART_SALE_UNIT_SWITCHED` (`CartSaleUnitSwitchedEvent`) lists what changed. The discount is computed again, and a summary is left in the flash bag under `CartSaleUnitSwitchedEvent::FLASH_KEY` for the theme to show on the next page. A cart already on the current unit, and every cart of a single shop, cost no query.
- The stock of the sale unit is read by the `product_sale_elements` loop (`QUANTITY`, the unit price was already served), the `cart` loop (`STOCK`), the `thelia_cart_add` form and the copy of a cart at sign-in, which keeps the lines the cart's unit can sell. With no unit resolved, and in the back office, they read the national counter, without a query.
- A sale unit sets its own store settings and module settings, each falling back on the national value. `ConfigQuery::read()` answers with the unit's value for the names of `ConfigQuery::SALE_UNIT_SCOPED_NAMES` (store name and description, e-mail and notification recipients, address, phone, and the legal identity printed on invoices; the store country and VAT exemption stay national), and `BaseModule::getConfigValue()` keeps its signature and answers for the unit in scope. The unit in scope is the one of the request; an e-mail about an order and the PDF documents of an order use the unit of the order, from a command too. `BaseModule::getConfigValueForSaleUnit()`, `setConfigValueForSaleUnit()` and `deleteConfigValueForSaleUnit()` read and write the value of a given unit, for a payment notification or a cron that has none resolved, and `SaleUnitConfigService::runForOrder()` runs any code with the configuration of an order's unit. The values are written through `/api/admin/sale_unit_configs` and `/api/admin/sale_unit_module_configs`, where a module value flagged secret is never read back. Tables `sale_unit_config` and `sale_unit_module_config`; a single shop reads neither.
- A shop with no active sale unit runs the queries it ran before: whether any unit is active is kept in the pool of the shop configuration, dropped whenever a sale unit is written or deleted through the model, and wiped by a cache clear. The domain resolution reads the request host, so a shop selling from several domains declares `framework.trusted_hosts` and its `framework.trusted_proxies`. See `docs/sale-unit.md`.

## Orders

- An order may leave in several parcels. A shipment (`order_shipment`, with its lines in `order_shipment_item`) carries part or all of the order, with its own carrier, tracking number and delivery note; an order shipped at once has exactly one. `Thelia\Domain\Shipping\Service\OrderShipmentManager` opens a draft from the lines and quantities the merchant picks, each bounded by what is left to ship on the line (`ShippedQuantityCalculator`, one grouped query per order, under a lock on the order row so two parcels composed together can never exceed what was ordered), ships it or cancels it, and dispatches `ORDER_SHIPMENT_CREATE`, `ORDER_SHIPMENT_SHIP` and `ORDER_SHIPMENT_CANCEL` once committed; each gesture is written in the order history. The order follows its parcels: sent once nothing is left to ship, and before that the `partially_shipped` status, seeded on install and on update as a custom status equivalent to paid that the merchant may rename or delete. The tracking number of the order stays the one of its first parcel, so the delivery modules that write it keep working, and an order marked sent by hand or by a module gets one shipment carrying whatever was still to ship. The update gives every order that already left one shipment with all its lines. The API exposes `/admin/order_shipments` (collection, item, creation with `ship: true` to leave at once, and `/{id}/transition` with `ship` or `cancel`), `/front/account/order_shipments` for the customer's own parcels, each with its `trackingUrl`, and `orderShipments` on a single order read. The `order_product` loop takes a `shipment` argument that keeps the lines the parcel carries with their shipped quantity, a new `order_shipment` loop reads the parcels, and `pdf:render delivery --shipment` prints the note of one parcel. `FixtureFactory::orderProduct()` adds a line to a test order.

- Parcel tracking link and shipping e-mail. A delivery module carries a tracking address in its configuration, under `tracking_url`, where `%ID%` stands for the tracking number; the merchant edits it on the shipping zones page of the carrier. A template is refused unless it is an `http` or `https` address with `%ID%` outside the host and no credentials, backslash, space or control character. A module whose carrier needs a signature or a customer code implements `Thelia\Module\DeliveryTrackingUrlProviderInterface` and builds the link itself, and its template is then not read. `Thelia\Domain\Order\Service\OrderTrackingUrlResolver::resolve()` returns the link of an order, or null without a tracking number, without an address, or when the delivery module is uninstalled. The single order reads of the front, guest and admin APIs publish it as `deliveryTrackingUrl`. When an order enters the "sent" status, a custom status declared equivalent included, the customer receives the new `order_shipped` message with `order_id`, `order_ref`, `delivery_ref`, `tracking_url` and `carrier`; without a tracking number it still announces the shipment. Saving an order that is already sent, moving it between two statuses that both mean sent, or correcting its tracking number sends nothing. The setting `order_shipped_email_enabled` is `1` on a fresh install and after the update, and `0` switches the e-mail off, before a bulk catch-up on old orders for instance. The `order_shipped` templates come with the e-mail theme. A shop that keeps CustomDelivery 4.0 receives its own shipping e-mail as well as this one until the module is updated. See `docs/delivery-tracking.md`.
- The customer is told of a return status change by one service, `Thelia\Domain\OrderReturn\Service\OrderReturnStatusEmailDispatcher` (`dispatchFor()` from a `Thelia\Model\OrderReturn`, `dispatchEvent()` from an `OrderReturnEvent`), which dispatches `ORDER_RETURN_SEND_STATUS_EMAIL` once the write is committed. `SendOrderReturnStatusEmailListener` calls it after `ORDER_RETURN_CREATE`, `ORDER_RETURN_RECEIVE` and `ORDER_RETURN_UPDATE_STATUS`, at priority 32: below `Thelia\Action\OrderReturn` (128) and the history line of the order (64), so the line is written before the e-mail, still once and not at all when the action refuses. A listener of those three events between 32 and 128 therefore runs before the e-mail, and when it throws or stops the propagation the e-mail is not sent. `Thelia\Action\OrderReturn::create()`, `receive()` and `updateStatus()` no longer dispatch the e-mail themselves: a direct call sends nothing, only the dispatch of the event does. The two return creation processors of the API call the service as well. A theme that writes a return its own way calls `dispatchFor()` and must not dispatch one of the three events too. The same two processors write the `return_opened` line of the order history before the e-mail, through `Thelia\Domain\OrderReturn\Service\OrderReturnHistoryRecorder::recordOpened()`, which `RecordOrderReturnHistoryListener` calls too after `ORDER_RETURN_CREATE`; a theme that writes a return its own way calls it once the return is committed, and not when it dispatches `ORDER_RETURN_CREATE`.

## Catalog

- GTIN and manufacturer part number of a combination. The code kept in `ean_code` is a GTIN of the GS1 family (EAN-8, UPC-A, EAN-13 with ISBN-13, or GTIN-14) and is checked wherever a combination is saved, back office, API, stock import and modules alike: spaces and hyphens are dropped, the length and the check digit verified, and a refusal (`Thelia\Domain\Catalog\Product\Identifier\InvalidGtinException`) says which rule the code breaks. An empty code is still accepted, and a code stored before the check is never re-checked until it changes, so editing the stock of a product whose old code would not pass is not blocked. `product_sale_elements` gains `mpn` and `manufacturer_brand_id` (the brand of the product applies when it is null), `order_product` gains `mpn`, frozen when the order is placed like the GTIN. A GTIN shared by two combinations is saved and reported, never refused: `GtinDuplicateFinder` lists the other carriers. `ProductIdentifierReader::forSaleElements()` reads the codes of a batch of combinations in one query for the modules that build merchant feeds. The property keeps its name `eanCode` on the API; `mpn`, `manufacturerBrand` and, for administrators, `gtinSharedWith` are added, and `eanCode` and `mpn` are exact filters on `/admin/product_sale_elements` and, through `productSaleElements.eanCode` and `productSaleElements.mpn`, on the products. The `product_sale_elements` and `order_product` loops output `MPN`. See `docs/product-identifiers.md`.
- Products sort by the date they were put in their category, `order[productCategories.createdAt]=asc|desc`, which is not the creation date of the product: a product created long ago can have just been added to a range. Combined with `productCategories.category.id` (and `depth`), the date read is the one of the link to the listed category or branch, never a link to a category outside it.
- A module can take products out of the front catalog for the current visitor. `Thelia\Domain\Catalog\Product\ProductVisibility` decides which products a visitor sees: it joins the private drops of the reserved operations (`Thelia\Domain\Sale\ReservedSaleProductRule`, moved out of `ReservedSaleVisibility` unchanged) to the rules of the modules, with AND. A rule is a service implementing `Thelia\Domain\Catalog\Product\ProductVisibilityRuleInterface` (tag `ProductVisibilityRuleInterface::TAG`, autoconfigured), which returns an SQL condition on the product id column it is given, for the customer it is given. It narrows the front API products and combinations, the associations and videos, the product page, the quick order and a purchase list loaded into it (not the purchase list itself), the `product`, `accessory` and `product_sale_elements` loops and, from now on, the listing facets (`/front/tfilters/products`), which counted the products hidden by a reserved operation as well. What is read by the id of a product or of a combination is not narrowed; neither is an addition to the cart by id (`CartFacade::addItem()`), while an addition through the front API (`POST /api/front/cart_items`) reads the combination the way the catalog shows it. The back office and the admin API never are. While a module rule is declared, the data access cache steps aside on the product and combination paths. A shop without a running reserved operation nor a module rule runs the same statements as before. See `docs/product-visibility.md`.
- Three more facets on the product listings, set per category and per template in the back office like the others. Availability splits the listing between the products in stock (virtual, or with a visible combination in stock; everything when the shop does not check stock) and the ones on order or out of stock. Customer rating keeps the products rated 4, 3 or 2 stars and up; the core holds no review, so the facet only shows when a review module implements `Thelia\Domain\Catalog\Product\ProductRatingSourceInterface`, and the back office hides it otherwise. Price is a slider on the price the product card shows: default combination, promotional or catalog rule price, currency browsed, taxes of the delivery country included; it leaves the sort order alone. See `docs/product-listing-facets.md`.

## Contents

- Publication of contents and folders: a content or a folder is a draft, scheduled, published or unpublished, read from `visible` and two new dates, `publish_at` and `unpublish_at` (on `content`, `folder` and their `_version` tables, indexed on `content` and `folder`). `visible` stays the public truth, so every list that filters on it is unchanged; the update script gives every row a state (visible rows published since their creation, hidden rows unpublished since their last change, never a draft). The state is global to the row, not per language. `Thelia\Domain\CMS\Publication\PublicationService` is the one place the state changes (`PublicationRequest::publish()`, `schedule()`, `cancel()`, `unpublish()`, `scheduleUnpublication()`), under the new events `TheliaEvents::CONTENT_UPDATE_PUBLICATION` and `FOLDER_UPDATE_PUBLICATION` (`ContentUpdatePublicationEvent`, `FolderUpdatePublicationEvent`), `ContentFacade::updatePublication()`, and the shared and API caches are purged like on any content change. A content cannot go online with no body in the default language of the shop: `Content::preSave()` refuses it with `EmptyContentPublicationException` (translated, in the core catalog with the other publication messages) on every path that creates a content online or turns `visible` on (events, facade, admin API, demo import, command), an image or a video alone counting as a body; since `ContentCreateEvent` and `ContentFacade::create()` carry no body, a content created online through them is refused (create a draft, write the body, then publish); `FixtureFactory::content()` gives a visible content a body. Whichever path writes `visible` (the toggle and update events, the admin API, a module), the dates follow it, so a row hidden that way is unpublished and never put back online by the command. A content whose default folder is a draft or is still scheduled answers 404 and is left out of `/api/front/contents` and `/api/front/content_folders`, of the `content` and `associated_content` loops when they list the visible rows, and of the core content slots; a folder taken offline keeps its contents reachable, as an invisible folder did, and an information folder taken offline still gives the footer its published contents. The front API serves published rows only (`/api/front/contents`, `/api/front/folders`), and what hangs from a content the shop does not show is kept out with it: its images and documents and their `/file` routes, its links to folders (and its link to a folder that is not online), its association to a product, and the `contentFolders` and `productAssociatedContents` relations a front read serializes; a filter of the front collections through these links (`contentFolders.content.id` on the folders, `productAssociatedContents.content.id` on the products, `contentFolders.folder.id` on the contents) matches only a content, or a folder, the shop shows. A front read carries `publicationState` and not the dates; the admin API reads `publicationState` and writes `publishAt` and `unpublishAt`, brought to the timezone of PHP and cut at the second, a withdrawal before the publication or an empty content put online answering 422. `GET /preview/{type}/{id}` shows a row whatever its state to a signed-in administrator allowed to view the contents (or the folders) in the back office, and to whoever holds the signed link `PublicationPreviewLinkGenerator` builds, naming the language to preview in, valid seven days (`thelia.publication.preview_lifetime_days`): no signature answers 404, an altered or expired one the same 403, under the `publication_preview_per_client` limit; the answer is private, `no-store` and `noindex, nofollow`, and the request carries `_publication_preview` for the theme to show its banner. `content:publish-scheduled` (`--dry-run`, `--batch-size`) puts online the rows whose date has come and takes offline those whose withdrawal date is past, under a lock, through the events, leaving a content with no body scheduled and exiting with 1 so the scheduler can alert, as it does for a row whose event fails, which the next run tries again; it is a recurring task of `TheliaSchedule`, every minute by default (`THELIA_SCHEDULE_CONTENT_PUBLICATION`, empty to leave it to a crontab). The `default-twig` back office shows the state and its dates in the folder and content lists, with a filter, replaces the online checkbox of the content and folder sheets with a publication block, creates new contents and folders as drafts, opens the signed preview link in the language being edited next to a button that copies it, and warns on the dashboard when a scheduled date is more than a day behind. Flexy shows a preview banner and a `noindex, nofollow` robots tag on a previewed page, and leaves out of the header a folder or a category the front API does not serve, instead of drawing an entry with no title nor link. See `docs/content-publication.md`.

## Promotions and sales

- A listener of `TheliaEvents::SALE_PRODUCTS_QUERY` can leave the promo status of the products it keeps out of a sale alone: `SaleProductsQueryEvent::keepExcludedProductsPromoStatus()`. The sale then resets the promo status of the products it selects only, so a product excluded because it has a promotion of its own (a clearance price set by hand, for instance) keeps its promo price when a sale that lists it is activated, updated or ended. Without the call nothing changes: every product of the sale is reset, the excluded ones included.

## Shipping

- Shipping rules of a product: a surcharge added to the carrier postage (`product.shipping_surcharge`, untaxed in the default currency, charged once per cart line or once per unit after `shipping_surcharge_mode`), the product left out of the postage (`product.free_shipping`) and the carriers that cannot take it (`product_excluded_delivery_module`). They apply to every delivery module without changing any: the carrier prices the cart without its offered lines, which it reads as the session cart while it quotes (`Thelia\Domain\Shipping\ProductRule\ShippingCartScope`). That cart is an unsaved copy with no id: a delivery module that looks the cart up by its id, or writes to it, while it quotes does not reach it; the price-based tiers of a carrier therefore read the cart without its free-shipping lines, with the cart discount copied as it is (it is not prorated over the lines left), and `ProductShippingRuleQuoter` adds the surcharges on top, converted to the cart currency and taxed at the rate of the carrier quote, under its tax rule title (under the delivery tax rule of the carrier when there is no quote to follow: postage offered by the carrier, every shipped line offered, free-shipping coupon), on the postage written on the cart, the estimate, the options listed to the buyer and the `delivery` loop. A cart whose every shipped line is offered pays no postage, a free-shipping coupon still charges the surcharges, and a virtual product is neither offered nor surcharged. A carrier a product of the cart refuses is no longer offered (eligibility, estimate, which then falls back on the carriers left, and `delivery` loop) and is taken off a cart it was already chosen for, with its postage; choosing it through `ShippingFacade::chooseDeliveryModule()` (`CartGuard::refuseACarrierTheProductsExclude()`) or the checkout API (422) and placing an order on it are refused with `delivery-excluded-by-product`, which names the products of the cart, in the default language when the shop falls back on it for a missing translation, and `ShippingFacade::productsBlockingEveryCarrier()` names the products that leave a cart with no carrier at all. The admin API writes the three columns on `/api/admin/products` (a PUT that omits them keeps them) and the exclusions on `/api/admin/product_excluded_delivery_modules`; `ProductFacade::excludeDeliveryModule()` and `allowDeliveryModule()` dispatch `PRODUCT_EXCLUDE_DELIVERY_MODULE` and `PRODUCT_ALLOW_DELIVERY_MODULE`. With no rule declared, the postage does not move. The `delivery` loop no longer fails when it is given no `country` or `state` argument.
- Destination restrictions: a product can be kept from some countries or regions, or sold only to some, through groups (`destination_restriction`, its wording and reason in `destination_restriction_i18n`, its destinations in `destination_restriction_country`, a country without region covering all its regions, and its products in `product_destination_restriction`). One rule, `Thelia\Domain\Shipping\DestinationRestriction\DestinationRestrictionChecker`, refuses three times: adding the product to a cart whose address is known (`CART_ADDITEM` at priority 200), choosing a delivery address (`DestinationRestrictedException`, code `delivery-destination-restricted`, 422 on `/api/front/account/checkout/{cartId}/delivery_address`) and placing the order, theme or API (`CartGuard::checkValidDelivery()`, before anything about the carrier). A download is judged on the invoice address of the cart when the order is placed, and its refusal asks for another invoice address; the address step judges only what travels. A refusal names the products of the cart with the reason of their group, the first refusing group in the order the merchant set, never the destinations of the group; the reason, the product title and the destination names fall back on the default language when the shop is set to (`default_lang_without_translation`). A shop without active group asks one query per request, and adding a product no group holds asks one more. A quick order judges every resolved line before it writes any: a line the address refuses comes back `destination_refused`, with the reason of its group in `refusalReason`, and no line of the table is added. `ProductDestinationRestrictionReader` gives the page of one product its groups, with the destinations by name. The admin API writes the groups (`/api/admin/destination_restrictions`, permission `admin.configuration.destination-restriction`), their destinations and their products; the import `thelia.import.product_destination_restriction` takes a product reference and a group code per row. A shop that upgrades has no group, so nothing it sells is refused. Flexy lists on the page of a product the destinations its groups refuse or serve only, tells a visitor whose known address is refused, names the products an address refuses at the delivery step, and keeps every row of a quick order a destination refuses, the refused one with its reason; `FlexyBundle\Components\Layouts\ProductDetails\Base::__construct()` takes three new optional arguments, so a child theme that overrides it needs nothing.

- Postal code rules on delivery zones. A zone gains rules, each an exact code, a pattern with `*` or a range of numeric codes, that include or exclude the addresses they match, for one country of the zone or for all of them; an exclusion always wins, and a zone without a rule takes every postal code as before. The checkout list of carriers, the API list, the postage estimate and the cart guard read the postal code of the delivery address, so a carrier is only offered, estimated and accepted where one of its zones takes the code. The rules decide who delivers, not the price: a carrier prices the address as before, without the postal code. A carrier that prices by zone reads the first zone covering the country (`AbstractDeliveryModule::getAreaForCountry()`), and CustomDelivery takes its price slice among all the zones of the country, so a mainland zone excluding `20*` and a Corsica zone including it make the carrier deliver to Corsica without charging the price written for the Corsica zone. On a country without a postal code format, or whose format is not checked (`need_zip_code` off), an empty or mistyped postal code is accepted: an empty code is unknown and every zone takes it, a mistyped one matches no exclusion, so only inclusions hold there; the back office of the `default-twig` theme warns about it on the zone. `ShippingFacade::postalCodeWithoutCarrier()` names the postal code when it is why no carrier is offered (some carrier would quote the cart without it), for a front office to explain an empty list. The table `area_zip_code_rule` comes with `setup/update/sql/3.3.0.sql`. See `docs/zip-code-delivery-zones.md`.
- A delivery address edited outside the checkout, from the customer account, the front API or the back office, reaches the carts not yet ordered that ship to it. Another street, name, company or phone updates the cart's copy of the address and the carrier stays. Another country, state, postal code or city leaves the copy as the carrier and its postage were quoted for, and the order is refused (`CartGuard::checkValidDelivery()`, `DeliveryAddressMovedException`, code `delivery-address-moved` on the delivery step) until the address is chosen again, which asks the carriers and their postage for the new place: Flexy sends the payment step back to the delivery step, which chooses the address again; an API client posts the delivery address again. A cart with nothing to ship is not held back. `CartAddress::isAtThePlaceOf()` tells whether an address still lies where a copy says.

## Exports and imports

- An order lines export, `thelia.export.order_lines`, writes one row per order line with the references of the product and of the combination, the GTIN and the manufacturer part number frozen on the line, the quantity and the unit price, bounded by the same optional dates as the full order export. The two product price exports gain an `mpn` column, and the stock import an optional `mpn` column; a row of the stock import whose `ean` is not a GTIN is refused with the reason and the import goes on. A GTIN or a part number a spreadsheet would run as a formula is exported behind a leading quote.

## Modules

- `BaseModule::postUpdate($currentVersion, $newVersion)` is called after `update()`, once the core has committed the transaction of the update. A module puts there what cannot run inside that transaction: an `ALTER TABLE`, which MySQL commits implicitly and which, on MySQL 8, waits for the locks the transaction holds on every table linked to `module` by a foreign key. It is not called on install. The new version is already recorded when it runs and a failure is not retried, so it is meant to be idempotent and to catch up on its own.

## Localization

- The shop can detect the country of an anonymous visitor and offer it or use it. A signed-in customer keeps the country of their addresses.
  - Mode, `visitor_country_mode`: `off` (the default, nothing changes), `suggest` (the detected country is offered, and the visitor accepts or declines) or `apply` (the detected country is retained for the session and prices follow it). The mode is read on every request: switching to `apply` retains the detected country of a session opened in another mode, and in `suggest` mode only a country the visitor accepted is used, so one kept by an earlier `apply` is no longer applied. Declining forgets it.
  - Source, `visitor_country_source`: `header` (the header named by `visitor_country_header`, `CF-IPCountry` by default, which a CDN or a reverse proxy sets) or `ip_database` (the client IP looked up in the MaxMind country database named by `visitor_country_database`, a file name inside `local/geoip/`). A code is kept only when it is two letters and names a visible country; a forged, unknown or hidden code is ignored and the next source is asked. A module adds a source by implementing `Thelia\Domain\Localization\VisitorCountry\VisitorCountryResolverInterface`.
  - Session: the detection runs once per session and the session keeps `thelia.visitor_country.detected`, `.id` and `.answered`. With source `header`, a request without the header does not close the detection, which runs again on the next request; a header that is present is the answer, even for a country the shop does not show. With `ip_database`, a lookup that finds nothing is remembered for the session. With one domain per language, arriving on the domain of a language of the detected country (`nl_BE` for BE) counts as accepting in `suggest` mode: the country is kept, the suggestion is answered and the banner is not shown.
  - Facade and API: `Thelia\Domain\Localization\VisitorCountryFacade` gives the detected country, the country in use, the suggestion, `accept()` (which only takes the detected country) and `decline()`. For a visitor with no account and no delivery address on the cart, the tax engine computes prices in the country in use, and `CountryService::getPreselectedCountry()` (used by the address form) opens on it; `getDefaultCountry()` is unchanged. `GET /api/front/visitor_country` answers `{"mode": "suggest", "detected": "BE"}` from the request alone, without a session: it informs and applies nothing.
  - Shared cache: while the detection is active (`suggest` or `apply`), the pages are not shared, whatever the source, since the country changes the page. Nothing changes in `off` mode, and no `Vary` header is added for the country.
  - IP database: the database and the `maxmind-db/reader` library are not shipped. The shop installs both, and without them the detection finds nothing and logs a warning, once an hour for a given message.

## Artificial intelligence

- A governed AI layer in the core. A module or a theme declares what it uses AI for with `#[AsAiUsage]` on a service (purpose, audience, range, capabilities, guardrails), and every call goes through `AiGatewayInterface`, which applies the merchant's settings, budgets and guardrails, then writes one row of the usage log. A service billed outside the gateway records its cost on the same log through `AiCostRecorderInterface`. Nothing calls a model until the merchant adds a connection: a usage with no active connection throws `InactiveAiUsageException`, which the caller meets by hiding its feature.
- Connections. The merchant connects Mistral, Scaleway, OVHcloud, Albert, Anthropic, OpenAI, Ollama or any OpenAI-compatible endpoint. Keys are encrypted at rest with a key derived from `APP_SECRET`, and `php Thelia thelia:ai:rotate-keys` re-encrypts them after a secret change. A key can also be read from an environment variable: one named `THELIA_AI_*_KEY` or `THELIA_AI_*_TOKEN`, or the usual variable of the provider (`ANTHROPIC_API_KEY`, `MISTRAL_API_KEY`, `OPENAI_API_KEY`) while the connection calls the address of that provider; any other variable is refused. The providers are reached through the Symfony AI platform bridges (`symfony/ai-*-platform`, held on 0.15), kept behind an internal interface.
- Ranges and models. Models are grouped in three ranges (`fast`, `standard`, `advanced`); a usage runs on the range it declares unless the merchant picks another one or pins a model or a connection. A price list ships with the core and can be overridden per model.
- Budgets and limits. A master switch (`ai_enabled`), a monthly cap shared by all usages (`ai_monthly_cap`), and per usage a monthly budget, requests per minute and per day, and input and output limits. A budget is held under a row lock before the call, so concurrent calls cannot overspend it.
- Guardrails per usage, in block or annotate mode: deterministic checks (limits, rate limit, budget, untrusted content, output schema, HTML sanitizer), Mistral or OpenAI moderation, and a topic judge.
- Log and consumption. One row per call, with tokens, cost and the jurisdiction that processed it, kept 400 days by default (`ai_log_retention_days`); the maintenance purge removes old rows, expired prompts and abandoned budget holds. The cost is read through `GET /api/admin/ai/consumption`. A cost stays in the currency of the prices of its model and is never converted: the consumption gives one row per currency (`currency`, and an `id` written `month/usageId/currency`), while a monthly budget and the cap of the layer add the amounts as they were written, whatever their currency, so a budget only means something for a usage whose models are priced in its currency.
- Jurisdiction. The `ai_eu_only` setting refuses any connection outside the European Union.
- Plain `http` to a connection. The base URL of a connection must be `https`; the parameter `thelia.ai.allow_insecure_urls` (`false` by default) lets a development shop use `http` towards a public host. It is independent of `thelia.webhook.allow_insecure_urls`, which no longer changes anything for the AI layer.
- AI Act. `php Thelia thelia:ai:usages` exports the register of the usages (table, JSON or CSV) with the compliance status of each one. A usage open to visitors or customers carries the Article 50(1) notice, translated per locale; the Twig functions `ai_transparency_notice()`, `ai_provenance_attributes()` and `ai_provenance_label()` give the notice and a machine-readable provenance mark for generated content (Article 50(2)).
- Admin API under `/api/admin/ai/`: `connections` (with `POST /connections/{id}/test`), `models`, `tiers`, `usage-settings`, `usages` and `consumption`, behind the new `admin.configuration.ai` right. `AiSettingsWriter` is the PHP entry point for the same writes.
- The back-office screens (connections, models, ranges, usages, register, consumption) ship with the `default-twig` theme, and the Article 50 notice component with Flexy. `3.3.0.sql` creates `ai_connection`, `ai_model`, `ai_tier_assignment`, `ai_usage_setting`, `ai_usage_log` and `ai_budget_reservation`, adds the rights and seeds the settings.

## AI tools and MCP server

- A module declares a tool with `#[AsAiTool]`, a read tool (`AiReadToolInterface`) or a write tool (`AiWriteToolInterface`). A caller is offered the tools its audience may use, within the rights of the administrator it acts for and, over MCP, the scopes of its token. An answer calls 8 tools at most, a task 50 every 15 minutes, and every call is logged in `ai_tool_call_log` (arguments kept 30 days). The core ships two: `thelia_search_products` and `thelia_update_product_price`.
- Writes wait for an administrator. A write tool only proposes a change; an administrator approves or rejects it in the back office, and only then does the tool apply it. The apply step checks that the data has not moved since the proposal, a conditional claim keeps a proposal from being applied twice, and a proposal expires after 24 hours by default (`ai_tool_approval_ttl_hours`). A proposal whose right the administrator lacks answers like an unknown one.
- MCP server. `/api/mcp` is served by `symfony/mcp-bundle` behind its own firewall and bearer tokens (`thelia_mcp_...`). It is off until the merchant switches it on in the AI settings (`ai_mcp_enabled`), and the master switch cuts it too. An administrator creates a token for themselves with the new `admin.configuration.ai-mcp` right; it is shown once and only its SHA-256 is stored. Scopes are required unless the token takes all rights. A token lasts 90 days by default, 365 at most (`ai_tool_token_max_days`), and allows 60 requests a minute and 2,000 a day. JSON-RPC batches are refused, bodies are capped at 256 KiB, and only the hosts of the shop and the loopback names are accepted unless `THELIA_MCP_ALLOWED_HOSTS` (comma separated) says otherwise.
- The core registers the MCP bundle, its single server and its route itself, so a shop needs none of the files the Flex recipe writes. `3.3.0.sql` creates `ai_tool_token`, `ai_tool_approval` and `ai_tool_call_log`. The screens for tools, approvals, MCP tokens and the MCP switch ship with the `default-twig` theme.

## Checkout and payment

- Delivery dates and slots. A delivery module that implements `Thelia\Module\DeliveryDateAwareInterface` lets the buyer pick the day, or a slot of a day, they are delivered on or collect the order. Per carrier the merchant sets the shape of the choice, a minimum delay, a horizon, closed days of the week (or the shop's, in `delivery_closed_weekdays`), exceptional closures (of the shop or of one carrier) and slots with a capacity in orders. The choice is judged by the server against what the carrier offers at that moment (`delivery-date-missing`, `delivery-date-unavailable`, `delivery-slot-full`), the place in a slot is taken by a conditional update in the order transaction, a cancelled order gives it back, and the day and the hours are copied on the order (`DELIVERY_DATE`, `DELIVERY_SLOT_START`, `DELIVERY_SLOT_END` in the `order` loop, `deliveryDate`, `deliverySlotStart`, `deliverySlotEnd` on the front API). New front operations: `GET /front/delivery_modules/{moduleId}/delivery_dates` and `POST /front/account/checkout/{cartId}/delivery_date`. `3.3.0.sql` creates `delivery_date_rule`, `delivery_slot`, `delivery_slot_i18n`, `delivery_closure` and `delivery_slot_booking`, adds the columns to `cart`, `order` and `order_version`, and the `admin.configuration.delivery-date` permission; no carrier offers a date until the merchant sets one. See `docs/delivery-dates.md`. The closed days of a carrier, its days of the week (or the shop's) and the exceptional closures of the shop or of that carrier, are read through `Thelia\Domain\Shipping\DeliveryDate\Service\DeliveryClosedDays::between()`, so a module that counts delivery days ahead, an estimate of the arrival of a parcel, skips the same days as the calendar the buyer picks from. Flexy shows the two dates of a delivery option (`minimumDeliveryDate`, `maximumDeliveryDate`) on the card of its carrier at the delivery step, as one day when both are the same, and nothing when one is missing or comes after the other (`FlexyBundle\Service\DeliveryEstimate`).
- Stored payment methods. A payment module implementing `Thelia\Module\PaymentModuleWithStoredMethodsInterface` records the method its provider kept for a customer through `Thelia\Domain\Payment\CustomerPaymentMethodService::register()`, in the new `customer_payment_method` table. The shop keeps the opaque reference the provider handed back and a free label the module writes for the customer to recognize the method by ("Visa ending 4242"), never a card number nor a security code. The token is stored in clear until it is encrypted at rest in a later release; it is never logged nor serialized, and the model leaves it out of its array, export, string, debug and serialized forms. A guest cannot store a method. A customer has one default method as soon as they have any. Forgetting a method asks the provider first and keeps the method when the provider refuses (`StoredMethodRefusedException`, whose message is the core's own: what the provider said goes to its `providerReason`, which the core never writes, in a response or a log, since it may quote the token); `forgetAllOf()` drops every method of a customer in the caller's transaction and hands back the callbacks that tell the providers, in best effort, once it is committed. A module that needs, to forget a method, data that goes with its row (a table of its own cascading on `customer_payment_method`) implements `Thelia\Module\DeferredStoredMethodForgettingPaymentModuleInterface`: its `prepareToForgetStoredMethod()` is called in that transaction, before the drop, and returns the call made in place of `forgetStoredMethod()` once it is committed. `CUSTOMER_PAYMENT_METHOD_CREATE` and `CUSTOMER_PAYMENT_METHOD_DELETE` are dispatched after the commit. No provider is called while the customer row is locked, except when a payment module is deleted: its customers are locked first, so that a method stored during the deletion is forgotten at the provider like the others. Deleting a module asks it to forget the methods stored through it, in best effort and under the transaction guard of the module lifecycle (a provider that ends the removal's transaction, by a rollback or a schema change, makes the removal fail), then drops them; a customer who loses their default method this way gets their most recent remaining one as the default.
- The customer account reads and manages its own stored payment methods through `GET /front/account/payment_methods`, `GET /front/account/payment_methods/{id}`, `PATCH /front/account/payment_methods/{id}` (`{"isDefault": true}` only) and `DELETE /front/account/payment_methods/{id}`, plus a read-only `GET /admin/customer_payment_methods` filterable by `customer.id`, behind the new `admin.customer.payment-method` permission. Another customer's method answers exactly like a missing one, never a distinguishable "forbidden". The provider token carries no serialization group and never appears in a request, a response or an error body. A page of the theme that reads them through `resources()` or `DataAccessService` has no firewall token, so they are scoped to the customer of the Thelia session instead, when the request already holds its session: a token that names someone other than a customer is never replaced by the session, a guest in the session owns no method, and with neither a token nor a session customer the read returns nothing. A provider that fails in any way while forgetting a method is answered as a refusal (409), with the core's wording and the method kept: the provider's message, which may quote the token, is neither returned nor logged. The in-request memoization does not apply to `/api/front/account/payment_methods`: a page that reads it internally gets a fresh answer for the current session customer on every call, while the other account reads stay memoized.
- A customer's data export and anonymization now cover their stored payment methods: the export lists each one by its module's code and title, its label, its expiry and whether it is the default, never the token; anonymizing a customer drops every stored method in the same transaction as the rest of the identity and tells the providers, in best effort, once it has committed. Deleting a customer (`CUSTOMER_DELETEACCOUNT`) does the same with the account, where the foreign key cascade used to drop the rows without telling the providers nor dispatching `CUSTOMER_PAYMENT_METHOD_DELETE`.
- A buyer pays with a stored method. Next to a payment module that implements `Thelia\Module\PaymentModuleWithStoredMethodsInterface` and offers stored methods, `GET /front/payment/modules` carries an option group `stored_methods`: one option per unexpired method the buyer stored through that module (`customerPaymentMethodId`, the label as `title`, `expiresAt`, `default`), the default first, then the option `new_method`. A guest, or a buyer with no usable method, gets no group; the provider token never appears. `POST /front/account/checkout/{cartId}/payment_module` takes an optional `customerPaymentMethodId`, and `CartFacade::setPaymentModule()` and `CheckoutFacade::selectPaymentModule()` read it from `CheckoutDTO`: the method must be the buyer's, stored through the chosen module and not expired, or the choice is refused (422 over the API) and nothing is written. It is kept in the new `cart.customer_payment_method_id` column; choosing a module without a method, or another module, empties it. When the order is paid, `Thelia\Action\Module::pay()` reads the method off the cart again, checks it against the customer of the order and calls `payWithStoredMethod()`; a method forgotten, expired or no longer the customer's, or a module that stopped offering stored methods, falls back on `pay()` and is logged by ids. A new attempt on the same order goes the same way, and the chosen method enters the fingerprint of the order, so choosing another one places another order. Payments with a stored method are capped at 10 per customer per hour (`limiter.stored_method_payment`); past that, the payment is refused with `StoredMethodPaymentRateLimitedException` by `CheckoutPaymentService` before any order is created, and a new attempt on an existing order is refused before the provider is asked. The allowance is not a step of the checkout: the progression and the validation of the cart never report it.
- Payment parts. An order paid with one payment module is unchanged: it has no `order_payment_part` row. When instant means (a gift card, a credit note, a wallet) pay part of a cart, the order is written with one row per means in the new `order_payment_part` table, created by `3.3.0.sql`: the module (`payment_module_id`), the `amount` as a decimal, a `state` (`pending`, `settled` or `released`; `failed` exists in the enum but is reserved, the core never writes it), `is_primary` for the part that carries the order's payment module, and a `position` that gives the settlement order; `updated_at` follows every state change of a part. The primary part is the provider that charges the balance, or the last instant means when they cover the whole order, and it sets the payment module of the order. Deleting an order deletes its parts; deleting a module keeps them, with the module reference released and its title, in the language of the order, written on the part first (`payment_module_title`).
- A module that settles part of an order inside the shop implements `Thelia\Module\InstantPaymentModuleInterface`. `settlePart()` and `releasePart()` throw to refuse or to fail and never roll back a transaction on the core's connection: a module that does is detected right after its call and logged, and the settlement or the release stops there and fails with a `LogicException`: the parts not reached are not asked, a settlement gives back to their module the parts it had settled, and a release writes nothing for the part whose module rolled back and leaves in `settled` the parts its modules had already given back (the log lists their ids, a later cancellation asks those modules again); no `ORDER_PAYMENT_PART_RELEASE` is dispatched then. Settling or releasing parts inside a transaction already marked for rollback throws the same exception before any payment module is called. The three methods: `getAmountAppliedToCart()` answers a decimal string, `"0"` when it applied nothing, and keeps answering the same amount for as long as the order is unpaid, settled part or not, since the core compares it with what the unpaid order was placed with to decide whether to present that order again; `settlePart()` spends the part and throws to refuse; `releasePart()` gives it back, at most once per settled part. Such a module no longer listens to `ORDER_PAY_GET_TOTAL`: the core answers it with the balance left for the provider (and `AbstractPaymentModule::getAmountToCharge()` returns that figure, the total of the order when it has no part), so a listener that took its own amount off the total would take it off twice. Asked without the postage or without the discount, the total of `ORDER_PAY_GET_TOTAL` follows the flags of the event: the balance, plus the total with those flags, minus the complete total, never below zero. The tax of the event stays the tax of the whole order: a module that derives an untaxed amount from the balance computes it itself. An instant module whose `getAmountAppliedToCart()` throws is logged and counted as zero, and does not block the checkout. An instant module that answers an amount which is not a decimal string is not refused: a numeric answer (scientific notation such as `1.0E-5` included) is read as a decimal, anything else is logged and ignored, as an amount of nothing. A provider whose `pay()` charges only that balance implements the marker `Thelia\Module\BalanceChargingPaymentModuleInterface` and sends `getAmountToCharge()` to its provider, never `Order::getTotalAmount()`.
- The payment is composed when the order is placed. `OrderPaymentSplitter` splits the total between the instant shares and the provider, rounded to the cent, half up, once (the total and each share), so the parts add up to the total. The cent is fixed at two decimals: currencies with 0 or 3 decimals are not handled. When a provider that is not a `BalanceChargingPaymentModuleInterface` would be left a balance, the core refuses with `PaymentCompositionRefusedException` (409). The check is made twice: first on the total the cart shows, before the unpaid order of the cart is looked at or cancelled, so that a refusal costs the buyer neither an order nor the cancellation of the previous one; then again in the transaction that writes the order, on the total of the order, which is the one the parts are written from. At `MODULE_PAY` the instant parts are settled all or none, in position order: when a module refuses or cannot be reached, the parts settled before it are released in reverse order and the call fails with `InstantPaymentRefusedException` (409), the order staying unpaid with nothing charged. A part whose own write fails after its module settled it is given back to the module like a refused one. Paying a cancelled order that has payment parts is refused with `CancelledOrderPaymentRefusedException` (409), as is paying an order that the back office turned back to unpaid after its instant parts were released, before any part is settled or the payment module is called; an order without parts keeps its former payment path. A database error during a settlement goes up as it is and is no longer reported as a refusal by the payment means. An order that its instant parts settle whole is turned paid by the core, and its module is not asked to `pay()`; the part of a provider is settled when the payment is confirmed, by the provider or from the back office. Cancelling an order releases its settled instant parts once, a replayed or concurrent cancellation releases nothing more, and a pending part turns `released` without asking its module. The order is locked by its primary key and then its parts by their primary keys, in id order, never through the index on the order, so settling or cancelling an order does not hold back the parts of orders placed meanwhile. Turning an order paid without forcing the transition is refused while one of its instant parts is not settled, with the refusal of the transition guard (`OrderStatusTransitionRefusedException`, a 422 over the admin API); the back office may force it, and nothing is settled then. When an order is cancelled, a pending provider part is released and a settled one is left for a refund. When the provider confirms the payment of such an order, the part is settled (`released` to `settled`) and the history of the order asks for a refund (shown in the back office as a translated "refund to do" entry, type `OrderHistoryEventType::PAYMENT_CONFIRMED_AFTER_RELEASE`, with no free comment), but only when the event names the order's own provider module as its source (the source module code of `OrderEvent`); any other request to turn that order paid, the back office included, is refused without writing anything. A released provider part is also settled when its provider confirms the payment of an order the guard lets through, and only logged when someone else marks it paid. Settling the provider part does not dispatch `ORDER_PAYMENT_PART_SETTLE`. `ORDER_PAYMENT_PART_RELEASE` is dispatched only for the parts their module gave back, not for a pending part released without calling its module. The announcements `ORDER_PAYMENT_PART_SETTLE` and `ORDER_PAYMENT_PART_RELEASE` are dispatched after the commit when the service opens its own transaction. When a cancellation arrives inside a transaction already open (the admin API processor of orders wraps the status change in one), they are dispatched before the commit of the caller: if that caller rolls back afterwards, the part is back to `settled` although the module gave it back. This is a known limit. The parts are read through `paymentParts` on the admin order and the account order (read only, in settlement order) and through `GET /admin/order_payment_parts` and `/admin/order_payment_parts/{id}`, filterable by `order.id` and `state`. Not covered: refunding the part a provider charged, giving back an instant part when an order is moved to "refunded" (only a cancellation does), and the expiry of an unpaid order that holds an instant part already settled, which does not give it back.
- A status change made through the admin API (`PATCH` or `PUT /admin/orders/{id}`) locks the order row by its primary key before anything its transaction reads, as the other writers of an order do. The release of the payment parts that a cancellation triggers therefore reads, through the payment modules, what a concurrent settlement committed, instead of a view frozen before it, and the status the request writes back is the one read under the lock.
- A write of an order through the admin API no longer undoes a status another request committed meanwhile. The resource carries the status the provider read, and the persistence wrote it back: a `PATCH` that never mentioned the status (a delivery reference, say) put an old `paid` back over a concurrent cancellation whose payment parts were already released, or, when the row had moved on before the request reached the processor, raised a status change nobody asked for. Every write now takes the lock, writes back the status read under it, and dispatches `ORDER_UPDATE_STATUS` only when the request changed the status compared with the order the provider read (`previous_data` of API Platform) and the requested status differs from the stored one.
- An order that was refunded and holds an instant part still `settled` is no longer presented again to a new payment attempt. A refund releases no part: the module of a card gives the amount back on its own, the part stays `settled`, and once the back office turned the order unpaid again, a retry with the same fingerprint charged the provider the balance only and paid the order with the amount of the card missing. `CheckoutPaymentService` now takes such an order back (cancelled through the status flow) and places a new one, whose card part is spent anew. The refund is read in the history of the order (`OrderPaymentPartSettlement::wasRefundedWhileHoldingInstantParts()`), so an order whose history was purged is presented again as before. `InstantPaymentModuleInterface::releasePart()` documents that a module which gives a part back on a refund must recognise it when the cancellation asks for it later.

## Background jobs

- The core ships Symfony Messenger, with one bus and three transports. `async` carries the jobs of the shop, `async_heavy` the exports and imports of the back office, on a queue of their own so a long import never holds up the mails, and `failed` keeps the jobs that failed for good. Nothing changes for a shop that sets nothing: `MESSENGER_TRANSPORT_DSN`, empty in `.env`, leaves `async` synchronous, so every job runs in the request that dispatched it and nothing waits for a worker. A shop that runs `bin/console messenger:consume async async_heavy` names a queue: `doctrine://default` keeps it in the shop database; a Redis or AMQP DSN works once its bridge is installed (`symfony/redis-messenger`, `symfony/amqp-messenger`), which the core does not require since they need a PHP extension. The queue of `async_heavy` is derived from the same variable (`Thelia\Messenger\HeavyTransportDsnProcessor`): the queue `heavy` of the same table, a stream suffixed `_heavy` on Redis, the same queue otherwise; `MESSENGER_HEAVY_TRANSPORT_DSN` sets it. On AMQP or any other queue, set it: sharing the queue of `async`, the exports and imports are read by its worker and tried again three times like its jobs. A worker consuming `async async_heavy` takes the mails first. A job of `async` that fails is tried three more times, 30 seconds, 2 minutes and 8 minutes apart, then set aside in `failed`; a job of `async_heavy` is set aside at once, whatever failed, since running a whole import again is the administrator's call. The `failed` transport lives in the shop database whatever the queue (`MESSENGER_FAILURE_TRANSPORT_DSN` overrides it), and `messenger:failed:show`, `:retry` and `:remove` work on it.
- `doctrine://default` is served by `Thelia\Messenger\Transport\ShopDatabaseTransportFactory`. It hands the official Doctrine transport a DBAL connection opened with the settings of the Propel connection, so the core needs `doctrine/dbal` and `symfony/doctrine-messenger` but neither DoctrineBundle nor the ORM. The connection is a second one, opened with the PDO options and attributes of the Propel connection (TLS included): a job dispatched inside a Propel transaction is queued even if that transaction is rolled back. `setup/thelia.sql` and `3.3.0.sql` create the `messenger_messages` table, which is not in `schema.xml` and has no model, and the transport never creates it on the fly.
- Queued jobs are JSON read through `Thelia\Messenger\Serializer\AllowedClassesSerializer`, never PHP serialization. The message class must be one of the core (`Thelia\`), of an active module (the namespace named after its code), `SendEmailMessage`, or listed in the `thelia.messenger.allowed_message_classes` parameter; outside that parameter, a handler of the application must also take it, so no other class of those namespaces is ever built from a queue (`Thelia\Core\DependencyInjection\Compiler\HandledMessageClassesPass` lists them in `thelia.messenger.handled_message_classes` when the container is built; a handler taking any message does not count). A stamp must be a Messenger stamp or come from those same namespaces, and a stamp carrying serializer context is refused. The check runs on dispatch too, so a module queuing a class the workers would refuse finds out at once. It also keeps the messages of Symfony that run a command, a process, a request or a scheduled service call, or dispatch another message, out of any queue, even when `thelia.messenger.allowed_message_classes` lists them, whatever the case of their class name. A mail is checked for the files it names only as Symfony's `SendEmailMessage`: a listed class carrying an `Email` of its own refuses attachments by path itself. A queued mail naming a file of the server is told from its JSON, before any part of it is built, so the worker never even looks at that path. A queued job that fails the check, or can no longer be built (its module was turned off, its class removed), is read as a `Thelia\Messenger\Message\UndecodableJob` that keeps its class, the reason and its content, instead of being deleted by Symfony as a message it cannot decode: it goes to `failed` and is listed there, where it can be deleted.
- The mails are rendered in the request, where the language and the address of the shop are known, and their delivery to the mail server goes through `async`. With a queue, a slow or unreachable mail server no longer holds up the page that sends the mail, and a mail that could not be delivered is set aside, ready to be sent again. A worker sends a mail once even when the queue hands its job out twice, as it does when the worker stopped between the mail server accepting the mail and the job being acknowledged: `MailerFactory` gives every mail an identifier in an `X-Thelia-Mail-Id` header, taken off before the mail leaves, and the identifiers of the mails a worker sent are kept a week in the `thelia.cache.sent_mails` pool (shared by workers on several servers when `THELIA_CACHE_DSN` is). A mail sent with the mailer directly, not through `MailerFactory`, is not guarded.
- A worker starts every job from the state a fresh command starts from (`Thelia\Messenger\EventListener\WorkerStateResetListener`): the settings are read again, so a change made in the back office since the previous job is seen. It also forgets the active languages, the default country and currency, the module settings, the rewritten URLs, the currency of the prices, the taxes of a rule, the return statuses and the results of the loops, sets the translator back to the default language, and reopens the database connection when MySQL closed it. Once a job is over, the queue connection is let go before the job is acknowledged (`ShopDatabaseConnectionReleaseListener`), so a long job is never acknowledged on a connection the server closed meanwhile. Propel instance pooling is off in a worker, so a job never reads a model an earlier job loaded. Each job also gets a request of its own on the address of the shop (`DEFAULT_URI`), with an empty session, so the loops of a template it renders (a mail of a module) work as in a page (`Thelia\Messenger\EventListener\WorkerRequestListener`); it goes once the job is over. A worker keeps the container it started with, so the mail settings and the module handlers it read at that time: clearing the cache of the shop (saving the mail settings, turning a module on or off, `thelia:cache:clear`) asks the workers to stop once their current job is done, as `messenger:stop-workers` does (`Thelia\Messenger\WorkerRestartSignal`), and their supervisor starts them again on the new cache. Run them under a supervisor that starts them again, with `--time-limit`. A clear of the image or document cache leaves them alone. A cache removed any other way (`rm -rf var/cache`, a deployment, Symfony's `cache:clear`) sends nothing: run `messenger:stop-workers` after it. The signal is written in the application cache pools: workers on another server only see it when `THELIA_CACHE_DSN` points to a cache server they share. The worker loads the listeners of the end of its command when it starts: asked to stop by a cache clear of the shop, it ends its command with exit code 0 instead of failing on a container file the clear deleted (its supervisor saw an unexpected exit before).
- A module queues its own jobs: its message class, in its namespace, taken by a handler of the module, routed to `async` from its `configureContainer()` or with `#[AsMessage('async')]` (an unrouted message runs in the request that dispatched it). A job is dispatched once the writes it is about are committed, or a worker may take it before them. It fails, is tried again and set aside in `failed` like the jobs of the core, and the back office lists it there. A transport of the module's own needs a worker of its own, and the back office does not count the jobs waiting in it.
- `Thelia\Messenger\Monitoring\BackgroundJobsMonitor` answers what the back office shows of the background jobs. It tells whether a queue is configured, how many jobs wait in it when the transport can count them, and lists the failed jobs (`FailedJob`), the newest first, with what they were, why they failed and how many attempts they took. When `failed` is in the shop database, the list is read in SQL (`ShopDatabaseQueue`), so past the limit the oldest are left out, never the newest; heavy jobs that share the queue of the others are counted once (`ConfiguredQueues`). A job the shop cannot read is not offered for replay (`FailedJob::\$replayable`). A failed job can be replayed, which takes it out of `failed` and puts it back on the transport it failed on, or runs it at once without a queue (a job that fails again, or cannot be put back, is set aside again; if even that fails, the caller is told both reasons and the log names the job by its id and class only), or it can be deleted. The screen answers to the new `admin.configuration.background-jobs` resource (`AdminResources::BACKGROUND_JOBS`, id 61 on a fresh install, added by `3.3.0.sql` with its title in the 8 install languages), since the description of a mail names its recipients and a reason may quote personal data.
- Web servers and workers must share two directories: `var/data-transfer/import`, where an uploaded import waits for its worker, and the export folder of the cache, where a worker writes the file the back office serves. Neither may be emptied by a deployment while jobs wait. The files of both are readable by their owner and their group only (0640), in folders made writable by their group (0770; a folder made before keeps its mode): the web server and the workers run under the same system user, or under users that share a group (`Thelia\Core\File\FolderFile::FILE_MODE`, `FOLDER_MODE`).
- Messenger writes the exception of a failed job to the log of the workers: `Thelia\Messenger\Log\FailedJobLogProcessor` names it there by its class, code and place instead, as the rest of the core does. The failed jobs screen shows a reason written for the administrator, or what the mail server answered with its credentials hidden (`Thelia\Mailer\TransportCredentials`); anything else reads as a server error. A job set aside by the shop throws `Thelia\Messenger\JobSetAsideException`. `MailerFactory::sendNow()` hands a mail to the server at once, queue or not: the back office uses it to test the mail configuration. `MailerFactory::sendTestMessage()` builds a message of the shop and does the same, refusing a shop without an address to send from, and writes nothing in the history of an order the test variables may name; `MailerFactory::sendTestMail()` does it for the test of the mail settings; both throw `Thelia\Mailer\Exception\StoreEmailMissingException` (an `EmailNotSentException`, no longer final) for a shop without an address to send from. `MailerFactory::parserFor()` gives the parser a message is rendered with, for the back office to preview a message with the parser that sends it; it replaces the protected `MailerFactory::getParser()`, which set the template definition too (a class extending `MailerFactory` sets it after `parserFor()`). An archive is written under a private umask (`FolderFile::writingPrivately()`, files 0640 at most), from the first file added to the save: a tar creates its file at the first add, a zip when it saves. An archiver that made a folder there would make it without the x bit: an archiver creates files only, and so does the `$onProgress` closure of `ExportHandler::export()`, called meanwhile for the files added. The `admin_test_mail` rate limiter (10 test mails in 10 minutes) is declared for the back office to hold each administrator to, for both tests. The `admin_lost_password` rate limiter (5 requests an hour for one administrator) is declared for the lost password form of the back office: whoever knows a login mails that administrator a few links an hour, and a request that names an administrator no longer renews the attempts of its caller. The limit holds whoever asks: for the hour after five requests, the administrator named is told to wait too, and another administrator may set their password from the back office meanwhile. A queued mail holds the content of its attachments: one attached by its path (`attachFromPath()`) is read when it is queued, and a queued mail naming a file of the server, or of a class or holding a part the shop does not send mails with (a `TemplatedEmail` not rendered yet among them: render it before sending it, the worker renders nothing), is never sent (`Thelia\Messenger\Serializer\QueuedMailFiles`). An attachment is held in memory when the mail is queued and stored in the queue: a large one is bounded by the `max_allowed_packet` of the database.
- DDEV runs a worker on `async` and `async_heavy` (`.ddev/config.worker.yaml`), so a developer who names a queue in `.env.local` sees the jobs run as in production; without a queue it waits and does nothing. The recurring tasks are left out of it, as they would purge the development database at night.
- `thelia:messenger:purge-failed --older-than=30` deletes the jobs set aside for longer than that many days (`--dry-run` counts them); in the shop database, in one statement, by the date its row was written. A failed job keeps everything it was dispatched with, an order confirmation the address and the content of the order, and nothing else removes it.
- An export asked for in the back office is a job (`Thelia\Domain\DataTransfer\Job\ExportJobLauncher`, table `export_job`), routed to `async_heavy`. Without a queue it runs in the request and comes back finished, as the export did before. With a queue the page is free at once, and the row tells how many rows are written so far, then where the file is, or why it failed. `ExportHandler::export()` takes an optional `$onProgress` closure, told the rows written every `DataTransferProgress::STEP` rows, and `Thelia\Domain\DataTransfer\Export\ExportPeriod::resolve()` turns the year and month of the back-office form into dates (an empty bound is no bound), and refuses anything else with a message rather than a server error. A finished export is never run twice, and one being run is not run a second time at once: a worker takes a job with a conditional update (`JobClaim`), and a job left running by a worker that died is taken again once it has given no sign of life for an hour, the redeliver timeout of the Doctrine transport. A message that finds its job running is not dropped: it is looked at again 10 minutes later, for up to 12 hours, then set aside with the failed jobs (`JobLifecycle`), so a job whose worker dies after the message was delivered again is still taken over. A message looking again never restarts a job that failed meanwhile; a job replayed by an administrator, from the back office or with `messenger:failed:retry` (`ReplayedJobMiddleware`), starts afresh; an export reports its progress, and an import its rows read, as it goes, so a long one is never taken from under its worker. `ImportHandler::import()` takes an optional `$onProgress` closure for that. A failed one is recorded on its row and goes straight to `failed`, where replaying it starts it over. The row, and the failure transport the back office lists, say why only in words written for the administrator (an exception implementing `Thelia\Exception\UserFacingFailure`: `DataTransferNoDataFoundException`, and the new `HandlerUnavailableException`, `MissingColumnsException`, `JobRefusedException` and `UploadRefusedException`, which extends `FormValidationException`; `FormValidationException` itself is not one); any other failure reads as a server error, and the log names it by its class, code and place rather than by a text that may quote a customer (`Thelia\Messenger\JobFailureMessage`). A job the queue refuses says so too, and so does a message that fails before its job is taken (the row left to the run that holds it). The failure transport keeps only that text, never the exception it came from; a job whose row is gone fails for good instead of passing for done. `maintenance:purge` deletes the export jobs done more than 7 days ago, and any other after 31 days, a day longer than the failed job they can be replayed from (it ages from the day it was set aside); their files are already gone after a day (`DataTransferJobPurger`). Deleting a failed import from the back office deletes its uploaded file at once (`Thelia\Messenger\Event\FailedJobRemovedEvent`, dispatched by `BackgroundJobsMonitor::remove()`), unless the import is still marked running, and a job deleted that way before it ever ran no longer reads as waiting for a worker (`RemovedJobRowListener`). An export that fails leaves no half-written file behind, nor a file its row could not record, writes no zip only to delete it, keeps only its archive once archived (the file it was made of went on holding customer data until the purge), fails when the archive was not written instead of passing for done, and gives a sign of life while it adds images and documents to its archive. A worker running export after export never tells one the rows of the previous one. The archive of an import is closed once it is extracted. A cache clear asked for by a job, or by the command of a recurring task the worker runs, stops its worker once the job is acknowledged, and runs when the worker's command ends, an exception included (a fatal error or a killed process loses it: run `thelia:cache:clear`), so the worker never loads a listener from a container file the clear deleted and a clear that fails never leaves the job to be replayed; `messenger:failed:remove` and `thelia:messenger:purge-failed` leave it to `maintenance:purge`, 30 days at most. In the shop database, the back office replays or deletes a failed job on a condition: two administrators acting on the same job at once act once, and a job a worker consuming `failed` holds is left to it. `messenger:failed:retry` holds nothing while it asks what to do: a job replayed from the screen and from that command at the same moment may be sent twice. The `admin_data_transfer_launch` rate limiter (10 launches in 10 minutes) is declared for the back office to hold each administrator to.
- An import asked for in the back office is a job too (`Thelia\Domain\DataTransfer\Job\ImportJobLauncher`, table `import_job`, message `RunImportJob` routed to `async_heavy`). The uploaded file is moved to `var/data-transfer/import`, out of the cache a deployment empties, under a path relative to the project and a name cut to 100 characters, and deleted once the import is done or the queue refuses the job. Without a queue the import runs in the request and the page tells its outcome as before. With a queue its row tells the rows it changed and the ones it refused, with their reason. A finished import is never run twice, nor run twice at once (`JobClaim`). It runs in one transaction, which also records its outcome: stopped half way, by an error, a killed worker or a deployment, it leaves the catalog as it was, and the catalog and the row never disagree. A caller that already holds a transaction keeps it, and an import that fails half way inside it is then the caller's to roll back: do not launch an import inside a transaction of your own. A refused row quoting a cell that is not UTF-8 is kept, the import still done, and thousands of refused rows keep the first ones with how many more there were. A row whose save fails inside the import's transaction (a module catching the failure) stops the import at that row, nothing imported, instead of failing at the commit; the stock import checks a GTIN and a part number before saving for that reason (`ProductSaleElements::assertIdentifiersAreValid()`). A file that does not parse is refused with a message the administrator can act on, and only a file of the import storage is ever read. An archive is looked into before it is extracted (`ArchiveInspector`: at most 1000 entries and 512 MB once extracted, no name climbing out of its folder under any name an extractor may give it, no link; a tar is read header by header through its compression, never held in memory), both when it is uploaded and when it is imported, what was really extracted is measured, then extracted next to the upload, and the extracted copy is removed once the import is over, whatever came of it. Its sign of life goes through the second connection (`JobHeartbeat`, `Thelia\Messenger\Transport\ShopDatabaseConnection`), so it is seen while the import still writes. A failed one goes to `failed`, where replaying it starts over from the first row. `maintenance:purge` deletes the import jobs done more than 7 days ago, any other after 31 days, and the files they still hold, never a file outside `var/data-transfer/import`, never a folder, and a link found there as the link (`ImportStorage`, `Thelia\Core\File\FolderFile`); it also sweeps from there any file older than 31 days, which no row can still hold. Exports and imports share `Thelia\Domain\DataTransfer\Job\JobStatus`.
- The recurring tasks of the shop are declared with it (`Thelia\Scheduler\TheliaSchedule`, `symfony/scheduler`) and run by a worker consuming `scheduler_thelia`, next to `async`. They are: `sale:check-activation` every minute, `content:publish-scheduled` every minute, `maintenance:purge` at 3:30, `thelia:messenger:purge-failed` at 4:00, and `currency:update-rates` only when `THELIA_SCHEDULE_CURRENCY_RATES` is given an expression, since it overwrites every rate, the ones set by hand included. Each expression comes from `THELIA_SCHEDULE_SALE_CHECK`, `THELIA_SCHEDULE_CONTENT_PUBLICATION`, `THELIA_SCHEDULE_MAINTENANCE_PURGE`, `THELIA_SCHEDULE_FAILED_JOBS_PURGE` and `THELIA_SCHEDULE_CURRENCY_RATES`, and an empty one leaves the task out. Nothing runs while no worker consumes the schedule, so a shop keeping these commands in its crontab keeps them there and must not do both. The sale check switches back on a sale turned off by hand inside its dates, as the command always did. The schedule is locked (`LOCK_DSN`) and remembers its last run, so two workers never run a task twice and a worker coming back catches up the last missed run only. A module adds a task with `#[AsCronTask(..., schedule: 'thelia')]` or `#[AsPeriodicTask(..., schedule: 'thelia')]` on a command or a service. A task that fails is not set aside in `failed`, Messenger only sends there what came from a queue: its last failure is kept with the state of the schedule (`Thelia\Scheduler\RecurringTaskFailures`) until a run goes through, or a month at most from its own date, and the back office lists it.

## Webhooks

- A shop can notify third-party addresses of what happens in it. A subscription (`webhook_subscription`) is an address, the published events it asks for, a secret, a payload mode and a state (`active`, `inactive`, or `error` once the retries ran out); every request sent is a row of `webhook_delivery` with the answer, the duration and the signed body. Both tables arrive empty on a shop that updates, so nothing is sent until a subscription exists. This lot is the core only: the admin API resource is #316 and the back-office screens #315.
- The events a subscription can ask for are a short list of business events, not the internal ones: `order.created`, `order.status_changed`, `order.paid`, `customer.created` and `product.updated` (`Thelia\Domain\Webhook\WebhookEventCatalog`). A module adds its own by appending `name => ['resource' => ResourceClass::class, 'groups' => [...]]` to the `thelia.webhook.events` container parameter and calling `WebhookPublisher::publish($name, $model)` from its own listener. There is no stock event: the core takes stock with one atomic statement that dispatches nothing, so a stock webhook would need an event of its own first. `product.updated` is published when the product row, its text in the edited language, its default combination or its default category changed; `PRODUCT_UPDATE` is dispatched on every save, so an unchanged save publishes nothing. A price, a weight or a stock quantity goes through the combination events and does not publish it.
- The body is `{"id", "type", "created_at", "data"}`: `data` is the object as the admin API shows it (same serialization groups), or only its `id` for a subscription that asks for identifiers, which keeps personal data out of the request. The payload is built once per event and shared by the subscriptions of the same mode.
- Every request is signed: `X-Thelia-Webhook-Signature: v1=<hex>` is the HMAC-SHA256 of `<timestamp>.<raw body>` with the secret of the subscription, `X-Thelia-Webhook-Timestamp` is the Unix time and `X-Thelia-Webhook-Id` is the unique identifier of the delivery, the same on every retry, so a receiver can drop a duplicate: delivery is at least once, never exactly once. `WebhookSigner::verify()` compares in constant time and refuses a timestamp more than five minutes away. The secret is stored in clear, like the shared key of the second factor: a signing key has to be readable to sign, and it never appears in a log, in the delivery log or in an error message (a receiver that echoes it back has it replaced by `[redacted]` in the stored answer).
- The delivery is a job (`Thelia\Domain\Webhook\Message\DeliverWebhook`, routed to `async`), so with a queue and a worker a slow receiver never holds back the order being saved. With a queue, a failed attempt is retried after 1 minute, 5 minutes, 30 minutes and 2 hours (five attempts in all, `WebhookRetryPolicy`), then the delivery is `failed` and the subscription goes to `error` and stops receiving. Without a queue (`MESSENGER_TRANSPORT_DSN` empty or `sync://`) the job runs in the request that raised the event: a receiver that stays silent holds that request for up to 10 seconds per subscription, a failure is not retried and the subscription is left active, each failed delivery waiting to be replayed. A production shop that uses webhooks configures a queue and runs a worker; the subscription list of the back office warns while none is configured (`WebhookDeliveryTransport`). A delivery that is no longer pending, succeeded or failed, is never sent again, so a job delivered twice sends once. The order of arrival is not guaranteed, a retry of an old `order.status_changed` can reach the receiver after a newer one: `created_at` of the body tells which is older. Publishing never throws: a failure to publish is logged and the order, the account or the product is saved as before.
- The address is entered by an administrator, so it is checked as an attack vector: `https` only (`thelia.webhook.allow_insecure_urls` allows `http`), no credentials in the address, no `localhost` or internal suffix, no private, reserved, loopback or link-local address in any spelling (`127.1`, decimal, hexadecimal, IPv6, NAT64, 6to4, site-local `fec0::/10`, discard-only `100::/64`, IPv4-translated `::ffff:0:0:0/96`), a list the client (`WebhookHttpClientFactory`) shares with the validator (`WebhookUrlValidator::NON_ROUTABLE`). The check runs when the delivery is sent (the admin API of #316 is to run it when an address is saved) and reads the spelling of the address only: it resolves no name, so the client (`thelia.webhook.http_client`) is the barrier against a name that points to a private address. It refuses to connect to a private network whatever the name resolves to, follows no redirect and gives up after 5 seconds of silence and 10 in all.
- A receiver checks a request in four steps, here in PHP: read the raw body before any JSON decoding, refuse a timestamp more than five minutes away, compare in constant time, then drop an identifier already seen.

  ```php
  $body = file_get_contents('php://input');
  $timestamp = (int) ($_SERVER['HTTP_X_THELIA_WEBHOOK_TIMESTAMP'] ?? 0);
  $expected = 'v1='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);

  if (abs(time() - $timestamp) > 300 || !hash_equals($expected, $_SERVER['HTTP_X_THELIA_WEBHOOK_SIGNATURE'] ?? '')) {
      http_response_code(401);
      exit;
  }
  // $_SERVER['HTTP_X_THELIA_WEBHOOK_ID'] is the key that tells a retry from a new event.
  ```

- The subscriptions answer to a resource of their own, `admin.configuration.webhook` (`AdminResources::WEBHOOK`), granted to no existing profile: a restricted account that could create an address could send the orders of the shop to it.
- A subscription in full mode receives the object as the admin API shows it, with one difference: the API leaves out a field that is `null`, the body of a webhook keeps it as `null`, so the keys a receiver reads never appear or disappear from one event to the next. The body carries customer and address data: it is personal data sent to a third party, which the register of processing of the merchant has to list, and the identifiers mode is there for a receiver that fetches what it needs itself. The deliveries keep the signed body and so the same data, in clear, and are purged by `maintenance:purge` after `webhook_delivery_retention_days` days (30 by default; `--dry-run` counts them).

- A delivery has one more state, `cancelled`: a message that was already queued when its subscription was turned off, or went to `error`, is not sent and is recorded as such (`Not sent: the subscription is not active.` or `... is in error.`) instead of a `failed` delivery with attempts that never happened. A replay keeps the attempts already made (the count of requests really sent) and is one attempt, not a new cycle of retries: the administrator replays again if it fails. The log shows that it was replayed (`replayedAt`) but the answer of the earlier failed attempts is replaced by the answer of the replay. A cloned product publishes no `product.updated` (checked on a clone of a plain product). Without a subscription to `product.updated` the four reads that compare a product before and after the save are skipped. The delivery log has an index `(subscription_id, status, delivered_at)` for the last successful delivery shown by the back office, in `schema.xml`, `setup/thelia.sql` and `setup/update/sql/3.3.0.sql` (a development database that already ran 3.3.0.sql keeps its tables as they are).
- The back office, and the admin API of #316 after it, manage subscriptions through events rather than writing the tables: `TheliaEvents::WEBHOOK_SUBSCRIPTION_{CREATE,UPDATE,DELETE,ROTATE_SECRET,TEST}` carry a `WebhookSubscriptionEvent` and `WEBHOOK_DELIVERY_REPLAY` a `WebhookDeliveryEvent`, handled by `WebhookSubscriptionListener`. The listener checks what it is given: the address goes through `WebhookUrlValidator`, the events must be in the catalog, a subscription is created `active` or `inactive` (`error` is only ever set by an exhausted delivery, and only an administrator enabling the subscription lifts it, which also clears the failure). The secret is 64 hexadecimal characters drawn from `random_bytes`, handed to the event once on creation and on rotation, and never read back. A test request is a signed `webhook.test` delivery logged like any other, settled `succeeded` or `failed` on the answer. A replay is refused unless the delivery is `failed` and its subscription `active`; it starts the delivery afresh (attempts back to zero) and queues it, and a queue that refuses puts it back to `failed`. The failure of a replay never puts the subscription in `error` (`webhook_delivery.replayed_at` tells a replayed delivery): only an exhausted delivery that no administrator replayed does. An update sets only what the event carries, so a partial update leaves the payload mode and the state alone. The address check also refuses the shared (`100.64.0.0/10`), benchmarking, documentation, protocol-assignment and multicast ranges. Rotating the secret does not touch the deliveries already queued: a retry signs with the secret in force when it is sent, so a receiver that has not yet been given the new one refuses those retries.

- The admin API manages the subscriptions and reads the log. `/api/admin/webhook-subscriptions` has `GET` (collection, item), `POST`, `PATCH`, `DELETE`, and `POST /api/admin/webhook-subscriptions/{id}/secret`, which replaces the signing secret; `/api/admin/webhook-deliveries` is read only. Both answer to the `admin.configuration.webhook` resource (`AdminResources::WEBHOOK`) and have no front operation. A write goes through the events the back office uses, so one rule checks the address (the same `WebhookUrlValidator`) and the event names, and a refusal is a 422. The secret is in no read group: it is in the answer that creates a subscription and in the answer of the secret operation, never again, and no input can set it. A client writes `active` or `inactive`; `error` is only set by an exhausted delivery, and a `PATCH` that does not carry the state leaves it alone. The log shows the outcome of each request (event, status, attempts, HTTP code, duration, dates) and filters on `subscriptionId`, `event`, `status`, `deliveryUuid` and `createdAt`; it does not expose the signed body nor the receiver's answer, which hold personal data. Pages are 25 items long and capped at 50, below the global ceiling of 100. The payload format and the verification of a signature are documented in `thelia/docs`.

- Where the events come from. `customer.created` is published for a sign-up from the storefront (`CREATE_CUSTOMER_MINIMAL`), from the back office (`CUSTOMER_CREATEACCOUNT`) and for a customer created through the API; a guest checkout publishes nothing. The API writes the model without the actions, so `ResourcePersistedEvent` now tells whether the write inserted the row (`isCreation()`): a `Customer` created through the API publishes `customer.created`, an `Order` created through `POST /api/admin/orders` publishes `order.created`, and a `Product` written through it publishes `product.updated`, whether or not the write changed anything, since the API has no state from before the write to compare with. `order.paid` follows what the shop counts as paid (`OrderStatus::isPaid(false)`: `paid`, `processing`, `sent`): it is published once when an order comes into those statuses from outside them, not on a move between them.
- A webhook raised inside a transaction (an order status moved through the API) is written in that transaction and its message queued at once. With a queue, a worker that reads the message before the commit does not find the delivery: the handler looks again (up to 5 times, after 2, 4, 6, 8 and 10 seconds) instead of dropping it. Without a queue the request is sent before the transaction commits, so a rollback that follows leaves the receiver with an event that did not happen. A failure to save a delivery inside such a transaction makes Propel mark the transaction uncommittable: this is how Propel nests transactions, and a webhook cannot avoid it.
- Two indexes, `(event, created_at)` and `(status, created_at)`, serve the filters of the delivery log (`setup/update/sql/3.3.0.sql`, `setup/thelia.sql`, `schema.xml`).

## API

- An administration client can set the reference of a customer: `ref` is writable on `POST`, `PUT` and `PATCH /api/admin/customers`, and the model still generates it when it is left out. A reference another customer already holds is a validation error on `ref` (422) instead of the failed write of the unique index. A blank reference is refused as well (422), and a `PUT` that leaves `ref` out keeps the stored one. The customer cannot write it through the front API.
- The customer and address collections filter on `createdAt` and `updatedAt` (`updatedAt[after]=2026-10-01T00:00:00`, and `before`, `strictly_before`, `strictly_after`), so a client can read what changed since its last synchronisation, for instance `/api/admin/addresses?updatedAt[after]=...&customer.id=42`.
- `ResourcePersistedEvent` tells a creation from an update. The persist processor dispatches it with `OPERATION_CREATE` when the model did not exist before the write, which `isCreate()` answers, and with `OPERATION_WRITE` for an update, as before; `isDelete()` is unchanged, so a listener that only told a write from a deletion keeps working. The resource addons are saved, in the same transaction, before the event is dispatched.

## Tests

- The test suites can run in several processes at once. With `TEST_TOKEN=2`, `composer test:prepare` creates the database `test_2` and the suites use it, with their own container cache, Propel models, cache pools and lock directory. A module's tests get the same suffix from `Thelia\Test\TestToken` for anything they write into a directory the processes share.
- An integration test fails, with a message that says why, when the code under test commits or rolls back a transaction it did not open, and the rows of that test no longer stay in the test database for the tests that follow. `IntegrationTestCase` opens the transaction of each test under nested levels, which such a commit only counts down.
- `composer test:prepare` unregisters the sample modules a concurrent test left behind (`ZipUpgrade*`, `ThemeShipSample*`, `SchemaChange*`, `ConfigXmlLessProbe*`, `PropelInitService*`) and says how many it dropped. Their folders were gone but their rows stayed active, and every later boot of the test kernel failed with "Class ... not found". A test that writes a new sample module has to be named in that list.
- `composer test:prepare` warms the container the suites run with, the one without debug, as the CI does. The first test process used to compile it, and under mutation testing that process could be running a mutant.

## Security

- [GHSA-q679-2j8v-rh79](https://github.com/thelia/thelia/security/advisories/GHSA-q679-2j8v-rh79) — the API wrote the fields a module adds to a native resource (its addons) straight from the request body, without the write groups of the operation. A signed-in customer updating their account with `PUT /api/front/account/customers/{id}` could set any addon field the shop reserves to its administration, such as the customer family of CustomerFamily, and with it the prices and payment conditions of another family. The same request replaced the whole customer, so the fields the customer cannot write came back empty, the e-mail among them, and the customer could no longer sign in. An addon field is now written only when it is in one of the write groups of the operation, and the front account update changes the customer in place: what the customer cannot write keeps its value. Already fixed in 3.2.3 and 3.1.4.
- [GHSA-pq5m-7g9w-ppg8](https://github.com/thelia/thelia/security/advisories/GHSA-pq5m-7g9w-ppg8) — coupon usage limits are now enforced on paid and pending orders. A coupon limited to a number of usages, overall or per customer, could be used more times than allowed. Taking a usage, and checking the usages left when an order is placed or recorded, now happen in a single guarded step, and the orders waiting for their payment hold the usages they were placed with, for `coupon_unpaid_order_hold_days` days (7 by default; past that delay, or with 0, their usages are available to new orders again). Already fixed in 3.2.4 and 3.1.5.
- The environment variable that holds the key of an AI connection is chosen by the administrator, together with the address the key is sent to. Any variable named like a key could be named, so a secret of the server (a payment key, for instance) could be sent to an address of their choice by testing the connection. Only `THELIA_AI_*_KEY` and `THELIA_AI_*_TOKEN` variables are read now, and the usual variable of the provider only towards the address of that provider; the settings, the admin API and the connection test refuse the others, and a row saved before is read with the same rule.
- [GHSA-g996-jgxj-cgh4](https://github.com/thelia/thelia/security/advisories/GHSA-g996-jgxj-cgh4) — opening a return, on the front API or from the administration, can no longer take over a return line that already exists, including one of another customer: such a request is refused with 422 and the line stays where it was. On the front it is refused before the line is read. Already fixed in 3.2.5 and 3.1.6.

## Fixed

- The `public/.htaccess` no longer answers 500 to every request on an Apache that loads `mod_brotli`: it set `BrotliCompressionQuality`, a directive only allowed in the server or virtual host configuration. The compression level stays 5, the default of the module. An update does not replace the file of an existing shop: remove the line by hand.
- `opcache.preload` pointed at `config/preload.php` no longer kills PHP-FPM at startup with `Class "Thelia\Model\Base\…Query" not found`. The preload file Symfony writes next to the container now registers the directory of the generated Propel models (`var/propel/<env>/model`) before it loads the loops that extend them. `docs/opcache-preload.md` describes how to enable preloading.
- Every visible country has a title in each language a fresh install activates: Uganda, the United States and Canada had none in Spanish, and French Guiana, Réunion, New Caledonia and French Polynesia were named in French in the English list (New Caledonia and Réunion in the Spanish one too). The seed wording (`setup/I18n`) and `insert.sql` are fixed, and the `3.3.0.sql` update script fills the missing titles and rewrites a French title only while it still holds the seeded text, so a title a merchant edited is kept.
- The placement of an order checks the steps of the checkout in the order the tunnel serves them. It used to sort them on the position each step declares, so a module step at the position of the delivery, a step declaring a position the tunnel moves it from (`defaultPosition(): 10` with no row yet) or a step the merchant moved in `checkout_step` was checked elsewhere than where the buyer meets it. The order is resolved once, by `CheckoutProgressionService::providersInTunnelOrder()`, and two steps sharing a position are ordered by `CheckoutTunnelShape::compare()` everywhere, the back-office list of steps included (`CheckoutStepQuery::orderedByTunnel()` no longer settles the tie in SQL: pass its result through `CheckoutTunnelShape::sortRows()`).
- Storage reads what an uploaded file holds, so a module that stores a file through `FileManager` without the upload policy gets the same rule as the back office. A file whose content is a PHP script, or holds a PHP opening tag anywhere (`<?php`, and `<?=` in a text file), an image carrying a script included, is refused whatever its name, by storage and with a 415 by the upload policy (`FileConfiguration::containsPhpOpeningTag()`); and an image or a video whose extension contradicts its content is stored under the extension of its content, the base name unchanged (`photo.jpg` holding a PNG becomes `photo-1.png`). The image cache no longer links to nor copies into `public/cache/` a source whose content is not an image: it throws an `ImageException`. `docs/security/media-directories.md` gives the optional Apache and nginx blocks that keep the web server from running PHP under `public/cache/`.
- A module with no `Config/config.xml` no longer stops the container from compiling with a `FileLocatorFileNotFoundException`, and can be installed, activated and deactivated: the module validator only requires `Config/module.xml`. The file is optional, as `config_<env>.xml` already was: hooks, loops, forms and services are discovered without it, and it is read only when the module ships one.
- A module that changes the database schema from one of its lifecycle methods, an `ALTER TABLE` from a `Config/update/*.sql` script for instance, no longer leaves the rest of the process without transactions. MySQL and MariaDB commit the open transaction before such a statement, and Propel kept counting it: every later `beginTransaction()` opened nothing and every `rollBack()` undid nothing, for the hooks of the module, the other modules of a `module:refresh` and the rest of the request. `install()` and `update()` (`ModuleManagement::updateModule()`), `preActivation()` and `postActivation()` (`BaseModule::activate()`), `preDeactivation()` and `postDeactivation()` (`BaseModule::deActivate()`) and `destroy()` (module deletion) now run through `Thelia\Module\ModuleTransactionGuard`, which hands the transaction back at the level it found, also when the module opened a transaction of its own around the schema change or failed after it; the error of the module is the one that reaches the caller. A warning is logged when the module ended the transaction, pointing to `postUpdate()` for an update.
- A module whose `hook.event_listener` tag has no `type` attribute no longer stops the container from compiling with a `TypeError`: the listener goes to the front-office hook, the default the code meant.
- `FileCreateOrUpdateEvent::getParentName()` returns an empty string when no parent name was given. The back-office upload hands the event a null name (`FileProcessorService::processFile()` reads it from an empty instance of the parent model), so a listener of `TheliaEvents::IMAGE_SAVE` that read it stopped every upload on a `TypeError`, and so did the "failed to be saved" message of `BaseCachedFile::saveFile()`, which hid the real failure.
- `attr('category', 'url')`, and every attribute of a catalog object that a getter translates itself (`url` of a product, a brand, a folder or a content, `meta_title`...), is read in the language of the page, like the texts. The model kept the default locale of its class, so the address of a category on a French page was `/?view=category&lang=en_US&category_id=…`, which a shop without English redirects to its home page.
- `POST /api/front/carts` (and `POST /api/admin/carts`) create a cart without discount when the body does not name one. The resource carried a null discount into the INSERT: the call answered 500 (`Column 'discount' cannot be null`) on a shop updated from Thelia 2, whose `cart`.`discount` column is NOT NULL, and stored NULL instead of zero on a fresh install.
- The promotional price of an order line is a `DECIMAL(16,6)` on a shop updated from Thelia 2, as on a fresh install. It was a `VARCHAR(45)`, which the SQL that totals an order rounds as a floating point number: a promotional price ending in a half cent, 63.325 for instance, made an order total one cent lower than the cart the buyer paid from. The `3.3.0.sql` update script converts the column. The orders placed before the conversion keep the total of their invoice: the script stores the last order id in `last_text_promo_price_order_id`, and the totals of those orders, in the order list, the invoice, the API and the exports, are still read from the price as text.
- Deleting an image or a document, in the back office or with a DELETE on the API, removes what the shop published to serve it: the link or copy in the cache directory, the resized versions and the variants of the image filters. They used to stay served at the same address, and a deletion over the API also left the stored file on disk. A copy published in `copy` mode is removed only when it holds the content of the deleted file: a category image and a product image can both be stored as `logo-8.png`, and deleting one keeps the copy of the other.
- `ComposerHelper::dumpAutoload()` runs Composer with the PHP binary of the current process. It started `vendor/bin/composer` as a command, so its `#!/usr/bin/env php` shebang took the first `php` of the `PATH`: on a host whose default CLI is older than the one running Thelia, `template:set` printed `Composer dump-autoload failed: ... You are running 8.2.33` and the autoloader was not regenerated.
- A French VAT number that does not carry the 9 digits of a SIREN after its two character key, `FR12` for instance, is refused on the front, the API and the back office. With no SIREN to read, the key check was skipped and the number passed. An address that already stores such a number shows the message on its next save, and at checkout when it is the invoice address.
- The `lang` argument of the loops that extend `BaseI18nLoop` (`country`, `title`, `module`, `product`, and so on) now chooses the language their texts are read in, as it did in Thelia 2. It was declared but ignored: the texts always came in the language of the session, so a document printed for a customer in another language than the administrator's, or rendered by a command, named countries and civilities in the wrong language. The argument takes a language id or a locale; without it, the language of the session applies, then the default one.
- A stored cart discount shared over several promotions no longer lists a negative amount when every share rounds up: two cents over four promotions listed 0.01, 0.01, 0.01 and -0.01, and the untaxed amounts had the same flaw. Each share is now capped by what is left, so the listed amounts still add up to the stored discount.
- The pro rata split of a postage over the tax rates of a cart no longer gives a negative share: two cents over four equal rates gave the largest one -0.01.
- Two renditions of an image no longer share a cache file. Their options were joined without a separator, so a 12×3 rendition and a 1×23 one got the same file name, and the quality was not part of it.
- `ProductFacade::createWithPSE()` keeps the default tax rule of the shop when the caller gives none. It wrote tax rule 0 on the product while filling its combination, which the foreign key refused.
- `getExpirationDate()` of `CouponInterface` and `CouponAbstract` returns a `\DateTime`. Both declared a class that does not exist, so a call failed with a `TypeError`, and PHP refused to load a coupon type that implements the interface with a `\DateTime` return type.
- `Tlog::log()` accepts the PSR-3 level names, `LogLevel::WARNING` and the others. It wrote nothing for them, although `Tlog` implements `Psr\Log\LoggerInterface`.
- `I18n::realEscape('')` returns an empty SQL literal instead of a closing parenthesis without its opening one.
- `I18n::getDateTimeFromForm()` no longer fails on a `Thelia\Tools\DateTime` class that does not exist.
- `OrderProductQuery::getSaleStats()` accepts the dates of the period, which it refused with a `TypeError`, and applies the end of the period when no start is given.
- The dates of an export reach the file as `Y-m-d H:i:s` text. `AbstractExport::beforeSerialize()` compared them with a class that does not exist and let them through as objects.
- An environment variable again overrides a configuration variable that has no row in the `config` table. `PASSWORD_LENGTH` or `SESSION_CONFIG_SAVE_PATH`, for example, were ignored and `ConfigQuery::read()` returned its default.
- A line written through a subclass of `Tlog` names the file, line and function of the code that called the subclass, and the file filter of `Tlog` applies to that code. The subclass was never recognised, so every line named the subclass itself.
- A coupon condition that refuses an operator, an amount, a currency or an empty country list names itself in the error it logs (`MatchForTotalAmount`, `MatchDeliveryCountries`). The message used to name the abstract class that holds the check.
- A PUT on a Propel API resource reads the serialization groups of its properties whether they are declared with `Symfony\Component\Serializer\Attribute\Groups` or with the deprecated `Annotation\Groups`. With `Attribute\Groups`, a property left out of the payload was not reset and a property the client may not write was overwritten with its default.
- A PUT on a Propel API resource no longer fails with a `TypeError` when a property left out of the payload declares a single group as a string, `#[Groups('product:write')]`, or when the operation names no write group; the property is reset like any other writable one.
- The delivery country condition of a coupon matches a cart by the country of its delivery address again. Since 3.0.0 it refused every cart, with or without a delivery address. `FacadeInterface::getDeliveryAddress()` now returns `null` when the cart has no delivery address yet, instead of failing with a `TypeError`.
- A `database.yml` whose `database` node holds no connection is refused when the configuration is read, with a message that says so. The shop used to boot without any connection and fail later, far from its configuration.
- A return that carries the postage back refunds what the customer paid for it. The postage of an order is stored tax included, and the refund added its tax a second time: a 6.00 postage holding 1.00 of tax refunded 7.00.
- Two requests opening returns on the same order at the same time no longer both get the last returnable unit of a line, nor both carry the postage back. Every path that opens a return or raises its quantity (the front and admin API, the PATCH of the quantity of a return line, `TheliaEvents::ORDER_RETURN_CREATE`) runs in `Thelia\Domain\OrderReturn\Service\OrderReturnWriteTransaction`, which locks the order, then its lines by increasing id, before the transaction reads anything: a request that waited on those locks reads what the one before it committed. Two requests naming the same lines in opposite orders no longer deadlock, and a deadlock the database breaks anyway is a refusal inviting a retry, `Thelia\Domain\OrderReturn\Exception\ReturnRequestConflictException` (a `ReturnNotAllowedException`), which the API answers 409 instead of a 500. A return opened inside a transaction its caller opened checks the quantities with locking reads, and sees what was committed after the caller's first read.
- Raising the quantity of a return line through its admin PATCH leaves only that line out of the returned quantity, no longer its whole return: the other lines of the return on the same order line still hold their units.
- The admin PATCH of a return line, the reception of a return and a change of its status decide on the return and its lines as they are once the order and its lines are locked. A received quantity is no longer checked against, nor written next to, a quantity another admin lowered in the meantime (two units received for one asked, restocked and refunded), and a move to `received` restocks and refunds what was received when it got the locks. A PATCH of a line that changed between the read the server makes of it for the request and the locks, on any field the PATCH writes, answers 409 and writes nothing, to be sent again on the line as it now is; that guards this window only, not two administrators who read the line at different times, and a PATCH applies to the line as the server reads it, on the fields it sends. A reception or a status change run inside a transaction its caller opened reads the return and its lines with locking reads, so a quantity committed after the caller's first read is no longer decided on at its old value. The PATCH and the status transition (`POST /api/admin/order_returns/{id}/transition`) also answer 409 when the database breaks a lock conflict; the reception, which the core serves through `TheliaEvents::ORDER_RETURN_RECEIVE` only, raises `ReturnRequestConflictException` then.
- The admin PATCH of a return line no longer writes its `orderProduct` nor its `orderReturn`. A line could be moved onto the line of another order, or into another return, under locks taken on its own order, and its reception then restocked the wrong sale element. The PATCH now answers 400 when its body names `orderProduct` or `orderReturn` (`Thelia\Api\Serializer\AdminOrderReturnLinePatchDenormalizer`) instead of ignoring them; any other attribute it does not write, such as `@id` or `refundAmount`, is still ignored, so a body read by a GET can be sent back. It answers 409 when the line, once locked, is no longer on the order line and the return it was read on. Both relations are still written when a return is created with its lines.
- A line of a return that can no longer be received (received, settled, refused, expired) can no longer be changed through the admin PATCH: a new quantity, received quantity, condition or resellable flag answers 422, since the stock and the refund were settled without it. A PATCH that leaves the line as it is still goes through. `OrderReturnStateMachine::canStillReach()` tells whether a status may still lead to another one.
- A return opened on the front API answers the same refusal, same status and same message, for an order that does not exist and for an order of another customer. Naming a missing order answered 400 (`Item not found for ...`) and naming somebody else's order answered 422 (`This order cannot be used for a return.`); both now answer that 422, and so do an order product that is on another order and one that does not exist (`This product line does not belong to the order.`). The refusal no longer echoes the identifier the caller sent. This is the answer of this request only: other routes, such as `GET /api/front/account/orders/{id}`, still tell a missing order from a foreign one. A reason that does not exist keeps its 400, and the administration, which names real rows, keeps its precise messages. `Thelia\Api\Serializer\FrontOrderReturnRelationDenormalizer` raises the refusal when the IRI of the `order` or of a line's `orderProduct` points at nothing.
- A return request whose line has no `quantity` is refused with 422 (`A return line must name the quantity to return.`) instead of a fatal error, on the front and the admin API.
- A return is refused with its own message when its order was cancelled, refunded or is not paid yet, in place of `The return window for this order has closed.`, which read as "too late". A status the shop lists in `order_return_order_statuses` is still accepted, so a shop that takes returns on such an order keeps doing so. The messages are in English.
- `RulePreviewService::preview()` without `editedRuleId`, for a catalog price rule not saved yet, chains the rule after the running rules of the same priority, which is where it runs once saved. It used to place it before them, so the preview could show a price the saved rule would never give.
- A process that serves several requests in a row, such as a runtime in worker mode, no longer starts a visitor with the cart the previous visitor had before saving it. `Session` keeps that cart in a static property, now emptied when a main request starts and when the kernel resets its services.
- A coupon that offers the postage no longer fails when the shop checks whether the postage is free: when the postage of a cart or an order is set, in the postage estimate, and in the `is_delivery_free` attribute of the API. Since 3.0.0-beta1 a coupon kept its countries and delivery modules as arrays of plain values, and `CouponManager::isCouponRemovingPostage()` and `CouponFreeShippingEvaluator::isCouponRemovingPostage()` failed on them with an `Error`. `getFreeShippingForCountries()` and `getFreeShippingForModules()` of `CouponInterface` now return the `CouponCountry` and `CouponModule` rows their callers read.
- `CouponManager::decrementQuantity()` and `incrementQuantity()` return the usages a customer has left on a coupon counted per customer. They took the previous usages off twice: on a coupon with three usages, the second one returned 0 instead of 1. The stored counts were right.
- The coupons that remove an amount or a percentage on products, categories or attribute values, and the free product coupon, apply to every product, category or attribute value selected in the back-office. The back-office saved only the first entry of the list, and the ids it stored never matched a cart line because they were read back as strings, so such a coupon discounted nothing. A coupon of these types saved from the back-office kept only that first entry: open it, select the whole list again and save it.
- A reserved operation that is not running stays out of the operations a front-office visitor can list, the `sale` loop with `active` at `0` or `*` included. While no reserved operation was running, `ReservedSaleVisibility::applyToSales()` left every operation in, so an operation being prepared for named customers showed to anybody.
- The coupon conditions on products, categories, customers, delivery countries and billing countries match the ids saved from the back-office. Since 3.0.0 they compared the integer ids of the cart, the customer and its addresses with the ids the back-office stores as strings, so the "in" operator never matched and "not in" always did, even for a listed product. The ids are now read as integers, which also fixes the conditions already saved: there is nothing to save again.
- A free product coupon whose effects hold no offered product or offered category, as the API can store them, is read without the two "Undefined array key" warnings it raised on every cart evaluation since 2.0.3. It offers nothing, as before.
- A coupon condition on the number of units in the cart no longer fails with a `TypeError` as soon as the cart holds a line. Since 3.0.0, `BaseFacade::getNbArticlesInCartIncludeQuantity()` declared an `int` and returned the sum of the line quantities, which are floats: adding a product to the cart failed while such a coupon was in use or such an automatic promotion was enabled. It returns the exact sum again, as in Thelia 2, so a product sold by weight counts for its decimal quantity, and `FacadeInterface` declares `int|float` (an implementation that declares `int` stays compatible).
- The coupon conditions on the number of articles, the number of units and the cart total match with the "equal to" operator. Since 3.0.0 the comparison is strict, and the number the back-office saves is a string, so "equal to" never matched. The number is now read as an integer, or as a float for the total, which also fixes the conditions already saved.
- The payment step no longer fails when a listener stops the propagation before the core sets the amount limits of a payment module. `IsValidPaymentEvent` declared its minimum and maximum amounts without a default, and only the core listener (priority 128) set them, after the event of the module itself (`TheliaEvents::getModuleEvent()`). A listener of a higher priority on `MODULE_PAYMENT_IS_VALID`, as a gift card module registers when the cards cover the cart, or a listener on the event of the module that stopped the propagation left them unset, and `PaymentModuleService` failed with "must not be accessed before initialization" on the payment module list. The two amounts are now `null` until a listener sets them, `getMinimumAmount()` and `getMaximumAmount()` return `?float`, and the `PaymentModule` resource, whose amounts were already nullable, exposes `null` for such a module.
- The `default_lang_without_translation` setting is read as an integer. The back office stores it as the string `'0'` or `'1'`, and two readers compared it strictly with the integer constants of `Lang`, so each of them followed only one of the two stored values. `CartItem::getProduct()` never fell back to the default language: a product without a translation in the requested language showed an empty title in the cart. `ModelCriteriaTools::getFrontEndI18n()` never applied the strict mode: the front loops that extend `BaseI18nLoop` and the `attr()` lookups of `AttributeAccessService` kept showing the texts of the default language when the shop asked for the requested language only, and the loops listed the items that have no translation in it. `ConfigQuery::getDefaultLangWhenNoTranslationAvailable()` now returns an `int`, which also fixes the values already saved.
- `thelia:demo:import --reset` also empties `rewriting_url`. Before, the rows of the first import stayed behind, the table doubled on each reset, and the new products got a `-2` slug while the old URLs answered 404.
- The demo products no longer share one `created_at`: they are a day apart, so the newest-first and oldest-first sorts of a category differ on a fresh install.
- The demo importers write the file of a product, category, brand, content or folder image for every active language. Before, only `en_US` had it and the demo images disappeared once another language was the default.
- The currency select of the coupon condition on the cart total lists the visible currencies only, as the sale screen does.
- Typos fixed in the English coupon texts ("offer", "order cost", "subtract", "one or more customers"). The translation catalogs are keyed on the English text, so the keys were renamed in every `Config/I18n` catalog.
- The description of the conversion funnel export says what the code does: without a period, the export starts at the earliest date the cart retention window still covers.
- The comments on the address forms say that the SIRET and the VAT number are optional and that their format is only checked once typed.
- `RewritingUrlQuery::getResolverSearch()` builds a `ModelJoin`, which ends the Propel warning raised on each rewritten URL.
- The country choices of `CountryService::getAllCountriesChoiceType()` are sorted on the localized title of the current language, not in the order of the seed data.
- A request to `/api/front/...` that authenticates with a bearer token gets the reserved prices of the customer of the token, even when it also carries a front-office session cookie for another customer. `CurrentCustomerProvider` read the session first, so the price followed the session; the session is now the fallback, for the theme that calls the API in-process with no token.
- A process that serves several requests in a row, a worker runtime or a test sending several requests through one kernel, no longer renders a request with the parser the previous request picked. `ParserResolver` keeps that parser in a static property, now emptied when a main request starts and when the kernel resets its services.
- `POST /api/front/carts` creates the cart of the customer whose token the request carries, in the currency being browsed (the default currency of the shop without a session). Both were left NULL. A guest token still creates a cart that belongs to nobody, its scope being the one cart it was issued for.
- Signing in through the API no longer triggers the Symfony 7.3 deprecation of `eraseCredentials()` on `Customer` and `Admin`: the core sets `security.erase_credentials` to false unless the project sets it, the API firewalls being stateless and the session login erasing the password itself. `SessionUserAuthorizationChecker::isGranted()` takes the `?AccessDecision $accessDecision` argument of the Symfony interface and passes it on.
- The prod container of a checkout of this repository builds with the TheliaCMS module active. The page builder bundle the module depends on was registered for the dev and test environments only; it is now registered in every environment whenever it is installed, and still left out of an install without the development packages.
- A new cart line beyond the stock is refused with `NotEnoughStockException` wherever it comes from (`CART_ADDITEM`, `CartFacade::addItem()`, a module), unless the shop does not check the stock or the product is virtual. Only the `thelia_cart_add` form checked it, so a line added another way could hold a sale element out of stock. The units the cart already holds of that sale element in other lines count against the stock, so a second line, or a free product gift, cannot exceed it.
- An API read joining many translatable relations no longer fails with "MariaDB can only use 61 tables in a join" once five or more languages are active, as `/api/front/account/orders/{id}` did. The read still joins the translations of every active language while the query stays under the limit; past it, the relations reached last are read without their translation joins and their translations are loaded from the models, so the payload is unchanged.
- A free product coupon whose gift is out of stock no longer offers it: the product that triggers it is still added to the cart, without an error, and the gift is tried again on the next evaluation.
- `setup/update.php` stops with exit code 8 when the kernel fails to boot a second time, after the caches were removed again, instead of a fatal error with exit code 255. On a live shop the web server can recreate the cache directory under its own user while the script runs: the message names that user and gives the command to remove the directory. The user named for the files of the previous release that could not be deleted is the owner of the directory holding them, no longer the owner of the moved directory.
- Deleting a product, a category, a content, a folder or a brand deletes the files of its images and documents, and their published copies, from the back office and through `DELETE /api/admin/{products,categories,contents,folders,brands}/{id}`. The image files stayed on disk, the media of a brand and every media deleted through the API too. The media are read before the item is deleted and their files deleted once the deletion is committed, by `Thelia\Domain\Media\DeletedItemMedia`, through the `IMAGE_DELETE`, `DOCUMENT_DELETE` and `PRODUCT_VIDEO_DELETE` events; a deletion rolled back keeps them.
- Deleting a category deletes the image and document files of its subcategories too, which their rows took with them through the foreign keys. The files of the products deleted with a category are deleted once the category deletion is committed: a category deletion rolled back after its products were deleted kept the products and lost their files. A deletion nested in another one hands its media to `Thelia\Domain\Media\PendingMediaDeletions`, emptied when the outermost deletion is committed, dropped when it is rolled back.
- A public sale switched to a reserved audience no longer leaves its discount readable by every visitor in `promoPrice` of the front API (and in the `PROMO_PRICE` of the loops). Taking a sale off its products, which the switch, a deactivation, an end of sale and clearing every sale do, now sets `product_price.promo_price` back to the price, the value of a product that nothing discounts; it kept the discounted price while `promo` went back to 0. The update gives the catalog price back to the products of a reserved sale that no public promotion flags, on the shops where the switch already happened.
- `Thelia\Tools\RedirectUrl::isSafe()`, which checks the `success_url` / `error_url` fields and the return URLs, now rejects a URL that contains a control character. A tab or a line break inside `/\t/evil.example.net` is dropped by a browser, which then follows `//evil.example.net`: the redirection left the shop.
- AI connection test: it calls a model the connection serves (the one a range or a usage runs on it, else a cheap probe model the provider preset declares, a dated one for OpenAI) and names it in the error. It used to call the first model of the catalogue by name, `codegeex4` for Ollama (404) or `chat-latest` for OpenAI (absent in the EU region). Ollama, OVHcloud, Albert and compatible connections with no model chosen get the "no model" message instead of a call.
- OpenAI in the European region: the table of OpenAI for `eu.api.openai.com` lists the Responses API for dated model names (`gpt-5.4-nano-2026-03-17`) and does not list aliases such as `chat-latest`. Pick a dated model for such a connection.
- The topic judge answers on models that reason: its output limit is 1024 tokens instead of 8 (a reasoning model spent the 8 before writing a word), and a judge that ran out of tokens is logged as `truncated` instead of `unavailable`. The mode `block` still blocks when the judge gives no verdict. OpenAI refuses `max_output_tokens` below 16: the OpenAI adapter now raises any smaller limit to 16.
- An output schema is sent with `strict: true` only when every object of it, nested ones included, is closed (`additionalProperties: false`) and lists all its properties in `required`, the rules of OpenAI Structured Outputs. A schema that does not qualify is sent with `strict: false` and still checked by the layer, where a closed root with an optional property was refused by OpenAI.
- Scaleway models are listed under the identifiers of `api.scaleway.ai/v1` (`llama-3.3-70b-instruct`, `gpt-oss-120b`), without the vendor prefix, and take structured output as the Scaleway documentation says. Ollama models take structured output too. Both are taken from the provider documentation, not from a call.
- The price list no longer holds models the providers do not serve: 13 Mistral names absent from `GET /v1/models` (`codestral-mamba-latest`, `mistral-tiny`, the `devstral-*` aliases and others) and the OpenAI `daybreak-*-latest`, `gpt-5.5-cyber` and `gpt-4o(-mini)-search-preview` entries. A range or a usage already set on one of them keeps its row, its price and its settings.
- Finish reasons that mean a truncation are read as such: Anthropic `model_context_window_exceeded` and Mistral `model_length` give `AiFinishReason::MaxTokens`. A Mistral `error` finish reason is still a failure.
- OpenAI is asked not to store the responses of the Responses API (`store: false`, which `providerOptions` cannot change): OpenAI keeps them 30 days otherwise.
- The API key of an OVHcloud AI Endpoints connection is optional: the service answers an anonymous caller at 2 requests a minute per IP and per model.
- Known limit: Claude Haiku 5.5 costs five times more for a request whose prompt is over 100,000 tokens (input $0.50 and output $2.50 per million instead of $0.10 and $0.50), and the price list holds one price per model: the cost logged for such a request is five times too low.

- `maintenance:purge --dry-run` no longer deletes the export cache files; it counts them.
- The `delivery` loop failed with a `TypeError` ("Return value must be of type mixed, none returned") when it was given no `country` or no `state` argument, which is how a template lists the carriers of the address of the session: `Delivery::getCurrentCountry()` and `getCurrentState()` now return `null` and the loop reads the country and the state of the address.
- `ShippingFacade::listValidMethodsAsResourceApi()` called without a country for a guest cart threw a `TypeError`: the cart has no customer address behind its delivery address, and the list took no country from it. It now uses the country of the cart's address, then the default country, as `listValidMethods()` does.

- A class with a property typed with a union or an intersection can be read by the application serializer. `Thelia\Api\Bridge\Propel\Serializer\PlainIdentifierDenormalizer`, which the serializer asks about every class it reads, called `getName()` on any property type and failed on those, `int|string` included.
- An export that extends `AbstractExport` itself, rather than one of its `ArrayAbstractExport`, `PropelCollectionAbstractExport` or `JsonFileAbstractExport` children, reads its rows again: its data property could not be read before its first rewind.
- The purge of the export folder removes a link found there, never the file it points to.
- A module descriptor that is refused is named by its module (`The module.xml of <module> is not a valid file`), never by the folder the server unpacked it in, and the reason names what failed: a file that is not readable, one that is not well-formed XML (what libxml said, with the code and the line), a version no schema is written for, or the errors of the schema. A module that parsed the old text has to read the new one. `ModuleDescriptorValidator::getModuleVersion()` is null after a refusal, where it kept the version of the previous success.
- `Thelia\Tools\TerminalText::withoutControlCharacters()` replaces every format and private use character, the noncharacters of every plane and the unassigned ignorable code points too, and `onOneLine()` reads a run of blanks once, whatever the locale of the process and with or without the PCRE JIT, a blank of Unicode around a line break included.
- `Thelia\Core\File\XmlDescriptor` reads a descriptor and checks it against the schema of its version, closed: `ModuleDescriptorValidator` and `Thelia\Core\Template\Validator\TemplateDescriptorValidator` go through it. A version is compared as text (`validate($file, '3')` found no schema before, the keys of the table being read back as integers), a schema that cannot be read refuses the descriptor instead of passing it, a warning of PHP becomes a reason instead of escaping, and the error handler and the error mode of libxml are given back to the caller (the error buffer of libxml is emptied). `XmlDescriptor::read()` gives a descriptor as SimpleXML, read by PHP as bytes, not as a path, and without a warning, for the validators, the install reader and the template chain, which also reads `template.xml` with `LIBXML_NONET` now.
- The reason given for a refused descriptor is printed on one line, through `Thelia\Tools\TerminalText`: never a control character, a mark that reorders or hides text, or a byte that is not UTF-8, from a value of the descriptor or a path. A template descriptor that is not XML, cannot be read or matches no schema is refused with its reason instead of an empty one. The schemas are tried from the latest version down, and the errors told are those of the latest; an error names its libxml code and its line, no longer its level and column. When PHP is the one that could not read the descriptor or the schema, the reason names the file, not its folder.
- The descriptor and the schema are read by PHP and handed to libxml as bytes, not as a path: a path is a URI to libxml, which decoded it, so a module or a template in a folder whose name reads as a URI (`Mod%41ule`) was refused as not found. An empty descriptor, or one that declares a document type (an entity it declares is never resolved), is refused, with `it is empty` or `it declares a document type, which none may` as the reason.
- `SchemaLocator` reads the Propel schemas of the modules as bytes, not as a path: the schemas of a module in a folder whose name reads as a URI (`Mod%41ule`) were silently left out of the generated models. A schema it cannot read is still left out, but said so in the PHP error log (`[thelia] The Propel schema … could not be read (…): it is skipped, and its tables with it.`), with what libxml said; a `schema.xml` that is empty, or that declares a document type (its entity would be copied as it is into the combined Propel schema), is left out the same way. An external schema a module names is a file of the project (its `filename` is relative to the root): one named outside of it, through `..` or a link leading outside of it, is left out the same way, by the filename as the module wrote it.
- A document loaded through `XmlDescriptor::loadingErrors()` keeps its path as `documentURI`, plain, where libxml wrote it URI-encoded: the markers of the combined Propel schema (`Start of schema from '…'`, `<external-schema>`, `external-schema reference to '…' removed`) print that path, or the `filename` a schema carried, through `TerminalText`, with no two dashes in a row (a folder named `a--b` broke the combined schema before) and as a text node; the combined schema, and so the key of the Propel cache, changes once for a path that carries a space, an accent or a percent sign, and for an external schema named through a link or `..`, now keyed by its resolved path.
- An import run without a language, as `import --locale=` does for a locale the shop does not have, reads the default language. `AbstractImport::setLang()` accepted null and stored it in a property that cannot hold it, so the import failed with a `TypeError`.
- The stock import reads a stock written as text, which is how a CSV file gives every cell, and the price import a price written as a number, which is how a JSON or XML file gives it. Both passed the cell as it came to a typed setter, so a CSV stock import or a JSON price import failed on its first row with a `TypeError`. A cell that is not a number now refuses its row with the reason, and the import goes on.
- The exports that read their rows through a JSON file (customers, orders, order lines, newsletter, contents, product prices, SEO and translations) give it a name of their own and remove it as soon as it is open, or when writing it fails: it held the addresses and orders of the customers under a fixed name until the next export of the same kind, and two workers running the same export at once wrote into the same file. An export of a module extending `JsonFileAbstractExport` gets this through `getDataJsonCache()`; a JSON file an export names itself is never removed. Every export file, archive included, is readable by its owner and its group only, and the name an export gives itself is cut to letters, digits, `_` and `-` on disk, the name offered to the download staying the export's own (`Thelia\Domain\DataTransfer\Export\ExportStorage`, which also serves and deletes only files of that folder).
- `ZipArchiver::open()` and `create()` refuse a zip `ZipArchive` cannot open, with a `RuntimeException`, instead of ignoring its error code until an extraction finds nothing.
- An import checks the content of the uploaded file, not only its name: an archive must be an archive of its kind, anything else text (`ImportHandler::validateUpload()` takes the file as a second argument, and `ImportJobLauncher` passes it).

- The four checkout steps have a German title. They were seeded in English, Spanish, French and Italian only, so a German storefront drew its progress trail in the shop language ("Paiement" on a German page of a French shop). A fresh install seeds the German titles, and `3.3.0.sql` adds them to an installed shop without touching a title the merchant already wrote.
- The history of an order reads in the order things happened. The line of a status change was written after the e-mails the change sends, so the confirmation of a cheque payment came before the status that caused it; it is now written right after the core listener persists the status, at priority 127 of `ORDER_UPDATE_STATUS`. The listener moves from priority 64 to 127, so a module listening between the two that stops the propagation of `ORDER_UPDATE_STATUS` no longer keeps the line from being written. A module that sends its e-mail at priority 128, `VirtualProductDelivery` for one, still comes first, and has to run below 127.
- The same e-mail sent again after something else happened to the order, as `order_return_status_changed` on each step of a return, keeps its line in the history: a line is dropped as a duplicate only when it repeats the last line of the order. A status, a reference or a creation line repeated after the lines its own change wrote is still dropped. A free event type written by a module is compared with the last line of the order, and no longer with the last line of its own type; `OrderHistoryRecorder::recordAddressUpdated()` is not compared at all.
- Two corrections of the same order address leave two history lines, each with its author, where the second used to pass for a duplicate of the first. A form submitted again with nothing changed writes no line.
- A history line that the database refuses no longer takes the transaction of the caller with it. The line is now written by an INSERT of its own instead of `OrderHistory::save()`, whose rollback made the surrounding transaction impossible to commit, as in `OrderProcessor` when an administrator changes the status of an order through the API; the Propel model events of `order_history` (`propel.pre.save`, `pre.insert`, `post.insert`, `post.save`) are still dispatched around it, so a module listening to them is told of every line. A refusal (a foreign key on an order that is gone, a lock wait that ran out, a payload too big for the server) undoes that statement only, is logged, and the gesture of the caller commits. The label of the author is cut at the 255 characters of its column and an event type longer than 50 characters is refused before the database is asked. A deadlock stays the exception: InnoDB rolls back the whole transaction on the server whatever the client does next, and so does a module that rolls back the connection of the core from a listener; the failure is logged, with the fact that the transaction of the caller was lost when it was.
- A return opened through the API, on the front or on the admin side, now leaves its `return_opened` line on the history of the order. Only `ORDER_RETURN_CREATE` wrote it, and the two creation processors cannot dispatch that event without creating the return a second time, so the timeline showed the e-mail without the gesture. The line is written once the return is committed, before the e-mail, and not at all when the creation is refused.
- The history lines written during a request of the API name their author. The API firewalls are stateless: the administrator or the customer of a request is in the security token and in no session, and `OrderHistoryActorResolver` only read the session, so every line written under a JWT (the status change of `PATCH /api/admin/orders/{id}`, the transition of a return or of a shipment, the opening of a return) was attributed to the system. The resolver now reads the user of the security token first, in this order: administrator (token, then session), module named by the caller, customer (token, then session), system. The token wins over the session because the session cookie of a browser reaches `/api` too: an administrator signed in to the back office who calls the API with the JWT of another account is named after that account, and a token that names an admin or a customer ignores the session altogether. The token is filled by the stateless firewalls of the API only (`api`, `frontLogin`, `adminLogin`), so the shop and the back office, where it is empty, resolve as before. A request without a token, the console and the workers still resolve to the system. Lines already written stay as they were.

## Performance

- The return collections (`GET /api/front/account/order_returns` and the admin one) read the orders, the statuses and the reasons of a page, and their translated labels, in one statement each instead of one per return: `Thelia\Api\Resource\OrderReturn` declares `preload` on its `order`, `orderReturnStatus` and `orderReturnReason` relations.
- In production, `asset-map:compile` writes a compressed copy of each text asset of the Flexy and default-twig themes next to it: `.gz` always, `.br` and `.zst` when the `brotli` and `zstd` commands (or the PHP extensions of the same names) are installed on the machine that compiles. The web server then sends a file compressed once at deployment instead of compressing it on every request, at the highest compression level. The same command now builds the Flexy stylesheet minified, which was served unminified, and the back-office stylesheet compressed. Nothing changes in development, where the assets are still served from their sources. On Apache, the `public/.htaccess` of the shop now sends the `.br` or `.gz` copy when the browser accepts it and the original file exists (with `mod_rewrite` and `mod_headers`). nginx needs a few lines of configuration: the nginx page of the documentation gives them, and explains why a server without HTTP/2 slows down a theme that loads one JavaScript file per module. A project turns the compression off with `framework.asset_mapper.precompress.enabled: false` in its own configuration. From the Flexy and default-twig releases that follow this one.
- A proxy in front of the shop can keep the public pages of anonymous visitors. The front starts a session and sets `PHPSESSID` on every answer, which made every page personal in the eyes of a proxy. The shop setting `shared_cache_mode` decides what Thelia does about it, `disabled` by default so an upgrade changes nothing: `announce` adds `Surrogate-Control: max-age=<ttl>` and leaves `Cache-Control` and the cookies alone, for a proxy configured to strip the cookies itself, and only when the answer sets no cookie besides the session and the cleared cart cookie (a remember me, affiliation or currency cookie keeps the answer unannounced). The answer still carries the session cookie: a proxy that applies `Surrogate-Control` without removing it would serve the session of one visitor to the others, so use `announce` only with a proxy configured for it; `enabled` removes the cookies of the answer and sets `Cache-Control: public, s-maxage=<ttl>`. `shared_cache_ttl` is the lifetime in seconds, 300 by default, between 1 and 86400. Both settings arrive with `3.3.0.sql`.
- An answer is shared only when it is a 200 to a GET or HEAD request that carries no cookie, no `Authorization` header and is not an XHR, for the `index`, `category`, `product`, `content`, `folder` and `brand` views and the sitemap of the theme (routes `front_sitemap_index` and `front_sitemap_section`, tagged with the list keys of the catalogue so a change of a product, a category, a content or a folder purges it), outside `/admin`, `/api`, `/_components`, `/account`, `/checkout`, `/customer`, `/order`, `/password`, `/login`, `/register`, `/address` and the cart reminder routes (`SharedCachePolicy::SENSITIVE_PREFIXES`, the parameter `thelia.shared_cache.never_shared_prefixes`, which a project overrides to keep more addresses personal), with no price that depends on the visitor, and only if every resource the page read through `resources()` is on the list of user independent paths (`SharedCacheKeyCollector::READABLE_PREFIXES`, the parameter `thelia.shared_cache.readable_prefixes`). A page that read an account, a cart, or more than 200 distinct keys, stays personal. An answer that sets a cookie is never public: in `enabled` mode the cookies are removed first, and the answer is left untouched if one cannot be.
- When the mode is not `disabled`, a page of the catalogue announces what it read in the header its proxy reads, `xkey` (keys separated by a space) for `varnish`, `Surrogate-Key` (separated by `, `) for `souin` and `surrogate-key`, both while `SHARED_CACHE_PURGER` is empty: `thelia` (every tagged page), `product-42`, `category-7`, `brand-3`, `content-9`, `folder-2` for the objects read one by one, `products`, `categories`, `contents`... for the lists. A product change purges `product-42` and the lists that can show it, a category or a brand change purges the object, its list, `products` and `tfilters`, a content change the object and the lists of contents, a folder change the object, `folders` and the lists of contents. A change that names no object purges `thelia`, that is to say every page: a sale, a catalogue price rule, a feature, an attribute, a product association type, a tax or a tax rule, a currency, a template, a setting, a language, a hook, a module activation, meta data, an import (from the moment it begins, so one that stops half way purges too), a change of position of the contents, accessories, associations or combinations of a product, a country, a state or a delivery area, a module updated, moved or deleted, a hook deactivated, a feature or an attribute added to or removed from every template, and a cache clear. The save of the store configuration screen purges every page, the shop setting itself included (switching the mode to `disabled` empties the pages a proxy kept). A feature value, a clone, the hiding or the deletion of a combination purges the product it belongs to. An image, a document or a video saved, updated, moved, hidden or deleted purges the product, category, content, folder or brand it belongs to (the medium of a module, which belongs to none of them, purges every page). So do the writes the back office makes without a catalogue event, heard from the database layer: the move of a category in the tree purges that category, the reorder of the media of a product and the association of an image, a document or a video with a combination purge the product, the quick edit of the title of a medium purges the object it belongs to. A cleared list of filters of a category or a template purges the pages that read filters from the release of the `default-twig` theme that follows this one. A product, category, content, folder or brand written through the admin API purges like its back-office edit, any other catalogue model written through the API purges every page, and the data access cache pool is flushed with each purge, so a page rebuilt after the purge cannot read a stale answer.
- The purge is sent when the request ends, so the proxy is never asked before the database is written, and it is synchronous: a proxy that does not answer holds the end of the request for up to 5 seconds per proxy on a server that cannot close the connection first (mod_php, the development server). Nothing is sent until `SHARED_CACHE_PURGER` is `varnish` (xkey), `souin` or `surrogate-key`; `SHARED_CACHE_PURGE_URLS` lists the proxies, separated by commas (a login in an address, `http://login:password@proxy:6081`, is sent as basic authentication and never kept in the address, so no message or log line carries it; reserved characters of the login must be percent encoded, and an address that cannot be read is reported by its position in the list only), and `SHARED_CACHE_PURGE_SECRET` is sent in `X-Thelia-Purge-Secret` so the proxy can refuse a purge it did not expect. A proxy that does not answer, or a wrong setting, is logged and never breaks the action of the administrator; each proxy of the list is purged on its own, a proxy that is down does not keep the others from being purged, and no redirect is followed so the secret never leaves the host it was meant for. `symfony/http-client` is now a requirement of the core. A module replaces the proxy by defining `Thelia\Core\SharedCache\SharedCachePurgerInterface`.
- Limits to know before turning `enabled` on. The session is still started and written for each anonymous request, only its cookie is removed. The sales a page reads are the ones an anonymous visitor may see, and the countdown it prints is computed when the page is built: it can be late by up to `shared_cache_ttl`, and a sale that starts or ends is only noticed when the sale status is next updated. The stock sold by an order raises no catalogue event, nor does a page read through a loop or a Live component that is not in `resources()`: `shared_cache_ttl` is the only bound for these. A shared answer carries `Vary: X-Forwarded-Proto, X-Forwarded-Port, X-Forwarded-Host`, plus `X-Forwarded-Prefix` and `Forwarded` when the shop trusts proxies and those headers (`framework.trusted_headers`), since the absolute URLs of the page are built from them behind a trusted proxy: the proxy must honour that `Vary` and, better, drop the forwarded headers a visitor sent (a visitor choosing `X-Forwarded-Prefix` would otherwise choose the links of the page kept for everyone), and vary on the host when one installation serves several. It must also strip the cookies of the request itself for a visitor who already has some, since those requests are never shared. A module that sets its own cache headers on a response of the views above may see them replaced when the mode is `enabled`. A module or a theme that reads a resource through `resources()` which is not on the list of visitor independent ones keeps every page personal, on purpose. A module makes a view of its own shareable, or declares a resource of its own that every visitor reads the same, by implementing `Thelia\Core\SharedCache\SharedCacheContributorInterface` (autoconfigured), which names the keys a page reading that resource is tagged with; a page it renders without `resources()` is tagged with `SharedCacheKeyCollector::tag()`, and it purges its keys with `SharedCacheInvalidator::purge()`. TheliaCMS (its `cmspage` view, and so the home page it takes over) and HeaderHighlights (`/api/header-highlights`, read on every page of the demo) do so from their releases that follow this one: until then a page of a shop running either of them is not shared. A module that personalises a page without a cookie (by IP address or by a request header) is invisible to the policy: such a module must not be installed behind a shared cache, or must set `Cache-Control: no-store` on its answers (`private` is not enough: the session listener of Symfony sets it on every answer that touched the session, so it cannot be told apart, and this listener replaces it). The setting is on the store configuration screen of the `default-twig` theme from the release that follows this one.

## Behaviour changes

- `POST /api/front/account/order_returns` naming an order that does not exist answers 422 `This order cannot be used for a return.`, as for an order of another customer, where it answered 400. A client that told the two apart by the status has to read the body of the 422. `ReturnEligibilityChecker::ORDER_NOT_USABLE_MESSAGE` and `ORDER_PRODUCT_NOT_USABLE_MESSAGE` hold the two messages.
- `POST /api/front/account/order_returns` with a line whose `orderProduct` does not exist answers 422 `This product line does not belong to the order.` where it answered 400 (`Item not found for ...`).
- A return on an order that was cancelled, refunded or is not paid yet is refused with `This order has been cancelled and can no longer be returned.`, `This order has already been refunded and can no longer be returned.` or `This order has not been paid yet and cannot be returned.` where every one of them was refused with `The return window for this order has closed.`. A client that reads the message has to follow; the status is unchanged.
- A shop that sets `default_lang_without_translation` to strict mode (`0`) no longer sees, in the front loops and in `attr()`, the items and texts that have no translation in the requested language: the setting is now applied as stored (see the `default_lang_without_translation` entry under Fixed).
- A loop given a `lang` argument that names no language now throws an `InvalidArgumentException`, as `ModelCriteriaTools::getI18n()` does, instead of silently reading the language of the session. A template that passes a misspelled or removed language to a loop fails on its next render.
- An import is one transaction. A row its rules refuse (an unknown combination, a value that is not a number) is reported and the import goes on, as before; a row the database cannot save cancels the whole import, which says which row, instead of leaving the catalog half imported. The rows it has written stay locked until it ends: an order or a back-office edit touching one of them waits, then fails after `innodb_lock_wait_timeout`, so run a large stock or price import outside trading hours. The listeners of `IMPORT_BEGIN`, `IMPORT_FINISHED` and `IMPORT_SUCCESS` run inside that transaction: what they write is cancelled with the import, but what they send (a mail, a file, a job queued in the shop database, which is committed at once) is not, so a listener of `IMPORT_SUCCESS` that queues a job may see it run before the import is committed.
- An uploaded file is checked by its content as well as its name (a file that is not text, or not an archive of its kind, is refused), and an archive is refused when it holds more than 1000 entries (folders included), more than 512 MB once extracted, a link, or a name outside its folder (`Thelia\Domain\DataTransfer\ArchiveInspector`).
- The new `admin.configuration.background-jobs` resource (Configuration > System > Background jobs) is given to no existing profile: only super administrators see the screen until a profile is granted it.
- `maintenance:purge` also deletes the failed jobs older than 30 days, as `thelia:messenger:purge-failed` does.
- Launching an import from the back office takes the `UPDATE` right on `admin.import`; the `VIEW` right used to be enough, and now only shows the imports and their jobs. Review the profiles of the administrators who import.
- `Thelia\Domain\QuickOrder\Service\ReferenceResolver`, `ProductAssociationVisibilityExtension` and `ProductVideoVisibilityExtension` take `ProductVisibility` in place of `ReservedSaleVisibility`; `ReservedSaleVisibilityExtension` is renamed `ProductVisibilityExtension` and takes it too. `FilterService` and `ResourceCache` take it as an optional last argument. A module instantiating one of them itself has to follow.
- `ReservedSaleVisibility::applyTo()` and `visibleProductClause()` hand over to `ProductVisibility`, and the private drops are read by `ReservedSaleProductRule`. A subclass of `ReservedSaleVisibility` overriding `hiddenSaleIds()`, `entitledHidingSaleIds()`, `hasActiveReservedSale()` or `currentCustomer()` no longer changes which products are hidden; one overriding `applyTo()` or `visibleProductClause()` still reaches the loops, the product view, the combinations of a product and the theme sitemap, but no longer the front API extensions, the quick order, the listing facets or the data access cache. Either way, it declares a `ProductVisibilityRuleInterface` instead.
- An order whose delivery address was moved to another country, state, postal code or city after the cart copied it is refused with `delivery-address-moved` until the address is chosen again, even when its carrier would still serve the new place: the postage was quoted for the former one.
- A cart whose carrier the postal code rules of its zones refuse for its delivery address is refused by `CartGuard::checkValidDelivery()` with `InvalidDeliveryException` ("Delivery module does not deliver to this address") when the order is placed, also for a cart that chose its carrier before the rule was written.
- `GET /api/front/delivery_modules` for a guest whose cart has a delivery address lists the carriers of the country, the state and the postal code of that address (`DeliveryModuleProvider`), instead of the carriers of the shop's default country.
- `ShippingFacade::listValidMethods()`, `listValidMethodsAsResourceApi()` and `postalCodeWithoutCarrier()`, given no country and no address, judge the carriers on the country, the state and the postal code of the cart's copy of its delivery address, as `CartGuard::checkValidDelivery()` does. They read the country and the state of the customer address behind the copy, so a customer address edited since it was chosen (another country, from the account) listed the carriers of a place the order does not leave for. The customer address is still the one handed to the modules.
- An `addressId` passed to `ShippingFacade::listValidMethods()`, `listValidMethodsAsResourceApi()` or `estimateCartPostage()` (the front API passes the delivery address of the session) gives its postal code to the postal code rules only when it is an address of the cart's customer, a guest's own row included. Any other address is judged on the postal code of the cart's delivery address when that address is in the same country, as for a country given alone, so the carriers offered for it no longer tell whether its postal code is excluded.
- Removing a country from a delivery zone (`TheliaEvents::AREA_REMOVE_COUNTRY`) deletes the postal code rules the zone had for that country, once no row of the zone holds it any more (a country kept through another of its states keeps its rules). A rule written for a country applies to no one while the country is out of the zone, and would have applied again, unnoticed, the day the country came back; the rules written for every country of the zone stay.
- `DeliveryModuleResourceBuilder::build()` called with `$onlyValid` (the checkout and API lists of carriers) returns `null` for a carrier that does not serve the address before asking its price: `TheliaEvents::MODULE_DELIVERY_GET_POSTAGE` is no longer dispatched for such a carrier by `ShippingFacade::listValidMethodsAsResourceApi()`, and `listValidMethods()` judges each carrier once instead of twice. The lists are the same.
- `AreaDeliveryModuleQuery::findByCountryAndModule()`, `DeliveryModuleEligibilityChecker::isEligible()`, `DeliveryModuleResourceBuilder::build()` and `PostageEstimator::estimatePostageForCountry()` take an optional postal code as their last argument. A caller that does not pass one gets the former answer, except `estimatePostageForCountry()`, which uses the postal code of the cart's delivery address when that address is in the country estimated for.
- A combination saved with a new `ean_code` that is not a GTIN is refused, wherever it comes from: a 422 on `eanCode` from the admin API, a refused row with its reason from the stock import, an `InvalidGtinException` from a module that saves the model. A code is stored without the spaces and hyphens typed in it. An integration that wrote free text or a mistyped code in that field gets the refusal on its next write of the code; codes already stored stay as they are until they change.
- The name of a cached image rendition covers all its options, so each rendition already in the image cache is generated again once, on its first request after the update. The previous files stay on disk until `image-cache:clear` or `thelia:cache:clear` empties the cache.
- The `customer_account_created` and `customer_account_changed` messages no longer receive the customer's password. `Thelia\Action\Customer::create()` and `modify()` used to pass it in clear as the `password` parameter, so a template that printed it, such as `account_created_by_admin` and `account_changed_by_admin` of the default e-mail theme, mailed the password to the customer. Those templates test `password is defined` and keep rendering without it. A template or a module that reads `password` from these two messages gets nothing; the customer chooses a password through the lost password link.

## Breaking changes

- In the `default-twig` back-office theme, `BackOfficeDefaultTwigBundle\Controller\ExportImportController` is gone. Its routes, unchanged, are served by `ExportController` and `ImportController` (the forms and their launch), `DataTransferListController` (the lists and their order), and the new `ExportJobController` and `ImportJobController` (the page of a job, the download of an export); `Configuration\BackgroundJobsController` is new. All of them are `final readonly`. A project that extended `ExportImportController`, or decorated it as a service, moves to the controller of the route it changes.
- Three controllers of the theme take new constructor arguments. `Configuration\MailingSystemController` takes a `Psr\Log\LoggerInterface`, a `Thelia\Tools\TokenProvider`, a `CurrentAdministrator` and the `limiter.admin_test_mail` rate limiter last. `Configuration\MessagePreviewController` no longer takes the `ParserResolver` and takes a `TokenProvider`, a `CurrentAdministrator`, a `LoggerInterface` and the same rate limiter last. `PasswordResetController` takes the `limiter.admin_lost_password` rate limiter last. A project that extends or builds one of them passes the new arguments.
- `ImportHandler` takes a fourth constructor argument, `ArchiveInspector`, and `MailerFactory` a required `Symfony\Component\Mailer\Transport\TransportInterface` (the `mailer.transports` service) as its fourth: a module that builds or extends one of them passes it. `AbstractArchiver` implements the new `Thelia\Core\Archiver\ClosableArchiverInterface` (`close(): bool`, `discard(): void`): an archiver of a module that declares either method with another signature must align it.
- The core requires `doctrine/dbal ^4.2` (the queue in the shop database goes through it): a project or a module held on DBAL 3 must move to DBAL 4.
- The back-office theme now needs this core: its `composer.json` requires `thelia/core ^3.3`. Update both together.
- `ExportHandler::export()`, `ImportHandler::import()` and `ImportHandler::validateUpload()` take a new optional last argument (the progress callback, the uploaded file): a module that overrides them must declare it. `processExport()` and `processImport()` keep their signature. `ImportHandler::import()` extracts an archive through a private method now, so an override of `extractArchive()` is no longer called by it.
- The line an order history gets for a mail (`email_sent`) is written once the mail server has taken the mail, by `Thelia\Mailer\EventListener\OrderEmailHistoryListener` on `SentMessageEvent`, and no longer by `MailerFactory` right after handing it over. Without a queue this is the same request; with one, it is the worker, later, and the author of the line is `system`. `MailerFactory` names the order in two headers of the mail, `X-Thelia-Order-Id` and `X-Thelia-Message-Code`, which travel through the queue and are taken off right before the mail is handed to the mail server. It no longer takes an `OrderHistoryRecorder`: its fourth argument is now the required `Symfony\Component\Mailer\Transport\TransportInterface`, used by `sendNow()`, so a caller still passing the recorder gets a `TypeError`. With a queue, `sendEmailMessageOrFail()` and the methods built on it only throw when the mail could not be built or queued; a delivery failure is set aside in `failed` instead.

- The core configures Messenger for the whole application: its serializer, its bus, its `failure_transport` and the routing of its messages are prepended to the configuration of the project. An application or a module that already queued messages of its own (`App\Message\…`) gets a `LogicException` on dispatch until their classes are listed in `thelia.messenger.allowed_message_classes`, or live in the namespace of an active module and have a handler.

- `PostageEstimator::estimatePostageForCountry()` and `AreaDeliveryModuleQuery::findByCountryAndModule()` take a last argument `?string $zipCode = null`. A class that extends one of them and overrides the method has to declare the argument too, or PHP refuses the class ("Declaration of ... must be compatible with ...").
- The postal code rules change two Flexy components. `FlexyBundle\Components\Organisms\Delivery\Base::__construct()` takes `FlexyBundle\Service\DeliveryAddressCopy` last, and `FlexyBundle\Components\Organisms\Invoice\Base::__construct()` takes `DeliveryAddressCopy` then `Symfony\Component\Routing\Generator\UrlGeneratorInterface` last. A child theme that overrides one of these constructors declares the new arguments and passes them to `parent::__construct()`; one that does not override it needs nothing, the services are autowired. Both components now handle `CheckoutEvents::ADD_NEW_DELIVERY_ADDRESS` in the new `addressSaved()`, which still resets the address form: a child that overrode `resetAddressForm()` for that event overrides `addressSaved()` instead.
- `Thelia\Api\Service\API\ResourceService::__construct()` takes a `Thelia\Core\SharedCache\SharedCacheKeyCollector` as its last argument. A project that extends the service or builds it by hand must pass it.
- The delivery dates add a constructor argument to four services. `Thelia\Api\State\Processor\CheckoutSelectionProcessor::__construct()` takes `Thelia\Domain\Cart\CartFacade`, `Thelia\Domain\Cart\Service\CartGuard::__construct()` takes `Thelia\Domain\Shipping\DeliveryDate\Service\DeliveryDateGuard`, `Thelia\Domain\Order\OrderFacade::__construct()` takes `Thelia\Domain\Shipping\DeliveryDate\Service\DeliverySlotBooker`, and `Thelia\Domain\Shipping\Service\DeliveryModuleResourceBuilder::__construct()` takes `Thelia\Domain\Shipping\DeliveryDate\Service\DeliveryDateCalendar`, each after what it took and without a default. A module instantiating one of them itself has to pass it; a module reading it from the container has nothing to do.
- The shipping rules of a product add a constructor argument to three services, without a default. `Thelia\Api\State\Processor\CheckoutSelectionProcessor::__construct()` takes `Thelia\Domain\Cart\Service\CartGuard` last, `Thelia\Domain\Shipping\Service\DeliveryModuleEligibilityChecker::__construct()` takes `Thelia\Domain\Shipping\ProductRule\CartShippingRules` after the container, and `Thelia\Domain\Shipping\Service\DeliveryPostageQuerier::__construct()` takes `Thelia\Domain\Shipping\ProductRule\ProductShippingRuleQuoter` last. A module instantiating one of them itself has to pass it; a module reading it from the container has nothing to do.
- A shop updated to 3.3.0 gets the availability, customer rating and price facets visible on every category listing that already shows facets, the way a fresh install does. A merchant who does not want one hides it from the "Filters" section of the category or of the template.
- `Thelia\Domain\Checkout\Service\CheckoutValidationService::__construct()` takes `Thelia\Domain\Checkout\Service\CheckoutProgressionService` instead of the tagged step providers, so that placement checks the steps in the order the tunnel serves them. A module that decorates the service or builds it by hand must pass the progression service.
- `Thelia\Action\Module::__construct()` takes `CustomerPaymentMethodService` and `StoredPaymentMethodPayment` as third and fourth arguments, `Thelia\Action\Customer::__construct()` takes `CustomerPaymentMethodService` as a twelfth argument, `Thelia\Domain\Cart\Service\CartSelectionService::__construct()` takes `StoredPaymentMethodSelection` as a fourth argument, `Thelia\Domain\Customer\Service\CustomerAnonymizer::__construct()` takes `CustomerPaymentMethodService` as its new first argument, ahead of the personal data providers, and `Thelia\Domain\Checkout\Service\CheckoutPaymentService::__construct()` takes `StoredPaymentMethodPayment` as a ninth argument. A module instantiating them itself has to follow; a module reading them from the container has nothing to do.
- `CART_SET_PAYMENT_MODULE` also writes `cart.customer_payment_method_id` from the event, null unless the event names a method: a module raising it to change the payment module resets the stored method chosen.
- `DELETE /api/admin/customers/{id}` deletes the customer through `CUSTOMER_DELETEACCOUNT`, the action the back office runs: the payment providers are told to forget the customer's stored payment methods, and a customer who has orders is refused with a 409 where the endpoint used to fail with a 500. The `doDelete()` of the resource addons of `Customer` now runs once the customer is deleted, outside the action's transaction: an addon whose table points at `customer` should cascade on delete.
- `Thelia\Action\Module::__construct()` takes `Thelia\Domain\Payment\Service\OrderPaymentPartSettlement` as a fifth argument, `Thelia\Domain\Order\OrderFacade::__construct()` takes `Thelia\Domain\Payment\OrderPaymentComposer` as a twentieth argument and `Thelia\Domain\Checkout\Service\CheckoutPaymentService::__construct()` takes `OrderPaymentComposer` as a tenth argument and `Thelia\Domain\Payment\Service\OrderPaymentPartSettlement` as an eleventh, each after what it took and without a default. `OrderFingerprint::of()` and `matches()` take an optional `PaymentComposition` as a last argument. A module instantiating one of them itself has to pass the new service. The public methods `AbstractPaymentModule::getAmountToCharge()` and the static `BaseModule::resolveTaxationPlace()` are new: a module that declares a method of the same name and a different signature no longer compiles. A provider that confirms a payment must set the source module code on the `OrderEvent` (through `confirmPayment()` of `BasePaymentModuleController` or `setSourceModuleCode()`), otherwise its confirmation of a cancelled order whose card was given back is refused without a trace.
- `CustomerPersonalDataExporter::CORE_SECTION_NAMES` gains `payment_methods`. A module that counted or pinned the exported sections has to follow.
- The payment parts and the stored payment methods change two Flexy classes and one default-twig controller. `FlexyBundle\Components\Organisms\Payment\Base::__construct()` takes `FlexyBundle\Service\InstantPaymentParts` last, and `FlexyBundle\Controller\CheckoutController::payAction()` takes `InstantPaymentParts $paymentParts` as a seventh and last argument. In the `default-twig` back-office theme, `BackOfficeDefaultTwigBundle\Controller\Customer\CustomerController::__construct()` takes `BackOfficeDefaultTwigBundle\Service\Customer\CustomerPaymentMethodsProvider` last. A child theme that overrides one of them declares the new argument and passes it on; one that does not override it needs nothing, the services are autowired.
- The concurrency fix of returns adds a constructor argument, without a default, to four services. `OrderReturnFrontCreateProcessor`, `OrderReturnAdminCreateProcessor` and `OrderReturnLineAdminPatchProcessor` of `Thelia\Api\State\Processor` take `Thelia\Domain\OrderReturn\Service\OrderReturnWriteTransactionInterface` last, and `Thelia\Domain\OrderReturn\Service\ReturnEligibilityChecker`, which had no constructor, takes `OrderReturnWriteTransaction`. `Thelia\Action\OrderReturn::__construct()` takes `OrderReturnWriteTransactionInterface` last with a default, so a subclass written against the previous constructor keeps working. A module instantiating one of them itself has to pass it; a module reading it from the container has nothing to do. `ReturnEligibilityChecker::lockLine()` now locks the order of the line before the line, and `OrderReturnComposer::priceRequestedLines()` and `ReturnEligibilityChecker::assertPostageNotAlreadyReturned()` lock the order row too when a module calls them outside `OrderReturnWriteTransaction::run()`; inside it, they take no lock of their own.
- `Thelia\Api\State\Processor\OrderReturnFrontCreateProcessor::__construct()` and `OrderReturnAdminCreateProcessor::__construct()` take a `Thelia\Domain\OrderReturn\Service\OrderReturnStatusEmailDispatcher` in place of the event dispatcher they took to send the status e-mail. Both classes are `final`: a project that builds one by hand passes the service at the same position. Both also take `Thelia\Domain\OrderReturn\Service\OrderReturnHistoryRecorder` as a last argument, without a default, and `Thelia\Domain\OrderReturn\EventListener\RecordOrderReturnHistoryListener::__construct()` takes it last as well. A module reading them from the container has nothing to do.
- `Thelia\Domain\Order\Service\OrderHistoryActorResolver::__construct()` takes `Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface` as a second and last argument, without a default. A project that builds the resolver by hand passes it; the service is autowired.

## Upgrade notes

### Files of the exports and imports

The exports, their archives and the uploaded imports are created readable by their owner and their group only (mode 0640), in folders the shop makes writable by their group (mode 0770), so that a worker deletes what the web server stored and the purge removes what either left; a folder made before keeps its mode: when the web server and the workers run under two users of one group, check `var/data-transfer/import` and the export folder of the cache, and give them `chmod 0770` if they were made more open or more closed. The web server serves the exports a worker writes, and a worker reads the imports the web server stores: run them, with any crontab or deployment script that exports or runs `maintenance:purge`, under the same system user, or under users that share a group.

### Symfony Messenger recipe

The core now requires `symfony/messenger`. When Composer applies its Symfony recipe instead of the Thelia one, it writes `config/packages/messenger.yaml` and adds `MESSENGER_TRANSPORT_DSN=doctrine://default?auto_setup=0` to `.env`: every mail then waits for a worker that may not run. Delete that file after the update: the core configures Messenger itself. Unless a worker runs, also delete that line, so `async` stays synchronous. The Symfony recipe of `symfony/scheduler` writes `src/Schedule.php`: delete it too, the core declares its own `thelia` schedule. Going back from a queue to no queue leaves the jobs still waiting in `messenger_messages`: let a worker empty the queues first.

### Known limits of the background jobs

Two limits are accepted for this version.

- A failed job replayed from the back office and with `messenger:failed:retry` at the same moment may be sent twice: the command reads the job without holding it while it asks what to do. Replay a job from one place at a time.
- A mail is guarded against a second delivery only when it goes through `MailerFactory`, which gives it its identifier. A mail sent with the Symfony mailer directly carries none: if the queue hands its job out again, after a worker stopped between the mail server accepting it and the job being acknowledged, it is sent again. Send the mails of a module through `MailerFactory`.
- Signing in with "Remember me" ticked no longer ends in a 500 for a customer or an administrator created outside the application, an import or a migration, whose account has no remember-me serial: `Customer::getSerial()` and `Admin::getSerial()` generate and store one when it is missing.

### Queues outside the shop database

A Redis or AMQP queue is read by the workers as the shop's own: whoever can write to it can send mails through the mail server of the shop and replay the exports and imports it names. Keep such a server private, as `.env` says; the queue in the shop database adds nothing to what access to that database already gives.

# 3.2.5

Security and maintenance release of the 3.2 line. It stops a return request from taking over the return lines of another customer, and it keeps the history of an order in the order things happened. It ships `setup/update/sql/3.2.5.sql`, which changes no schema and records the new version. `thelia/setup` ships as 3.2.5 with this core; `thelia/config` does not change and stays at 3.2.0. The themes do not change.

## Security

- Opening a return, on the front API or from the administration, can no longer take over a return line that already exists, including one of another customer: such a request is refused with 422 and the line stays where it was.

## Fixed

- The history of an order reads in the order things happened. The line of a status change was written after the e-mails the change sends, so the confirmation of a cheque payment came before the status that caused it; it is now written right after the core listener persists the status, at priority 127 of `ORDER_UPDATE_STATUS`. The listener moves from priority 64 to 127, so a module listening between the two that stops the propagation of `ORDER_UPDATE_STATUS` no longer keeps the line from being written. A module that sends its e-mail at priority 128, `VirtualProductDelivery` for one, still comes first, and has to run below 127.
- The same e-mail sent again after something else happened to the order, as `order_return_status_changed` on each step of a return, keeps its line in the history: a line is dropped as a duplicate only when it repeats the last line of the order. A status, a reference or a creation line repeated after the lines its own change wrote is still dropped. A free event type written by a module is compared with the last line of the order, and no longer with the last line of its own type; `OrderHistoryRecorder::recordAddressUpdated()` is not compared at all.
- Two corrections of the same order address leave two history lines, each with its author, where the second used to pass for a duplicate of the first. A form submitted again with nothing changed writes no line.
- A history line that the database refuses no longer takes the transaction of the caller with it. The line is now written by an INSERT of its own instead of `OrderHistory::save()`, whose rollback made the surrounding transaction impossible to commit, as in `OrderProcessor` when an administrator changes the status of an order through the API; the Propel model events of `order_history` (`propel.pre.save`, `pre.insert`, `post.insert`, `post.save`) are still dispatched around it, so a module listening to them is told of every line. A refusal (a foreign key on an order that is gone, a lock wait that ran out, a payload too big for the server) undoes that statement only, is logged, and the gesture of the caller commits. The label of the author is cut at the 255 characters of its column and an event type longer than 50 characters is refused before the database is asked. A deadlock stays the exception: InnoDB rolls back the whole transaction on the server whatever the client does next, and so does a module that rolls back the connection of the core from a listener; the failure is logged, with the fact that the transaction of the caller was lost when it was.

## Breaking changes

- The history line of opening a return, pointing its reception or moving it to another status precedes the e-mail that gesture sends. `Thelia\Action\OrderReturn` no longer dispatches `ORDER_RETURN_SEND_STATUS_EMAIL` from the end of `create()`, `receive()` and `updateStatus()`: a listener at priority 32 of `ORDER_RETURN_CREATE`, `ORDER_RETURN_RECEIVE` and `ORDER_RETURN_UPDATE_STATUS` does it, so a listener of those events between 32 and 128 now runs before the e-mail, and if it throws or stops the propagation the e-mail is not sent. Calling `create()`, `receive()` or `updateStatus()` directly, without dispatching the event, no longer sends the e-mail either.

## Upgrade notes

Update the code and the database as `UPDATE.md` describes, from the root of the project, then warm the cache up:

```bash
composer update thelia/thelia-skeleton --with-all-dependencies
php local/setup/update.php
php Thelia cache:warmup --env=prod
```

# 3.2.4

Security release of the 3.2 line. It ships `setup/update/sql/3.2.4.sql`, which adds a configuration variable and records the new version, without any schema change. `thelia/setup` ships as 3.2.4 with this core; `thelia/config` does not change and stays at 3.2.0. The themes do not change.

## Security

- Coupon usage limits are now enforced on paid and pending orders. A coupon limited to a number of usages, overall or per customer, could be used more times than allowed. Taking a usage, and checking the usages left when an order is placed or recorded, now happen in a single guarded step, and the orders waiting for their payment hold the usages they were placed with.

## Upgrade notes

Update the code and the database as `UPDATE.md` describes, from the root of the project, then warm the cache up:

```bash
composer update thelia/thelia-skeleton --with-all-dependencies
php local/setup/update.php
php Thelia cache:warmup --env=prod
```

The update adds the `coupon_unpaid_order_hold_days` configuration variable (7 by default): the number of days an unpaid order holds the coupon usages it was placed with. Past that delay, or with 0, its usages are available to new orders again.

# 3.2.3

Security and maintenance release of the 3.2 line. It stops a customer from writing, through the front API, account fields the shop reserves to its administration, and it removes the published copies of a deleted image or document. It ships `setup/update/sql/3.2.3.sql`, which changes no schema and records the new version. `thelia/setup` ships as 3.2.3 with this core; `thelia/config` does not change and stays at 3.2.0. The themes do not change.

## Security

- [GHSA-q679-2j8v-rh79](https://github.com/thelia/thelia/security/advisories/GHSA-q679-2j8v-rh79) — the API wrote the fields a module adds to a native resource (its addons) straight from the request body, without the write groups of the operation. A signed-in customer updating their account with `PUT /api/front/account/customers/{id}` could set any addon field the shop reserves to its administration, such as the customer family of CustomerFamily, and with it the prices and payment conditions of another family. The same request replaced the whole customer, so the fields the customer cannot write came back empty, the e-mail among them, and the customer could no longer sign in. An addon field is now written only when it is in one of the write groups of the operation, and the front account update changes the customer in place: what the customer cannot write keeps its value.

## Fixed

- Deleting an image or a document, in the back office or with a DELETE on the API, removes what the shop published to serve it: the link or copy in the cache directory, the resized versions and the variants of the image filters. They used to stay served at the same address, and a deletion over the API also left the stored file on disk. A copy published in `copy` mode is removed only when it holds the content of the deleted file: a category image and a product image can both be stored as `logo-8.png`, and deleting one keeps the copy of the other.

## Upgrade notes

Update the code and the database as `UPDATE.md` describes, from the root of the project, then warm the cache up:

```bash
composer update thelia/thelia-skeleton --with-all-dependencies
php local/setup/update.php
php Thelia cache:warmup --env=prod
```

A module that adds fields to an API resource has them written only when they carry a `#[Groups]` attribute naming a write group of the operation, as the fields of the resource itself do. A field without such a group is no longer written by an operation that declares groups.

# 3.2.2

Maintenance release of the 3.2 line. It fixes coupons and automatic promotions, the refund of a return that carries the postage, and a reserved operation that showed to every visitor while it was not running. It ships `setup/update/sql/3.2.2.sql`, which changes no schema and records the new version. `thelia/setup` ships as 3.2.2 with this core; `thelia/config` does not change and stays at 3.2.0. The themes do not change.

## Fixed

- A return that carries the postage back refunds what the customer paid for it. The postage of an order is stored tax included, and the refund added its tax a second time: a 6.00 postage holding 1.00 of tax refunded 7.00.
- A coupon that offers the postage no longer fails when the shop checks whether the postage is free: when the postage of a cart or an order is set, in the postage estimate, and in the `is_delivery_free` attribute of the API. Since 3.0.0-beta1 a coupon kept its countries and delivery modules as arrays of plain values, and `CouponManager::isCouponRemovingPostage()` and `CouponFreeShippingEvaluator::isCouponRemovingPostage()` failed on them with an `Error`. `getFreeShippingForCountries()` and `getFreeShippingForModules()` of `CouponInterface` now return the `CouponCountry` and `CouponModule` rows their callers read.
- The coupons that remove an amount or a percentage on products, categories or attribute values, and the free product coupon, apply to every product, category or attribute value selected in the back-office. The back-office saved only the first entry of the list, and the ids it stored never matched a cart line because they were read back as strings, so such a coupon discounted nothing. A coupon of these types saved from the back-office kept only that first entry: open it, select the whole list again and save it.
- The coupon conditions on products, categories, customers, delivery countries and billing countries match the ids saved from the back-office. Since 3.0.0 they compared the integer ids of the cart, the customer and its addresses with the ids the back-office stores as strings, so the "in" operator never matched and "not in" always did, even for a listed product. The ids are now read as integers, which also fixes the conditions already saved: there is nothing to save again.
- The coupon conditions on the number of articles, the number of units and the cart total match with the "equal to" operator. Since 3.0.0 the comparison is strict, and the number the back-office saves is a string, so "equal to" never matched. The number is now read as an integer, or as a float for the total, which also fixes the conditions already saved.
- A coupon condition on the number of units in the cart no longer fails with a `TypeError` as soon as the cart holds a line. Since 3.0.0, `BaseFacade::getNbArticlesInCartIncludeQuantity()` declared an `int` and returned the sum of the line quantities, which are floats: adding a product to the cart failed while such a coupon was in use or such an automatic promotion was enabled. It returns the exact sum again, as in Thelia 2, so a product sold by weight counts for its decimal quantity, and `FacadeInterface` declares `int|float` (an implementation that declares `int` stays compatible).
- The delivery country condition of a coupon matches a cart by the country of its delivery address again. Since 3.0.0 it refused every cart, with or without a delivery address. `FacadeInterface::getDeliveryAddress()` now returns `null` when the cart has no delivery address yet, instead of failing with a `TypeError`.
- A free product coupon whose effects hold no offered product or offered category, as the API can store them, is read without the two "Undefined array key" warnings it raised on every cart evaluation since 2.0.3. It offers nothing, as before.
- `getExpirationDate()` of `CouponInterface` and `CouponAbstract` returns a `\DateTime`. Both declared a class that does not exist, so a call failed with a `TypeError`, and PHP refused to load a coupon type that implements the interface with a `\DateTime` return type.
- A reserved operation that is not running stays out of the operations a front-office visitor can list, the `sale` loop with `active` at `0` or `*` included. While no reserved operation was running, `ReservedSaleVisibility::applyToSales()` left every operation in, so an operation being prepared for named customers showed to anybody.

## Upgrade notes

Update the code and the database as `UPDATE.md` describes, from the root of the project, then warm the cache up:

```bash
composer update thelia/thelia-skeleton --with-all-dependencies
php local/setup/update.php
php Thelia cache:warmup --env=prod
```

A coupon that removes an amount or a percentage on products, categories or attribute values, and a free product coupon, kept only the first entry of its list when it was saved from the back-office: open each of them, select the whole list again and save it. The coupon conditions need nothing: the values already saved are read correctly from now on.

A module that calls `getFreeShippingForCountries()` or `getFreeShippingForModules()` on a coupon now gets `CouponCountry` and `CouponModule` rows instead of arrays of plain values. In `FacadeInterface`, `getDeliveryAddress()` may return `null` and `getNbArticlesInCartIncludeQuantity()` a float; an implementation that declares the former return types stays compatible.

# 3.2.1

Security and maintenance release of the 3.2 line, without any breaking change. It ships `setup/update/sql/3.2.1.sql`, which renames the tax types a shop migrated from Thelia 2 still stores under their Thelia 2 class, declares the back-office hooks the Twig templates call, and records the new version. `thelia/setup` ships as 3.2.1 with this core; `thelia/config` does not change and stays at 3.2.0. The core refuses a back-office theme `thelia/backoffice-default-twig-template` older than 1.2.2, which carries the same CSV export fix: update it to 1.2.2, and the front theme `thelia/flexy` to 1.2.1, at the same time.

## Security

- [GHSA-5524-qfxp-33v9](https://github.com/thelia/thelia/security/advisories/GHSA-5524-qfxp-33v9) — the upload policy checked the file name the client sent, while storage keeps only its letters, digits, dashes, underscores and dots. A document named `report.php ` (trailing space), `report.ph p` or `report.ph#p` passed both the extension blacklist and the server-executable floor, was stored as `report-1.php` and published under `public/cache/documents/`, where a web server that runs PHP in the document root executed it. The policy now checks the name the file is stored under as well as the name it was sent with, and storage itself refuses a server-executable name, so a caller that skips the policy cannot store one either. The SVG sanitizer also recognises an SVG by its stored name, and `MediaFacade::uploadImage()` and `MediaFacade::uploadDocument()` apply the upload policy, as the video upload already did. Files already stored under such a name stay in place after the update: see the upgrade notes.

- [GHSA-7wrm-pcw6-4g9m](https://github.com/thelia/thelia/security/advisories/GHSA-7wrm-pcw6-4g9m) — a document upload accepted HTML and the other types a browser opens as a page or runs as a script, and the shop published them under `public/cache/documents/`, so a script carried by a document ran on the shop origin for anyone opening its link. Documents with an HTML, XHTML, XML, XSL, JavaScript or compressed SVG extension are now refused, whatever `document_upload_forbidden_extensions` says; the list is `FileConfiguration::BROWSER_ACTIVE_DOCUMENT_EXTENSIONS`. The file endpoints of the API serve a document as a download, with `Content-Disposition: attachment` and `X-Content-Type-Options: nosniff`. On Apache, the document cache gets an `.htaccess`, written by `update.php` for the documents already published and before any document is published, that sends `nosniff` for every document and `attachment` for all but PDF, raster image and plain text files, which still open in the browser. It needs the `FileInfo` override that `public/.htaccess` already needs. nginx does not read it: the upgrade notes give the equivalent block. Documents uploaded before the update stay published until they are removed, as the upgrade notes describe.

- [GHSA-gcgv-f8rf-w2wc](https://github.com/thelia/thelia/security/advisories/GHSA-gcgv-f8rf-w2wc) — the CSV exports wrote customer and newsletter subscriber names, addresses and phone numbers exactly as typed, so a value starting with `=`, `+`, `-` or `@` reached the file as a formula that ran in the spreadsheet of the administrator who opened it. Any text cell of a CSV export, from the core or from a module, that starts with one of these characters, a tab or a carriage return now gets a leading `'` and stays text. A plain number such as `-5.00` or `+33612345678` is written unchanged. A cell holding `,` or `;` is also enclosed in quotes, so a spreadsheet that splits lines on the other separator cannot start a formula halfway through it. JSON, XML and YAML exports are unchanged. The back-office theme 1.2.2 writes the newsletter subscriber export the same way.

## Fixed

- A shop migrated from Thelia 2 with a fixed amount tax or a feature amount tax (eco-tax) prices the products under these taxes again. The migration only moved the percentage tax type to its Thelia 3 class, so the other two kept a class name no tax type answers to, and computing a price failed with "Recorded type ... does not exists". `3.2.1.sql` renames them on a shop already migrated, and `3.0.0-alpha1.sql` on a shop migrated from now on.
- A feature amount tax returns its amount as a number. `FeatureFixAmountTaxType` returned the text of the feature value, which strict types turned into a `TypeError`.
- The 105 back-office hooks the Twig templates call without declaring them, `customer.tab`, `customer.tab-content` and `customer-edit.actions` among them, are seeded on a fresh install and added by `3.2.1.sql` on an installed shop. A module subscribing to one of them was dropped when the container was built ("Hook customer.tab is unknown."), and its section never showed. A hook a module already created keeps its id and its titles.
- `setup/update.php` no longer dies when the cache of the previous release belongs to the web server user. It moves `var/cache/<env>` and `var/propel/<env>` aside before deleting what it can, prints the command that deletes the rest as its owner, and stops with code `8`, before touching the database, when it cannot even move them. See `UPDATE.md`.
- The pickup location provider reads its search parameters (radius, address, country, module ids) from the filters of the operation context before the request, so a caller that is not an HTTP request, such as `resources()` in a front theme, can pass them.
- The state field of the address form is translated.
- A `Thelia\Core\File\Exception\FileException` built from a message alone threw a `TypeError` instead of itself.
- The `/file` endpoints of the front and admin API serve the file to a client whose `Accept` header puts `text/html` first, as a browser opening the URL does. They answered 500.
- The customer export writes the first and last names under their own column labels; they were swapped.

## Upgrade notes

Update the code and the database as `UPDATE.md` describes, from the root of the project, then warm the cache up:

```bash
composer update thelia/thelia-skeleton --with-all-dependencies
php local/setup/update.php
php Thelia cache:warmup --env=prod
```

The update script writes the `.htaccess` of the document cache (`public/cache/documents/` by default), so on Apache the documents already published are served with the download headers from then on. If it cannot write the file, it prints a warning naming `Thelia\Core\File\DocumentCacheProtection`, which writes it. nginx does not read `.htaccess`: add this block to the server block of the shop. The `^~` prefix also keeps the PHP location away from the document cache.

```nginx
location ^~ /cache/documents/ {
    add_header X-Content-Type-Options "nosniff" always;
    add_header Content-Disposition "attachment" always;

    location ~* \.(?:pdf|jpe?g|png|gif|webp|avif|txt)$ {
        add_header X-Content-Type-Options "nosniff" always;
    }
}
```

### Files uploaded before the update

The update refuses such uploads from now on, but it leaves the files already stored where they are. Look for an image or a document stored under a name a web server runs (GHSA-5524-qfxp-33v9), and for a document a browser opens as a page or runs as a script (GHSA-7wrm-pcw6-4g9m). From the root of the project, with GNU find:

```bash
find local/media public/cache -regextype posix-extended \
  ! -type d ! -path public/cache/documents/.htaccess \
  \( -iregex '.*/[^/]*\.(ph(p[3-8st]?|t(ml?)?|ar)|s(html?|tm)|ht(access|passwd))(\.[^/]*)?' \
  -o -iregex '[^/]+/[^/]+/documents/.*\.(html?|x(ht(ml?)?|ml|slt?|spf|ul)|m(ht(ml)?|ml)|r(df|ss)|atom|kml|svgz|[cm]?js)' \) \
  -print
```

The first pattern finds a server-executable extension anywhere in a file name (`report-1.php`, `shell.php.jpg`), among images and documents; the second finds an HTML, XML, XSL, JavaScript or compressed SVG document. The command only lists files. It skips the `.htaccess` the update writes, and it lists the links of the cache whose target is already gone. If the shop keeps its media or its document cache elsewhere (`document_cache_dir_from_web_root`), change the paths.

For each file listed under `local/media/`, delete the image or the document from the back office, on the Images or Documents tab of its product, category, content, folder or brand, so its row goes too. Then run the command again with `-delete` in place of `-print` to remove the files left behind.

Deleting an image or a document over the admin API removes its row and leaves its files, and deleting it from the back office leaves its copy under `public/cache/`. A file deleted that way is still served at its URL: the command lists it as well, and `-delete` removes it.
# 3.2.0

Second minor of the 3.x line. 221 commits since 3.1.0. The version number follows the update script this release ships, `setup/update/sql/3.2.0.sql`, which carries the tables behind the catalog price rules and creates those of the second factor of the administrators, the product videos, the purchase lists, the gift wrappings and the order history, next to the VAT verification columns of the address, cart address and order address tables.

## Promotions and sales

- `TheliaEvents::SALE_PRODUCTS_QUERY` (`Thelia\Core\Event\Sale\SaleProductsQueryEvent`) is raised by `Thelia\Action\Sale::updateProductsSaleStatus()` with the query that selects the products of a sale, before it is read, so a module can exclude products with a SQL condition. The promo status is still reset on every product of the sale, so a product a listener excludes loses the status it had. Nothing changes without a listener.
- Catalog price rules: a named, dated rule with a priority prices a slice of the catalog (categories with or without their descendants, brands, templates, feature values, attribute values, named products, combined with AND) for everyone or for named customers, by a percentage, an amount per currency or a fixed price per currency. The price replaces the promo price in the loops, on the product page, in the cart, on the order and through the front API, without writing anything into `product_price`; it is stored as dated segments in a table of its own, so an opening or a closing takes effect at the second, and follows the catalog when a product, a category or a price changes. `catalog-price-rule:recompute` catches up whatever a change too large for its request left over. A flash sale converts into turned-off rules. See `docs/catalog-price-rules.md`.

## Catalog

- Product videos: a product carries videos next to its images, in one gallery order shared by both. A video plays from a platform the shop enables (`video_providers`: YouTube, Vimeo, Dailymotion), of which only the identifier is stored, or from a file the shop hosts (`video_upload_allowed_mime_types`). It has a visibility, translatable wording, an optional thumbnail taken from the images of its product, and can be bound to combinations. Exposed by the admin and front APIs as `product_videos` and `product_sale_elements_product_video`; the front endpoints serve only what the shop shows, reserved operations included.
- Every image the core manages (product, category, content, folder, brand) takes a translatable `alt` and a `decorative` flag. A decorative image is published with an empty alt; an image without alt text keeps falling back on its title.
- Cloning a product copies its videos, with their thumbnail, their combinations and their place in the gallery, and the alt text and decorative flag of its images. It also copies the wording of each language of the images and documents again: the update listener saved nothing without the model as it was before, so the translations of a clone were left out.
- A brand page offers filters. It takes the columns of the categories where the visible products of the brand are organized, one row per criterion (a feature, an attribute or another one); when two categories govern the same criterion, the visible row in the lowest position is kept. The values shown are those of the brand's products, with their quantities, so no filter leads to an empty list, and the brand facet is never offered on a brand page. `getFilters()` reads a `scope` parameter next to `tfilters` (`scope[brand]=3` on the page of brand 3), because `category=7&brand=3` means opposite things on a category page and on a brand page; a caller that sends no `scope` keeps the previous reading, where a single brand outside a category is a brand page. The `choice_filter` rows of all the categories are read in bulk, with one query per level of the category tree, so the number of queries no longer follows how the brand's products are spread.
- A product listing offers two flag facets, Promotion and Newness. A product matches as soon as one of its visible sale elements is on sale, or new, and the counts follow the other filters applied. Both are listed in the category and template filter screens of the back office, visible by default, where they can be hidden. `3.2.0.sql` inserts their `promo` and `new` rows into `choice_filter_other` when no row of that type exists, taking the next free id since the filters are matched by type, with their titles in cs_CZ, de_DE, en_US, es_ES, fr_FR, it_IT, nl_NL and ru_RU (`INSERT IGNORE`, so a title the merchant typed is kept). A fresh install seeds them as ids 4 and 5.
- A module adds a sort to the product listing by implementing `Thelia\Domain\Catalog\Product\ProductSortProviderInterface` (tag `thelia.catalog.product_sort`, autoconfigured): a value, a title, a position and the API parameters it sends. The theme lists them next to its own sorts, ordered by position.

## Media

- A shop chooses the image formats it serves. The `image_formats` setting lists the formats generated next to the source image, most efficient first (`Thelia\Domain\Media\Enum\ImageFormat`: `avif`, `webp`); the source format is not in the enum, since it is always produced and always the fallback. `image_quality_webp` and `image_quality_avif` set the quality per format, as one number does not give the same picture from one encoder to the next. `Thelia\Domain\Media\Service\ImageFormatCapabilities` answers what the configured driver can write (GD writes AVIF only from PHP 8.1 built with it, and a shared host may have neither Imagick nor AVIF), and `ImageFormatPolicy` is the single place a theme, the rendering module or the back office asks: it drops a format the server cannot write instead of letting an encoder fail in the middle of a catalog page. A fresh install gets `webp`; an updated shop gets an empty list and keeps the images it has, so nothing is regenerated on the first crawl. The core only holds the setting and the checks: the files are produced and served by TheliaLibrary, and nothing renders differently until it is updated.
- Each language of an image can show its own file. This covers the images of products, categories, contents, folders, brands and modules. `getFile()` returns the file of the current locale; a language without one gets the file of the default language when `default_lang_without_translation` replaces missing translations, and nothing otherwise, as translated texts do; the update script gives every active language the file the image had, so nothing changes on screen after the update. Replacing a file replaces it for the language being edited only, and the previous file leaves the disk when no other language still uses it; deleting an image removes the file of every language, and two languages uploading the same file name no longer overwrite each other. Cloning a product copies the file of each language that has its own. The `image` loop reads the file in its own locale. The six image models share this through `Thelia\Model\Tools\LocalizedFileTrait` and `Thelia\Core\File\LocalizedFileModelInterface` (`getOwnFile()`, `getStoredFiles()`, `isFileUsedByAnotherLocale()`), and reading the fallback never adds an empty translation to the model.
- The admin API follows the language. The `*ImageI18n` resources expose `file`, read only. `file` and `fileUrl` of an image resource follow `?locale=` (the default language otherwise), and `GET /api/admin/<type>_images/{id}/file` serves the file of `?locale=`. `POST /api/admin/<type>_images` takes a multipart `locale` field, the language the uploaded file is stored for (the default language when left out, 422 for a locale the shop does not have), and `POST /api/admin/<type>_images/{id}/file` (multipart `fileToUpload` and `locale`) sets or replaces the file of one language, with the UPDATE permission on the resource of the image. This breaks code that reads the `file` column: see Breaking changes.

## Checkout and payment

- The whole tunnel is reachable from the front API, for an authenticated account and without a session. Six operations sit under `/api/front/account/checkout/{cartId}`: the four choices a buyer makes (`delivery_address`, `invoice_address`, `delivery_module`, `payment_module`, each answering with the cart as the shop now prices it), then `validation`, which reports every remaining refusal at once with a stable code next to the sentence, and `place`, which writes the order. Nothing about money is taken from a body: the postage, the discount and the totals are computed by the shop, and the selection operations carry an identifier and nothing else. The placement goes down the very path a theme goes down, `ORDER_PAY`, so the stock, the consents, the emails and the payment module call are the same ones. A cart that already carries an order gets that order back with `alreadyPlaced: true` and is never charged twice. The payment is not raised again, so such an answer carries no payment action and the state of the order is read from `paid`, `orderStatusCode` and `GET /front/account/orders/{id}`. A cart that another request is placing is answered 409, as is a cart the shop can no longer serve, whose message names the product. A cart of another account is answered exactly as a cart that does not exist. The consents are answered in the body of `place`, as `{"consents": [{"code": "terms_and_conditions", "accepted": true}]}`: there is nowhere to leave an answer between two requests, since the shop keeps no record of what an abandoned cart agreed to, so the request that writes the order is the one that carries it. A mandatory consent left out or answered `false` refuses the placement with `consent-missing` and the code of the consent in `details`; a code the shop is not asking for is refused with `consent-unknown`; what is accepted is frozen onto the order exactly as a theme freezes it. `validation` takes no body and therefore keeps reporting `consent-missing` until the placement answers it: that report is the list of boxes to show the buyer. Guest checkout is not part of these operations.
- The invoice address frozen on an order carries its own state. It took the state of the delivery address, so any order billed and shipped to two different states was written with a wrong billing state, on the single order write the theme tunnel and the front API share.
- Each line of a cart answered by the API is taxed in the delivery country of that cart, as its totals already were. The lines were taxed in the shop default country whenever the request had no session, so a cart delivered to a country taxed differently answered lines that did not add up to its own total.
- An order carrying a currency or a language when `ORDER_PAY` is raised is frozen with them, and the session is only read for what the order leaves unsaid. Nothing changes for a theme, which states neither and still gets the session; a module that set a currency on the order and relied on the session overriding it now gets the one it set. The same listener also reads the cart the order names before the cart of the session, and works on a request that has no session at all.
- A cart is turned into an order once, and the database is what says so: the order transaction locks the cart and refuses a second order for it, whatever the number of application servers. The guard covers every path that writes an order, orders created manually through `ORDER_CREATE_MANUAL` included. A cancelled order does not count, so a buyer whose payment failed can order the same cart again. A shop running on more than one node should also point `LOCK_DSN` at a store its nodes share: the shipped default, `flock`, is a file on the local disk.
- A stock shortage while an order is being written is raised as `Thelia\Domain\Order\Exception\StockShortageException`, a class of its own rather than a plain `TheliaProcessException`, and it names the product. Code matching the wording of the message to tell a shortage apart from any other failure can match the class instead.
- Gift wrapping and a note for the recipient. The merchant defines wrappings in Configuration > Gift wrappings (a translated wording, a price, a tax rule, an activation switch and a position), and the buyer picks at most one of them at the payment step, with a note for whoever receives the parcel. A price of zero is a wrapping offered, which is why it is a column and not a configuration entry. The wrapping chosen is invoiced as a line of the order of type `service`, priced and taxed like a product, with its wording and its tax rule frozen: renaming, repricing or deleting the service afterwards leaves every order already placed saying what it said. The note is frozen on the order, bounded at `GiftWrapping::MAX_GIFT_MESSAGE_LENGTH` characters and refused whole rather than cut; it is printed on the delivery note and repeated in the confirmation e-mail, and never on the invoice. A wrapping turned off disappears from the checkout and is dropped from the carts still pointing at it. With no wrapping active the checkout is the one it was before the feature existed. The service is not goods: it takes no stock, it is not returnable, and it does not count towards free shipping.
- `3.2.0.sql` creates `gift_wrapping` and `gift_wrapping_i18n` and adds `cart.gift_wrapping_id` (set to null when the wrapping is deleted), `cart.gift_message`, `order.gift_message`, `order_version.gift_message` and `order_product.line_type`, `product` by default, so nothing is backfilled. The Gift wrappings page answers to the new `admin.configuration.gift-wrapping` resource, to grant to the back-office profiles that manage them. A module follows the wrappings through `TheliaEvents::GIFT_WRAPPING_CREATE`, `GIFT_WRAPPING_UPDATE`, `GIFT_WRAPPING_DELETE`, `GIFT_WRAPPING_UPDATE_POSITION` and `GIFT_WRAPPING_TOGGLE_ACTIVE`. The payment step, the configuration page, the order view, the confirmation e-mail and the delivery note need the matching releases of Flexy, default-twig and the e-mail and PDF templates.
- The cart stays with the shopper until the payment is confirmed. Placing an order no longer empties it: `Thelia\Action\Order::create()` stops raising `ORDER_CART_CLEAR`, and the cart is consumed when it is read again while the order that names it is paid, `equivalent_code` included. A declined card, a cancelled payment or a closed tab leaves the shopper with the cart they had, ready for another attempt, whether they come back themselves or only the provider notified the shop. `ORDER_CART_CLEAR` stays declared and listened to, so a module raising it itself still empties the cart and still retires the guest.
- A new payment attempt reuses the unpaid order of the cart instead of placing another one. `Thelia\Domain\Checkout\Service\CheckoutPaymentService` compares a fingerprint of the cart lines, both addresses, the delivery module and its postage, the payment module, the currency and the discounts: unchanged, and with a payment module that declares it supports retries, the same order is presented to the module again, with the same reference and no second confirmation e-mail. Changed, or with a module that does not declare the capability, the previous order is cancelled through the status flow and one new order is placed. A cart never carries more than one live unpaid order.
- `Thelia\Model\Order::setCancelled()` goes through `ORDER_UPDATE_STATUS` instead of writing the status on the row. Cancelling an order therefore gives its stock back and runs the status listeners, which it did not before, whatever raised it.
- `BaseModule::getCurrentOrderTotalAmount()` prices the cart the payment is about: the one `MODULE_PAYMENT_IS_VALID` carries while a module is asked whether it accepts it, and the one the order is built from while it is asked to pay, held by `Thelia\Domain\Module\Payment\PaymentCartContext`. That cart is taxed in the country of its delivery address, or of its customer's default address when it has none yet. The session cart is read only when no payment is under way, and outside any request (a console command, a worker) the method answers 0 instead of throwing. A payment module built on it therefore judges an order placed through the front API on the cart being ordered, without a line of its code changing.

## Taxation

- A shop liable for VAT invoices without VAT an order billed to a verified VAT number of another member state, once `vat_exemption_mode` is set to `verified_vat_number`. The setting arrives disabled, so an upgraded shop changes no price. Thelia does not call VIES itself: a module implements `Thelia\Domain\Legal\Service\VatNumberVerifierInterface` and reports its answer through `VAT_NUMBER_VERIFIED`. The shipped `NullVatNumberVerifier` answers "undetermined", so a shop without such a module exempts nobody. A verification stays valid for `vat_verification_lifetime_days`, 90 by default.
- The verification is recorded on the address (`vat_verified_at`, `vat_verified_name`), copied to the cart address and frozen on the order address, next to `vat_exempted` and `vat_exempted_amount`. Changing the number or the country of an address drops it, whatever writes the address: the forms, the admin and front API, a profile update. An answer is recorded only while the address still carries the number and the country that were checked, and it reaches the cart copies of that address, so a refusal that arrives after the invoice address was chosen taxes the cart again. An unanswered check changes nothing: a verification still valid keeps exempting until it expires, and none is granted while the service is down. An answer about an address that carries no number is not recorded. Editing an address refreshes the copies that open carts hold of it, so moving it to the shop country or dropping its company stops the exemption of a cart already billed to it. On an order address, only a new number drops it, and the company, registration number and VAT number of the invoice address of an exempt order can no longer be edited from the back office.
- An exempt cart pays no VAT on its lines or on its postage, and a percentage discount is taken on the untaxed amount. The cart keeps the postage the delivery module quoted, tax included, and the exemption is applied each time it is read, then frozen on the order together with `vat_exempted`: a verification recorded, revoked or expired after the quote, or the setting turned off, moves the postage with the lines on screen and on the order. The discount is priced again when the invoice address changes, and when the cart summary finds the exemption changed since the discount was priced (`Thelia\Action\Coupon::reconcileWithVatExemption()`, called by the Flexy summary). The VAT frozen in `vat_exempted_amount` is the VAT of the lines on the discounted base, the discount being spread in proportion to the line amounts, plus the postage VAT the delivery module quoted. The checkout summary of Flexy says why a VAT number typed on the invoice address does not exempt the order (not verified, verification expired), from `VatExemptionResolver::stateForCart()`. An exempt order keeps its amounts after the number is revoked or the setting turned off. The front API exposes the state read only, as `Address.vatVerifiedAt`, `Address.vatVerificationValid`, `Cart.isVatExempted` and `Order.vatExempted`. #3988
- A gift wrapping on an exempt order is exempt too: the cart reads it untaxed, the order line carries no tax line, and its VAT counts in `vat_exempted_amount`. A verification answer reprices the discount of the session cart (`Action\Coupon` listens to `VAT_NUMBER_VERIFIED`), and a shop country that no longer exists exempts nothing instead of failing the cart.
- Known limit: a discount priced taxed by the session checkout stays as it is when the same cart is finished through the front API with an exempting invoice address. The API has no way to apply a coupon, and the coupons a session consumed are not stored on the cart, so nothing on the cart tells the API which coupon produced `cart.discount`; `Action\Coupon::reconcileBeforeOrder()` leaves a discount it cannot explain where it is. A cart priced and finished through the same channel is not affected.

## Orders

- Every order keeps a dated history: its creation, each status change, the edits of its addresses, its delivery and its transaction reference, the numbering of its invoice, every e-mail sent to the customer, the notes of the merchant and the events of its returns, each with its author (an administrator, the customer, a module or the system). The back office shows it as a History card on the order sheet, a paginated timeline where an administrator writes notes, edits their own and can make one visible to the customer; Flexy lists the visible ones under "Messages from the shop" on the customer's order page. The history lives in `order_history`, which `3.2.0.sql` creates and fills with the past status changes read from `order_version`.
- `GET /api/admin/orders/{orderId}/history` serves the history to an administrator who can view `admin.order`, and `GET /api/front/account/orders/{id}` carries the notes the customer may read in `customerNotes`. A module writes an event type of its own with `Thelia\Domain\Order\Service\OrderHistoryRecorder::record()`, and `OrderEvent::setSourceModuleCode()` names the module that raised an order event, as `BasePaymentModuleController` does, so the history credits the payment module with the status change.
- `maintenance:purge` removes the history entries older than `purification_order_history_days` days; 0, the default, keeps everything. The personal data export carries the history of each order.

## Customers

- A B2B customer can order by reference. `POST /api/front/account/quick-order/resolve` takes lines of a reference and a quantity (the reference of a sale element, the reference of a product or an EAN, case ignored) and answers a control table that says which lines are resolved, ambiguous, unknown, unavailable or refused for their quantity; `POST /api/front/account/quick-order/{cartId}/add` puts the resolved ones in the cart. A request takes 500 lines at most, and a customer 30 calls a minute.
- Purchase lists: a customer creates, renames, duplicates and deletes lists, fills them from the cart, from an order or from the quick order table, and loads them back into that table. A customer holds 100 lists at most, a list 500 lines and a line 999 999 units. The lists are served under `/api/front/account/purchase-lists`, and a list of another customer answers 404. `3.2.0.sql` creates `customer_list` and `customer_list_item` and adds an index on `product_sale_elements.ean_code`.
- The personal data export carries a `customer_lists` section, and anonymizing a customer deletes their lists.

## Content

- Content slots. A theme asks for the links of a slot by its code instead of naming contents by their id. `Thelia\Core\Content\Slot\ContentSlotService::links($slot, $locale)` returns a list of `ContentSlotLink` (label, URL or none for a heading, source, source id, children, new window), and `first()` the first of them. The caller always passes the locale, so a slot reads the same from a console command. A module fills a slot, or takes one over, by implementing `ContentSlotResolverInterface` (tag `thelia.content_slot_resolver`, autoconfigured, priority set with `#[AsTaggedItem]`). Resolvers are asked from the highest priority down and the first one that does not answer null owns the slot, an empty list included; a slot nobody owns is empty, never an error. The core resolver sits at priority -100. It answers `header_links` from the new `header_menu_items` setting, an ordered list written `folder:<id>,content:<id>`, `footer_links` from the visible contents of the `information_folder_id` folder in their position in it, and `consent.<code>` from the content the consent links to. A reference to a missing or hidden folder or content is left out. A fresh install starts with an empty header and the demo names its Blog folder and its About us page. The update script gives an updated shop `folder:2,content:1`, keeping those of the two that exist, which is the header the theme showed until now.
- The terms and conditions have a single source, the content of the `terms_and_conditions` consent. The update script copies `terms_conditions_content_id` onto that consent when it names no content and the setting names one that exists. The setting is deprecated: the demo import still writes it for the 1.1 themes that read it, and it will be removed in the next major version.
- `Thelia\Core\Template\BackOffice\BackOfficeNavigation::isSectionVisible($section)` tells a back-office theme whether to show a navigation section. A module hides one, `folder` for instance, by implementing `NavigationSectionVoterInterface` (tag `thelia.backoffice_navigation_voter`, autoconfigured). The routes of the section and their permissions do not change.

## Themes

- A front template that declares a `<parent>` in its `template.xml` now inherits from it everywhere. Only the Twig loader and the translator followed that chain until now, so a child template lost the routes, assets, icons and components of its parent and a theme derived from Flexy had to copy the whole theme. `TemplateService::getTemplatesAbsolutePathWithParents()` returns the directories of a template followed by those it inherits from, nearest parent first; the existing methods keep answering one directory per template type. The chain is read from `template.xml` on disk, since it is needed while the container is compiled, before Propel is available.
- A route declared by the active template overrides the route of the same name that it inherits, as `TemplateAttributeLoader` loads the chain from the farthest parent to the active template. A `template.xml` that names no author is accepted, as its XSD allows; it answered 500 on every page. The new `thelia_front_template_components_dir` parameter points at the first components directory of the chain, so the anonymous Twig components of a parent resolve for a child template, and `config/packages/twig_component.yaml` of the recipe reads it. Its value is the same on a standard install, so there is nothing to migrate. A child template reduced to its descriptor, a stylesheet and a logo renders the home page, the catalog, the product, the cart, the login, the contact, the search and the sitemap, with its own stylesheet winning over the parent's.
- The writing direction follows the language. A page in Arabic, Hebrew, Persian, Urdu or another language written right to left is served with `<html dir="rtl">`, on the front and in the back office, with nothing to set: `Thelia\Domain\Localization\Service\LocaleDirection` reads the direction from the language code, and the `lang` table does not change. A template calls `lang_direction()`, a Twig function of TwigEngine 1.1, or reads the `lang_direction` variable the template parser assigns; both answer `ltr` or `rtl`. In PHP, `LocalizationFacade::getCurrentLangDirection()` answers for the current language, and for the default language of the shop outside a session.
- Flexy and default-twig lay out with logical CSS properties and require `thelia/twig-engine-module` ^1.1. In a back-office table, `column_text(..., leftToRight: true)` keeps a figure such as an amount left to right in a right-to-left page. A custom theme that writes `dir` itself or spaces its blocks with physical `left` and `right` properties has to move to logical properties to render a right-to-left language correctly; `docs/rtl-support.md` describes what to change.

## Search

- `Thelia\Core\Event\Product\ProductSearchedEvent` carries a product search a shopper submitted on the front, with its locale and the number of products found, so a module can keep a search log whatever runs the search. It is dispatched under its class name, so a module subscribes to `ProductSearchedEvent::class` and keeps working on an older core. Flexy raises it once per submitted search, on the first page of results; TntSearch 4.1 logs it, which brings the searches of the shop to the "Searches without result" report.

## Exports and imports

- A conversion funnel export, `thelia.export.conversion_funnel` in a new Reports category, writes one row per day with the carts created, the carts holding a line, those with a delivery module, those with a payment module, the orders placed and the orders paid. The period rate of paid orders to carts holding a line is read on the back-office report, not per day. Days without activity are kept with zero counts. The period starts on the cart purge horizon at the earliest, as on the back-office report, so orders are never set against carts the purge already deleted; without a period it runs from that horizon up to today.
- `maintenance:purge` reads the cart retention settings, `purification_cart_no_order_days` and `purification_cart_anonymous_days`, through `Thelia\Domain\Cart\Service\CartPurgeHorizon`, which the conversion report and its export read too. A negative value is read as 0: the purge deletes every cart without order, as it did with the negative value, and the reports start at the current time instead of failing.

## Installation and updates

- `php bin/console thelia:database:convert-utf8mb4` converts a database upgraded from Thelia 2 to `utf8mb4`. Such a shop keeps its tables in `utf8` (`utf8mb3`) while Thelia 3 connects in `utf8mb4`, so it refuses an emoji with error 1366 where a fresh install stores it. The rebuild locks each table for writes for a time that grows with its size, so it is a command to run once, in a maintenance window and after a backup, not an update script; `UPDATE.md` says when. It is a dry run by default and lists the tables and columns that are not in `utf8mb4` with their approximate size; `--force` converts table by table with `CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci`, the collation of `setup/thelia.sql`, then switches the default of the database, and `--table`, repeatable, limits the run to the named tables.
- During the conversion, a table still in `COMPACT` or `REDUNDANT` moves to `DYNAMIC` in the same statement, as a fresh install creates it, so a unique key on a `VARCHAR(255)` does not fail on the 767-byte limit; an index that would still be too long is reported before anything runs. `TEXT` columns keep their type instead of widening to `MEDIUMTEXT`. A text column used by a foreign key stops the run before any change, as MariaDB and MySQL refuse to change its character set. A table in another character set (`latin1`) is reported and left alone, because its bytes may be UTF-8 written through a `latin1` connection, and a column whose collation is not `general_ci` is flagged, as it ends up in `utf8mb4_general_ci`. The run stops at the first table that fails and prints the database error; running it again picks up the tables left, and a run with nothing left changes nothing.
- `setup/update.php` runs unattended with `-n` (`--no-interaction`, `--yes`): every question is answered yes, the backup and the restore included. It exits 0 when the database is already on the latest version, so a deployment can call it on every release. When the database is on another version than the code, it removes `var/cache/<env>` and `var/propel/<env>` before booting, so the update no longer starts on the caches of the previous release.

## Fixes

- An image rendition requested without a background colour gets a cache file of its own. `ImageEvent::getOptionsHash()` answered an empty hash as soon as the width, the height, the resize mode or the background colour was missing, so all such renditions of a source image shared the file generated first.
- An export that declares no column alias keeps the columns of its data. `AbstractExport::applyOrderAndAliases()` and `JsonFileAbstractExport::applyOrderAndAliases()` only handed the data back untouched for a `null` `$orderAndAliases`, while the property is `[]` by default, so such an export wrote one empty line per record. An empty list is now read as no alias at all; an export that declares aliases is unchanged.
- The `tfilters` selection of a collection reaches its query once. `TheliaFilter::filterProperty()` ignores the property it is called for and `AbstractFilter::apply()` calls it for every entry of the request, so each parameter (`visible`, `itemsPerPage`, `page`, `category_depth`, ...) applied every condition of the selection once more to the same query: seven to eight copies of the category and attribute conditions on a product listing, and a query that slowed down with every parameter added. The selection is now applied the first time `TheliaFilter` sees a query and not again to that query, whether it is read from the context or from the request.
- `module:schema:apply` no longer empties the tables of an installed module. The `TheliaMain.sql` of a module drops each table before creating it again, so replaying it on a shop in service lost the data of the module. The command now refuses a module when a table its `TheliaMain.sql` drops holds rows, names those tables with their row count and exits with a failure; with `--all`, the other modules are still applied. `--force` replays the script anyway. Tables that are empty or absent, and the `update/*.sql` scripts, are applied as before; the install and `bin/test-prepare` do not go through the command.
- A PUT on `product_sale_elements` that leaves out writable properties is refused with a 422 naming the missing fields, instead of a 500 on `Column 'product_id' cannot be null`. The guard that keeps a null away from a required column did not follow a relation setter to its foreign key (`setProduct()` fills `product_id`), and read `product_sale_elements.position` and `visible` as nullable in the schema where the installer creates them `NOT NULL`; the schema now agrees with the table, which changes nothing for an installed shop. `product`, `ref` and `quantity` are required for a direct write (a stock of zero is accepted), and without that the request would have answered 200 and wiped `isDefault`, `promo` and `eanCode`. Creating a product with nested sale elements is unchanged.
- A customer written through the admin or front API needs a first name and a last name. A payload without them, an ERP sending `firstName` where the resource reads `firstname` for instance, ended in a 500 carrying the failed INSERT; it now answers 422 naming the field and writes no row.
- A product update whose nested sale elements carry no `id` keeps the row holding the same `ref` instead of replacing it. An ERP that holds its own references and never Thelia's ids deleted the sale element on every synchronisation, with its attribute combination and its customer family price, and still got a 200. The match is made only under a persisted parent, for a non-empty `ref`, on a table with a `Ref` column and a single foreign key to the parent, and only when exactly one row matches (`product_sale_elements.ref` is not unique): otherwise a row is created as before. A nested element still replaces the sub-collections the payload leaves out, such as `productPrices` or `attributeCombinations`, which is the contract of a transmitted array.
- Selecting attribute filters no longer lists a product once per matching variant. A product declined in five checked colours filled five tiles of the listing; `AttributeAvFilter` now asks for a matching sale element in an `EXISTS` and the product comes back once.
- A shop upgraded from Thelia 2.6 no longer answers 500 on `GET /api/front/tfilters/products?tfilters[category]=<id>` for a category that has filters. `choice_filter.type` was added without a default and filled nothing, so every carried-over row kept NULL and reached `Filter::setFieldType(string)`. A NULL or empty type is now shown as `checkbox`, as for a filter with no row, and `3.2.0.sql` sets it in the table.
- A shop upgraded from Thelia 2.6 can create an administrator and change a password again. `admin.password_renew_token` stayed `NOT NULL` without a default, so `admin:create` failed with SQLSTATE 1364, `admin:updatePassword` with 1048, and the back office answered 500 for both; `3.2.0.sql` gives the column its fresh install definition.
- An upgraded shop gets the fresh install definition of other legacy columns, so a write that a fresh install accepts is no longer refused with error 1364: `folder.parent` (`DEFAULT 0`, a folder created at the root), `coupon.expiration_date`, `currency.format`, `state.isocode`, `order_status.color` and `position` (nullable), and the same on `folder_version` and `coupon_version`. `order.invoice_date` and `order_version.invoice_date` become `DATETIME` where they were `DATE`, which cut the invoice time to 00:00:00 on every write. The statements can be replayed.
- The backup `setup/update.php` offers before an update is streamed to the file instead of being built in memory. On a 2.8 GB database the PHP process reached 7.6 GB before writing anything and was killed, and with a finite `memory_limit` the backup was refused as too big for an automatic backup. `Database::backupDb()` now reads the rows unbuffered (the setting is restored afterwards) and writes each table as `INSERT` statements of 1 MiB at most, a larger row getting its own; a backup that fails part way removes its partial file, and a short write (disk full) raises instead of leaving a truncated dump. The file layout is unchanged, so `restoreDb()` reads old and new dumps. `Update::checkBackupIsPossible()` is deprecated and always answers true. Known limit: `FLOAT` columns are dumped rounded to six significant digits, so a `currency.rate` of 17.13039970... comes back as 17.1304, as before.
- A violation in a nested resource is named with its path again. `ApiResourcePropelTransformerService` caught `ApiPlatform\Symfony\Validator\Exception\ValidationException`, a class that does not exist in API Platform 4.3, so an error on the second address of a customer came back as `label` and not as `addresses[1].label`. It now catches `ApiPlatform\Validator\Exception\ValidationException`.
- Activating a module whose `postActivation()` writes to a new i18n table no longer fails with `Cannot fetch TableMap for undefined table` and rolls the activation back. The Propel rebuild a module activation forces regenerates an init file that the kernel had already loaded with `require_once` earlier in the same request, so the second load did nothing and the in-memory `DatabaseMap` never learned the new tables; the generated loader is now run again after a forced rebuild.
- Writing a rewritten URL outside an HTTP request no longer crashes with `URL instance is not initialized.`. A module's `postActivation()` creating pages, an import command or `module:activate TheliaCMS` rolled the write back, because `RewritingUrl::postSave()`, `postDelete()` and `UrlRewritingTrait` cleared the cache of an instance that only `TheliaHttpKernel` creates. They call the new `URL::clearInstanceRewritingUrlCache()`, which does nothing when there is no instance, hence nothing to clear. `UrlRewritingTrait::getUrl()` and `generateRewrittenUrl()` still need an instance to build a URL.
- A rewriting row that is a pure alias, with no view, view id or locale and a `redirected` target (a legacy URL carried over with no page behind it), answers its 301 instead of a 500 on `URL::retrieve(): Argument #1 ($view) must be of type string, null given`. The manual redirect is now checked before the two locale checks of `matchRequest()`, and falls back on the target URL the resolver already joined.
- An anonymous newsletter subscription, with an e-mail and no name, subscribes instead of crashing on `NewsletterEvent::$firstname must not be accessed before initialization`. `firstname` and `lastname` default to an empty string, which is what is stored.
- `MessageQuery::getFromName()` throws its intended exception for an unknown message name. It compared `findOne()` to `false` where the method returns `null`, so the lookup ended in a `TypeError` on the return type.
- A route condition that calls `service()` no longer answers 500. The routing context had no `_functions` parameter; `request.context` now gets the expression language provider, as FrameworkBundle wires `router.request_context`, and the chain router hands that context to every router it holds.
- `module:post-activate-all` reports a failed post-activation. It caught every error, printed it as a comment and exited 0, so an install reported success with a half-installed module. It now goes on with the other modules, prints each failure as an error and exits 1; `bin/install` and `thelia:install` already checked that code, and `bin/test-prepare` now stops on it too.
- A module update that drops a column, an index or a foreign key that is already gone is ignored. A fresh install applies the `TheliaMain.sql` of a module and then replays its `update/*.sql`, so such an update met error 1091: `DatabaseSetup` printed it as a warning (four for the Page module on every install) and `module:schema:apply` stopped on it. 1091 joins the codes both already tolerate (1050, 1060, 1061, 1068, 1826, 1005/121), which all mean "already there" in the same replay; like them, a typo in the name to drop goes through silently.
- `bin/install` and `bin/test-prepare` clear the application cache pools when they recreate the database. `var/pools/<env>`, or the backend that `THELIA_CACHE_DSN` names, stayed in place, so after a reinstall a module could serve what it had cached from the previous database (the footer menu of the CMS kept entries the new database did not hold). Both run `cache:pool:clear --all` first, which reaches a remote cache backend too.
- `Thelia\Domain\Pricing\CatalogPriceResolverInterface` has its alias declared, to `Rule\CatalogPriceRuleResolver`, in `Config/Resources/services/core/pricing.php`. It came from the rule of the service loader for an interface with a single implementation, which does not hold for a decorator: the loader registers those aliases once at the end of the file it loads, where the core scan and the `configureServices()` of every module run, so a module class implementing the interface made it doubly implemented, no alias was registered and the container failed to compile on `EffectivePriceResolver`. `docs/catalog-price-rules.md` says where the alias lives and how a module decorates the contract; a module whose prices depend on the visitor or on the cart also decorates `PricingActivityChecker`, otherwise the core never asks.
- A checkout step declared by a module lands after the steps already at its position and before the payment, which moves down to make room, so no two steps share a position. Steps that still share one, including the rows a 3.1 shop left on the delivery's place, are served cart first, then delivery, then module steps, then payment and confirmation: a module step is never served before the delivery.
- A delivery module that cannot quote the cart (not available for the address, unknown module, virtual cart) is taken off the cart with its postage instead of staying on it silently, so the checkout no longer lets the buyer pay with a carrier that never quoted. A posted module id that is not a carrier serving the address leaves the cart without one.

## Administrators

- An administrator can protect their account with a time-based one-time code (RFC 6238, any authenticator app), with ten single-use backup codes for a lost phone. A protected account is not signed in by its password alone: `admin.checklogin` keeps the account out of the security context, gives the session a new id and sends it to `admin.two-factor.verify`, and only a valid code, or an unused backup code, completes the sign-in. `admin.two-factor.cancel` gives the password form back. A pending sign-in expires after five minutes and ends after five wrong codes; ten wrong codes on an account within ten minutes, with no right code between them, refuse every code for that account; each attempt is counted before its code is checked, so requests sent together cannot all slip under the limit, whatever the door and however many times the password was typed again. This account counter comes on top of the address counter the code form inherits from `BruteforceForm`, like the login form but with its own count, active in production only and while `form_firewall_active` is on: the address counter slows down one machine, the account counter stops a guess spread over many addresses, which no address counter ever sees. A code is accepted once, even by requests arriving together: the step and the backup code are claimed by a conditional update. The secret lives in `admin_two_factor`, the backup codes as password hashes in `admin_two_factor_backup_code`, both deleted with the account; the secret shown while the second factor is being enabled stays in the session that asked for it until a first code proves it. Every activation, deactivation, reset, backup code use and failed code is written to the admin log, never with the code.
- The admin API applies the same rule: `POST /api/admin/login` for a protected account needs a `code` field next to the username and the password, and answers exactly as a wrong password does without it. A refresh token remembers the second factor the account had when it was issued, and is refused once that second factor is enabled, removed or replaced.
- The remember-me cookie of a protected account no longer opens the back office on its own: it skips the password and asks for the code, on back-office pages only, and five wrong codes retire it. Enabling, disabling or resetting the second factor retires the remember-me token of the account, so a cookie issued before the change opens nothing afterwards.
- The `admin_two_factor_required` setting, off on a fresh install and after an update, and hidden from the configuration variables, makes the second factor mandatory: a signed-in administrator without one is sent to `admin.two-factor.setup` and reaches nothing but that page and the logout until it is done, back-office controllers of modules outside `/admin` included. The obligation is checked again on every back-office request, so an administrator who disables their second factor, or whose second factor a peer resets, is sent back to the activation on their next page rather than at their next sign-in. The admin API gives such an account neither a token, nor a refresh, nor an answer with a token issued before.
- `bin/console admin:two-factor:reset <login>` removes the second factor of an administrator who lost both their phone and their backup codes. The back-office template renders the pages `two-factor-verify`, `two-factor-setup` and `two-factor-backup-codes`, and `AdminTwoFactorManager` is what a template or a module calls to disable, reset or regenerate. Only the `default-twig` back-office template ships those pages: a shop still on the Smarty `default` template must not turn the setting on, and an administrator who enabled a second factor cannot sign in there until `admin:two-factor:reset` removes it.
- Known limit: the shared secret is stored in the database unencrypted, so a leaked database gives it away; encrypting it waits for a vault of the shop secrets.
- The admin log no longer keeps the `Cookie` and `Authorization` headers of a request, which carried the session, remember-me and API credentials of whoever made it, and a failed back-office sign-in or password creation no longer keeps the request body, which held the password that was typed.
- A remember-me cookie that does not decode, for an administrator or a customer, is ignored instead of failing every page of the shop for the browser that carries it.
## Modules

- A module declares in its `module.xml` whether it is active right after the shop is installed, through the optional `<enabled-by-default>0|1</enabled-by-default>` element of the 2.2 descriptor format. A module that says nothing, or says 1, is registered active as before; a module that says 0 is registered inactive, stays listed in the back-office and waits for the merchant to activate it. No module of the distribution declares 0 yet, so a fresh install still activates all of them. The install reads the element without the kernel (`bin/install`, `bin/test-prepare`, `thelia:install`) and stops with a readable error on a value that is neither 0 nor 1, or on a descriptor that declares the element and that the module schema refuses (the element out of its last place, or a descriptor still in the 2.1 format, which does not know it). The installers check every descriptor before they create the database, so a refused one stops them before the database, the schema and the environment file exist; `thelia:install` checks them right after the permissions, before it asks anything. A descriptor that does not declare the element is registered as before, without being checked against the schema. The installers recreate the module table before they register, so the declaration decides the state of every module they register; the second copy of a module found in both `vendor/thelia/modules` and `local/modules` only refreshes the namespace and the version of the row the first copy created, and rewrites its title and replays its SQL as before.
- The install entry points (`bin/install`, `bin/test-prepare`, `thelia:install`) refuse a descriptor through `Thelia\Module\Exception\InvalidModuleDescriptorException`, an `\InvalidArgumentException`. `DatabaseSetup::registerAndApplyModules()` takes the module directories as an optional parameter; without it, the directories are the ones it always read. `Thelia\Install\Standalone\ModuleDescriptorReader` reads and checks them without a database, the step every installer runs first. `thelia:install` runs its module and template steps through `Thelia\Install\Standalone\ModuleRegistrationStep` and `Thelia\Install\TemplateApplier`.
- `Thelia\Domain\Module\Composer\ComposerHelper::dumpAutoload()` regenerates the project autoloader, and throws a `\RuntimeException` carrying the Composer output when it fails; `template:set` uses it and still only prints that failure. `Thelia\Module\ModuleDescriptor::enabledByDefault()` reads the element from a descriptor, for the steps that run with and without the kernel. `Thelia\Tools\TerminalText::withoutControlCharacters()` replaces the control, bidirectional and invisible formatting characters of a text a module ships before a console prints it, and each byte of a text that is not UTF-8 outside a well-formed sequence, `TerminalText::singleLine()` does it for an identifier, line feeds and tabs included, and `TerminalText::onOneLine()` folds a message spread over lines onto one, as the install and `template:set` print a refused descriptor. `Thelia\Module\ModuleDescriptor::MANDATORY_INACTIVE_WARNING` holds the text of the warning about a mandatory module left inactive. `Thelia\Command\Install` takes its module and template steps as optional constructor arguments.
- The root `composer.json` requires Cheque, CustomDelivery, FreeOrder, VirtualProductDelivery, HeaderHighlights and RecentlyViewed directly, ahead of the theme releases that stop requiring them: default-twig drops the first four and Flexy the last two. `thelia/thelia-skeleton` 3.2 requires them, and both themes conflict with a skeleton older than 3.2.

## Behaviour changes

- `template:set` (phase 7 of the install) only activates the modules the theme brings to the shop, that is the modules the module table does not know yet. During `bin/install` and `thelia:install`, phase 6 has already registered every module found under `vendor/thelia/modules`, theme modules included: `template:set` then activates nothing and only reports the inactive ones. A module the shop already knows keeps its state, whether its descriptor ships it inactive, the merchant switched it off or `module:refresh` registered it inactive, and the output names the module the theme is missing. One exception: a module listed under `<required>` by a module the theme brings and activates is activated with it, one level deep, whatever its own descriptor declares and even if the merchant had switched it off. A module the theme brings that ships inactive activates none of its required modules. Before, applying a theme switched every inactive module it requires back on. `ModuleManagement::installModule()` follows the same rule: a module declaring `<enabled-by-default>0</enabled-by-default>` is installed and registered, not activated. `ModuleManagement::installModulesFromTemplatePath()` returns every module the theme lists, active or not: read `getActivate()` to tell them apart. After `module:refresh`, which registers a new module inactive, activate the theme's modules from the back-office or with `module:activate` before `template:set`: the theme no longer switches them on.
- A module the shop knows is recognised by its namespace or by its code: a module whose namespace changed between two releases keeps the row, and the state, the merchant gave it.
- A module the theme brings and the shop cannot activate stops `template:set` with `ERROR: <message>`, the trace in verbose mode and in the log, and a non-zero exit code. An `\Error` (a module class that does not load) is reported the same way as an exception. The modules listed after it are not installed and the theme is not enabled; the modules activated before it stay installed and active, without being announced, and so do its own `<required>` modules, which the activation switches on before it checks the module itself. Before, the same failure already stopped the command, but as an uncaught exception trace; the only failure printed in red and carried on was the reactivation of a module the shop already knew, which `template:set` no longer attempts.
- The stop of `template:set` only holds for the run that met it when the activation failed: the installation registered the module inactive, the row stays, and a second `template:set` finds a module the shop knows, leaves it inactive, names it and enables the theme. When the registration failed (a class that does not load, an exception raised while the module is installed), no row is left, unless the module's own `install()` ran statements MySQL commits implicitly before failing, and the next `template:set` fails the same way. The second run's line reads `Module X is required by the theme but is registered inactive: left as it is, and the theme goes on without it; activate it from the back-office if the theme needs it.`
- `thelia:install` propagates the failure of a template: the remaining steps run, then the command prints `Thelia installed with errors: a template could not be applied. Check messages above.` and exits non-zero, as `bin/install` already did. A PHP `\Error` raised by `template:set` outside its module step (the module step reports it and exits non-zero) still stops `thelia:install` where `bin/install` counts it as a failed step and goes on.
- Both installers keep the exit code a post-install command returned when a `console.terminate` listener dies afterwards on the cache the command cleared (`Failed opening required`): before, that error was read as a success whatever the command returned. `bin/install` runs every command of its post-install phase this way, `thelia:install` runs `template:set` this way, in a kernel booted without debug as `bin/install` already did: the dispatcher of a debug kernel loads every listener before calling the first one, and would read a successful `template:set` as failed.
- Once every theme module is handled, and before enabling the theme, `template:set` prints `N theme modules found, M active.` instead of `N modules installed and activated.`. The state of each theme module is read once every module has been handled: a module a later one activated through `<required>` is reported active. `Module X successfully installed and activated.` is only printed for a module the theme brings; a module activated on the way as the `<required>` module of another is not announced. A mandatory module the theme finds inactive is named as such: `Module X is mandatory but is registered inactive: activate it from the back-office.`
- The install warns, once the module table is written, about a mandatory module registered inactive (`X is mandatory but is registered inactive: activate it from the back-office.`) and about an active module whose `<required>` module is registered inactive (`Y is registered active but requires X, which is registered inactive: activate X from the back-office.`). The installers register a module inactive because its descriptor ships it so, or because the first copy of a module found in two directories did. The install registers each module on its own and only warns: it does not check that the active module runs without the inactive one.
- Neither the back-office nor `module:activate` (with or without `--with-dependencies`) activates the required modules of a module. In the back-office, the mandatory flag hides the deactivation switch of an active module and forbids deleting the module.
- A module found in both `vendor/thelia/modules` and `local/modules` is read, and its SQL applied, from each copy as before; the first copy, the `vendor/thelia/modules` one, creates the row, and the warnings describe that row. The SQL of a module shipped inactive is applied at install like any other: its tables exist before it is activated.
- `DatabaseSetup::getWarnings()` describes the last `registerAndApplyModules()` only, where the warnings of successive calls used to add up. The install, and `ModuleDescriptorValidator` for its callers (`module:refresh`, `template:set` and any activation that checks the module; the back-office activation does not), load a descriptor with `LIBXML_NONET`, as a defence in depth: neither loads external entities or DTDs in the first place.
- The withdrawal period of a return runs from the last time the order moved to `sent` in its history. An order placed before the history existed, or never marked as sent, keeps counting from its creation, as before.
- `thelia:install` applies the `default-twig` back-office theme when it is asked none, as `bin/install` already did: the Smarty back-office `default` it used to apply is no longer installed, and a template that cannot be applied now makes the install end on a failure. `Thelia\Command\Install::DEFAULT_THEMES` lists the theme of each type it applies by default. The message saying a template could not be applied is printed even when a later step of the install throws.
- A module a theme brings that ships inactive is registered without the checks its activation would run (the Thelia version it requires, its `<required>` modules active, its Propel schema): the back-office and `module:activate` skip them as well when the merchant activates it later.
- A `PUT` on an API resource no longer writes the properties the operation does not let the client write (those outside its denormalization groups): the payload never carried them, and they reached the model at their default. A full `PUT` of an address used to blank `vat_verified_at` and `vat_verified_name`.

## Breaking changes

- The Smarty back office (`thelia/backoffice-default-template`) is no longer required nor activated: `default-twig` is the only back office the core installs, and the Smarty one is not maintained in 3.x. The update script switches a shop whose `active-admin-template` is still `default` to `default-twig`, and turns off `TheliaSmarty` and `VirtualProductControl`, which only came with it. A shop that still runs the Smarty back office has to require `thelia/backoffice-default-template` itself, register `BackOfficeDefaultBundle\BackOfficeDefaultBundle` in `config/bundles.php`, set `active-admin-template` back to `default` and activate `TheliaSmarty` again. `thelia/hook-admin-home-module`, which fills the dashboard of `default-twig`, is now required by the root package; `thelia/smarty-module` and `thelia/web-profiler-module` are no longer installed, in development either: the Symfony profiler stays, the Thelia panels it added (Smarty among them) go away.
- `Thelia\Form\Lang\LangUrlEvent` ships with the core, under the same name. `CouponAbstract::COUPON_FORM_NAME` names the coupon form the coupon fields are posted under, in place of `Thelia\Form\CouponCreationForm::COUPON_CREATION_FORM_NAME`. Every other class of `Thelia\Controller\Admin` and `Thelia\Form` that came with the Smarty back office goes away with it. Modules that extend them stop loading: the versions of EasyProductManager and EasyCustomerManager written before their Thelia 3 port (they extend `Thelia\Controller\Admin\ProductController`), and Dealer up to 4.0.0 (`Thelia\Controller\Admin\FileController`). EasyProductManager 4.0.0, EasyCustomerManager 3.0.0 and Dealer 4.0.7 onwards no longer use them. CustomerFamily reads the form name `thelia_product_creation` only, which `default-twig` builds too.
- `BaseModule::getCurrentOrderTotalAmount()` counts the postage of the cart when `$with_postage` is true, as its signature always said. It read the postage off the session order, which nothing in 3.x writes to, so the amount a module checked never included the delivery. A module comparing that amount to a minimum or a maximum now compares the amount the order will carry. FreeOrder, which accepted a free cart whose delivery is charged, now refuses it. `Thelia\Action\Order::__construct()` and `Thelia\Action\Payment::__construct()` take `PaymentCartContext`; a module instantiating them itself has to pass it.
- `Thelia\Controller\Admin\SessionController::__construct()` and `Thelia\Core\HttpFoundation\Session\SessionManager::__construct()` take `AdminTwoFactorManager` and `TwoFactorChallenge`; `RefreshTokenController::__construct()` and `AuthenticationSuccessSubscriber::__construct()` take `AdminTwoFactorManager`. A module instantiating them itself has to pass them. `Thelia\Core\HttpFoundation\Request::toString()` leaves the `Cookie` and `Authorization` headers out, and the `PHP_AUTH_USER`, `PHP_AUTH_PW` and `PHP_AUTH_DIGEST` values Symfony copies into the headers, so the admin log no longer keeps the HTTP Basic credentials of a shop behind a password-protected directory.
- `Thelia\Module\PaymentModuleInterface` declares `supportsPaymentRetry(): bool`. `AbstractPaymentModule` answers false, so a module extending it has nothing to do; a module implementing the interface directly has to declare the method. Say true only when the provider reference varies at each attempt and the notification finds the order back by the order's own reference.
- `Thelia\Model\Order::setCancelled()` takes the event dispatcher: `setCancelled(EventDispatcherInterface $dispatcher)`. A caller that cancelled an order by hand has to pass it, and gets the restocking and the status listeners it did not have before.
- `Thelia\Domain\Checkout\Service\CheckoutPaymentService::__construct()` takes `OrderFacade`, `OrderFingerprint` and `PaymentCartContext` on top of what it took. A module instantiating it itself has to follow; a module reading it from the container has nothing to do.
- A payment module reading the session cart while it is asked to pay now reads the cart the shopper filled, where it used to read an empty one: the cart is no longer cleared before `MODULE_PAY`. `AbstractPaymentModule::cartItemCount()` still answers zero when there is no session.
- `Thelia\Core\Template\Loop\Product` takes `EffectivePriceCatalog` and `PricingActivityChecker` in place of `ReservedSalePriceCatalog`; `Loop\ProductSaleElements` and `ProductSaleElementsAccessService` take `EffectivePriceCatalog` in place of `ReservedSalePriceCatalog`; `Thelia\Action\Cart` takes `EffectivePriceResolver` and `PricingActivityChecker` in place of `ReservedSalePriceResolver` and `SaleAudienceChecker`. A module instantiating one of them itself has to follow.
- `Thelia\Api\EventListener\ReservedSalePriceListener` is `EffectivePriceListener`: it now serves the rule price as well as the reserved one.
- `Thelia\Api\Service\API\ResourceCache` reads `thelia.api.data_access.cache.visitor_dependent_price_prefixes` and asks `PricingActivityChecker`; the former `reserved_sale_sensitive_prefixes` parameter is kept as an alias of the new one.
- The API persist and remove processors dispatch `Thelia\Api\Bridge\Propel\Event\ResourcePersistedEvent` after a write, and the collection provider dispatches `CollectionModelsLoadedEvent` before transforming a page. Nothing listens to them but the core; a module may.
- The front `ProductSaleElements` resource carries `displayInitialPrice`, null unless a rule or a reserved operation priced the sale element on that read.
- The toggle and position actions of `Thelia\Controller\Admin\AbstractCrudController` (`setToggleVisibilityAction()`, `updatePositionAction()`, `genericUpdatePositionAction()`) answer 403 to a request without the session token. A module whose back-office list toggles or reorders rows through them without sending `_token` has to send it.
- `Thelia\Tools\TokenProvider::checkRequestToken()` reads the token from the `_token` body field, then from the `X-CSRF-Token` header, then from the query string. A token in the query string is deprecated: it still passes, with a deprecation, and so does a value a caller read from the URL itself and handed to `checkToken()`. Setting the `thelia.token.accept_query_string` parameter to false refuses it; a later version will make that the default.
- `Thelia\Domain\Media\MediaFacade::__construct()` takes `FileProcessorService` and `ProductMediaOrder` on top of what it took. A module instantiating it itself has to pass them; a module reading it from the container has nothing to do.
- The images and the videos of a product share one sequence of positions. Moving a product image up or down swaps it with the medium right before or after it, whichever table that medium lives in, and deleting one closes the gap in both tables. A module reading `product_image.position` alone may find gaps where the videos sit.
- `Thelia\Model\Cart::getTaxedAmount()`, `getTotalAmount()` and `getTotalVAT()` take a trailing `$withGiftWrapping` argument, false by default, so nothing a module calls changes; the grand totals the front reads pass true. `Thelia\Domain\Order\OrderFacade::__construct()` takes `GiftWrappingLineFactory` and `Thelia\Domain\Cart\CartFacade::__construct()` takes `CartGiftWrappingService` on top of what they took. A module instantiating one of them itself has to follow; a module reading it from the container has nothing to do.
- `Thelia\Domain\Invoice\EventListener\AllocateInvoiceRefListener::__construct()` takes `OrderHistoryRecorder` on top of what it took. A module instantiating it itself has to pass it.
- `Thelia\Mailer\MailerFactory::__construct()` and `Thelia\Domain\Order\StatusAction\Effect\AllocateInvoiceRefAction::__construct()` take `OrderHistoryRecorder` on top of what they took, and `BackOfficeDefaultTwigBundle\Controller\Order\OrderController::__construct()` of the `default-twig` theme takes `BackOfficeDefaultTwigBundle\Service\Order\OrderHistoryContextBuilder`, with no default value. These changes shipped with 3.2.0 (1.2.0 for the theme) together with `AllocateInvoiceRefListener` above, and were not written down then. A module instantiating one of them itself, or extending the controller, has to pass the new argument; a module reading them from the container has nothing to do.
- The personal data export carries a `customer_lists` section next to the core ones (`CustomerPersonalDataExporter::CORE_SECTION_NAMES`), and a `history` key on each order. Code comparing the exact keys of the export sees them.
- `order_product` carries `line_type`, `product` on every line written so far and `service` on the ones the shop invoices beside the goods. Anything walking the lines of an order to pick, ship, weigh or count stock reads `OrderProduct::isProductLine()`; anything totalling money keeps counting them all.
- The `file` column of `product_image`, `category_image`, `content_image`, `folder_image`, `brand_image` and `module_image` is dropped by `3.2.0.sql`: the file of an image is now held by `<type>_image_i18n.file`, nullable, one per language. The script copies the file into the translation of every active language and of the default language, creating the translation when the image had none, so every language keeps the picture it showed before. A shop that came from Thelia 2.6, whose files are already in the translations, keeps them and only gets the column made nullable. `getFile()` keeps its signature and returns the file of the current locale, so code going through the models has nothing to do; code that reads the column itself, in SQL or from the table map, has to read the translation instead. GoogleShoppingXml 4.0.0 and EasyProductManager 4.0.0 read the translation; earlier versions read the dropped column.
- API Platform is pinned to 4.3.x. `core/composer.json` declares a conflict with `api-platform/symfony` and with its split packages (`documentation`, `http-cache`, `hydra`, `json-schema`, `jsonld`, `metadata`, `openapi`, `serializer`, `state`, `validator`) from 4.4.0 up to, and excluding, 5.0. The 4.4 upgrade command breaks the console on a shop without Doctrine, and the split packages, which `api-platform/symfony` 4.3 accepts in `^4.3`, resolved to 4.4 and raised a filter declaration deprecation for every operation. A project or a module that requires API Platform 4.4 cannot be installed next to the core.
- In the `default-twig` back-office theme, `BackOfficeDefaultTwigBundle\Service\Dashboard\DashboardStatsProvider::__construct()` takes `PeriodOptions`, which now builds the period presets the dashboard and the reports share. A module instantiating the provider itself has to pass it.
- The core requires the 1.2 line of the Flexy and default-twig themes: `thelia/core` conflicts with `thelia/flexy` and `thelia/backoffice-default-twig-template` below 1.2, since Flexy 1.1 listens to `ORDER_CART_CLEAR`, which the core no longer raises, and the 1.1 back-office theme sends none of the form tokens the core now checks. Composer refuses an update that would keep a 1.1 theme and says why.
- `Thelia\Action\Tax` and `Thelia\Api\Service\DataAccess\AttributeAccessService` take `VatExemptionResolver`, and `Thelia\Domain\Order\OrderFacade` takes `ExemptedVatCalculator`. `Thelia\Domain\Order\Service\OrderAddressPersister::prepareOrderAddresses()` takes `bool $vatExempted` before the connection. A module instantiating one of them itself has to follow; a module reading it from the container has nothing to do. In the back-office theme, `BackOfficeDefaultTwigBundle\Controller\Customer\AddressController` takes `VatVerificationAvailability`.
- Saving an `Address` whose VAT number or country changed clears `vat_verified_at` and `vat_verified_name`, unless the same save writes the verification. Saving an `OrderAddress` with a new VAT number does the same.
- `Cart::getPostage()` and `Cart::getPostageTax()` hold the quote of the delivery module. What the buyer owes is read from `Cart::getTaxedPostage()`, `Cart::getUntaxedPostage()` and `Cart::getPostageTaxAmount()`, which take the exemption into account; the front API `Cart.postage` and `Cart.postageTax` and the Flexy `postage` and `postage_tax` cart attributes follow them.

## Security

- GHSA-cfvv-2jvw-x2hp — the back-office toggle and position actions inherited from `AbstractCrudController` changed data without checking the session token, and a deletion read its token from the URL only, where access logs, browser history and Referer headers keep it. These actions now check the token, look for it in the request body or the `X-CSRF-Token` header before the URL, and compare it in constant time.

- GHSA-gvcv-hvpp-89gx — an SVG store logo or banner reached the web space as it was uploaded: the image cache linked to it or copied it into `public/cache/images/`, so a script or an event handler it carried ran on the shop origin for anyone opening its URL, which every front page advertises in `og:image`. The image cache now publishes an SVG only as a copy stripped of its active content, whatever `original_image_delivery_mode` says, replaces the links earlier versions left there and publishes nothing for an SVG it cannot read. The SVG sanitizer applied to uploads also drops processing instructions, the document type declaration and its entities, XHTML elements, and javascript: or data: URIs behind any attribute prefix, and refuses a file whose root is not an SVG element; a raster image embedded as base64 is kept. Run `php bin/console image-cache:clear` after the update to drop resized copies made from an unsanitized SVG.

# 3.1.2

Security release of the 3.1 line, without any breaking change. It ships `setup/update/sql/3.1.2.sql`, which changes no schema and records the new version, so that the update runs and protects the documents already published. `thelia/setup` ships as 3.1.3 with this core, its 3.1.2 tag being already taken; `thelia/config` does not change and stays at 3.1.1. The core refuses a back-office theme `thelia/backoffice-default-twig-template` older than 1.1.2, which carries the same CSV export fix for the newsletter subscribers: update it to 1.1.2 at the same time. The front theme does not change.

## Security

- [GHSA-5524-qfxp-33v9](https://github.com/thelia/thelia/security/advisories/GHSA-5524-qfxp-33v9) — the upload policy checked the file name the client sent, while storage keeps only its letters, digits, dashes, underscores and dots. A document named `report.php ` (trailing space), `report.ph p` or `report.ph#p` passed both the extension blacklist and the server-executable floor, was stored as `report-1.php` and published under `public/cache/documents/`, where a web server that runs PHP in the document root executed it. The policy now checks the name the file is stored under as well as the name it was sent with, and storage itself refuses a server-executable name, so a caller that skips the policy cannot store one either. The SVG sanitizer also recognises an SVG by its stored name. Files already stored under such a name stay in place after the update: see the upgrade notes.

- [GHSA-7wrm-pcw6-4g9m](https://github.com/thelia/thelia/security/advisories/GHSA-7wrm-pcw6-4g9m) — a document upload accepted HTML and the other types a browser opens as a page or runs as a script, and the shop published them under `public/cache/documents/`, so a script carried by a document ran on the shop origin for anyone opening its link. Documents with an HTML, XHTML, XML, XSL, JavaScript or compressed SVG extension are now refused, whatever `document_upload_forbidden_extensions` says; the list is `FileConfiguration::BROWSER_ACTIVE_DOCUMENT_EXTENSIONS`. The file endpoints of the API serve a document as a download, with `Content-Disposition: attachment` and `X-Content-Type-Options: nosniff`. On Apache, the document cache gets an `.htaccess`, written by `update.php` for the documents already published and before any document is published, that sends `nosniff` for every document and `attachment` for all but PDF, raster image and plain text files, which still open in the browser. It needs the `FileInfo` override that `public/.htaccess` already needs. nginx does not read it: the upgrade notes give the equivalent block. Documents uploaded before the update stay published until they are removed, as the upgrade notes describe.

- [GHSA-gcgv-f8rf-w2wc](https://github.com/thelia/thelia/security/advisories/GHSA-gcgv-f8rf-w2wc) — the CSV exports wrote customer and newsletter subscriber names, addresses and phone numbers exactly as typed, so a value starting with `=`, `+`, `-` or `@` reached the file as a formula that ran in the spreadsheet of the administrator who opened it. Any text cell of a CSV export, from the core or from a module, that starts with one of these characters, a tab or a carriage return now gets a leading `'` and stays text. A plain number such as `-5.00` or `+33612345678` is written unchanged. A cell holding `,` or `;` is also enclosed in quotes, so a spreadsheet that splits lines on the other separator cannot start a formula halfway through it. JSON, XML and YAML exports are unchanged. The back-office theme 1.1.2 writes the newsletter subscriber export the same way.

## Fixed

- A `Thelia\Core\File\Exception\FileException` built from a message alone threw a `TypeError` instead of itself.
- The not found page of a hidden product, brand, category, folder or content no longer keeps the view and the id of the page it refused.

## Upgrade notes

Update the core and the setup package, then the database, from the root of the project, and warm the cache up. The project keeps the 3.1 line of the skeleton, so Composer keeps the core on 3.1:

```bash
composer update thelia/core thelia/setup --with-all-dependencies
php local/setup/update.php
php Thelia cache:warmup --env=prod
```

The update script writes the `.htaccess` of the document cache (`public/cache/documents/` by default), so on Apache the documents already published are served with the download headers from then on. If it cannot write the file, it prints a warning naming `Thelia\Core\File\DocumentCacheProtection`, which writes it. nginx does not read `.htaccess`: add this block to the server block of the shop. The `^~` prefix also keeps the PHP location away from the document cache.

```nginx
location ^~ /cache/documents/ {
    add_header X-Content-Type-Options "nosniff" always;
    add_header Content-Disposition "attachment" always;

    location ~* \.(?:pdf|jpe?g|png|gif|webp|avif|txt)$ {
        add_header X-Content-Type-Options "nosniff" always;
    }
}
```

### Files uploaded before the update

The update refuses such uploads from now on, but it leaves the files already stored where they are. Look for an image or a document stored under a name a web server runs (GHSA-5524-qfxp-33v9), and for a document a browser opens as a page or runs as a script (GHSA-7wrm-pcw6-4g9m). From the root of the project, with GNU find:

```bash
find local/media public/cache -regextype posix-extended \
  ! -type d ! -path public/cache/documents/.htaccess \
  \( -iregex '.*/[^/]*\.(ph(p[3-8st]?|t(ml?)?|ar)|s(html?|tm)|ht(access|passwd))(\.[^/]*)?' \
  -o -iregex '[^/]+/[^/]+/documents/.*\.(html?|x(ht(ml?)?|ml|slt?|spf|ul)|m(ht(ml)?|ml)|r(df|ss)|atom|kml|svgz|[cm]?js)' \) \
  -print
```

The first pattern finds a server-executable extension anywhere in a file name (`report-1.php`, `shell.php.jpg`), among images and documents; the second finds an HTML, XML, XSL, JavaScript or compressed SVG document. The command only lists files. It skips the `.htaccess` the update writes, and it lists the links of the cache whose target is already gone. If the shop keeps its media or its document cache elsewhere (`document_cache_dir_from_web_root`), change the paths.

For each file listed under `local/media/`, delete the image or the document from the back office, on the Images or Documents tab of its product, category, content, folder or brand, so its row goes too. Then run the command again with `-delete` in place of `-print` to remove the files left behind.

In 3.1.2, deleting an image or a document over the admin API still removes its row only, and deleting it from the back office still leaves its copy under `public/cache/`: delete them from the back office, then run the command with `-delete`. A file deleted before the update is still served at its URL; the command lists it as well.

# 3.1.1

Security release of the 3.1 line, without any breaking change. It ships `setup/update/sql/3.1.1.sql`, which changes no schema and only records the new version; `thelia/setup` ships as 3.1.2 with this core; `thelia/config` does not change and stays at 3.1.1. Update the back-office theme `thelia/backoffice-default-twig-template` to 1.1.1 at the same time.

## Security

- GHSA-gvcv-hvpp-89gx — uploaded SVG images are sanitized more strictly and only reach the image cache once sanitized, and the back-office theme 1.1.1 runs the store logo and banner through the same checks. Run `php bin/console image-cache:clear` after the update.
- GHSA-j2c3-9c4q-c2ch — fixed in the back-office theme 1.1.1: the combinations and default price forms of a product only save through a POST that carries the form token.

## Fixed

- A fresh install no longer dies at boot on `thelia/thelia-library-module` 2.0.10, which relies on a class of the 3.2 core: the core now declares a conflict with that release, so Composer keeps 2.0.9.

# 3.1.0

First minor of the 3.x line. 88 commits since 3.0.0. The version number follows the update script this release ships, `setup/update/sql/3.1.0.sql`, which carries the tables and columns behind guest checkout, checkout consents, the audience and countdown of a sale, automatic promotions and offered lines, order returns, order status transitions, product relation types, customer tags and configurable checkout steps.

## Security

- GHSA-59cp-795h-6wgx — registering as a guest with an address somebody had already used as a guest handed back a token that could set a password on their account, and a password waiting for its activation code could be replaced by anyone holding such a token. The guest token now records whether its registration opened the row, and only that token, or the tracking link of an order mailed to the address, completes the account; a password waiting for its code is only replaced by a caller holding a tracking link.
- GHSA-m887-7g6m-w83g — the listeners that decide something from the request path (admin API permissions, API rate limits, refresh-token limits, security log, API statelessness) read the path as the client spelled it, while the router decodes it first, so an encoded spelling such as `/api/%61dmin/...` reached the admin API without the per-resource permission check. Every path comparison now reads the path the way the router does, and the admin permission check also recognises an admin operation from the route it matched, whatever the spelling.
- GHSA-r63g-6wfg-v5v9 — a coupon condition summary is built from a message that carries its own markup, and the back office renders it as such; the customer names, product, category, country and module titles it inserted came straight from the database, so a name holding a tag ran as a tag on the coupon screen. Every value a condition summary inserts is now escaped before it reaches the message, and the message keeps its markup.
- GHSA-8ffm-2g9j-m8pp — the subject and body of a message, stored in the database and editable by any administrator who holds the Messages permission, were compiled as Twig source with no restriction, so a message could call PHP functions and run code on the server. A message stored in the database is now rendered in a Twig sandbox that refuses `constant`, `dump`, `source` and `template_from_string`, and every method that is not a read accessor. The rest of the Twig language, with the filters and functions modules bring, stays available to messages, and theme files render as before. The sandbox is in `thelia/twig-engine-module` 1.0.9, which the back-office theme 1.1.0 requires.
- The form firewall stores IPv6 addresses. A fifteen-character column only held an IPv4 address, so a visitor arriving over IPv6 was counted by no attempt at all.
- The remember-me token is retired on logout and on a password change.
- The administrator password is generated when the install is given none.

## Behaviour changes

These apply to any shop that updates, without asking for them. The first two concern integrations that call the API.

- The API page size is capped at one hundred. The caller picks its page size and nothing bounded it, so a single call could ask the shop to load, hydrate and serialize a whole table. An integration asking for more now receives one hundred items without an error: if it walks a catalogue assuming it gets everything at once, it has to move to paginated reads. A project that needs another ceiling redefines `pagination_maximum_items_per_page` in its own `api_platform` configuration.
- The API limits its rate. Two hundred requests a minute for an anonymous caller, eight hundred for an authenticated customer, two thousand for the administration, ten failed login attempts and twenty token refreshes. The `THELIA_API_RATE_LIMIT_*` variables set each ceiling, and a list of addresses and CIDR ranges exempts trusted callers.
- The connection character set is named in the DSN, `utf8mb4`, when the DSN named none. A shop that picked its own keeps it: a DSN written in a `database.yml` is taken as it is. A database inherited from a Thelia 2 migration whose tables stayed in `latin1` has to name its set in the DSN before updating.
- The session id is renewed when a customer or an administrator authenticates. An integration that carried the session id across the login has to read the one in the response.
- Every response carries three headers by default: `X-Content-Type-Options: nosniff`, `X-Frame-Options: SAMEORIGIN`, `Referrer-Policy: strict-origin-when-cross-origin`. They are only set when absent, so a shop writing its own keeps the last word. A shop displayed in an iframe on another domain has to write its own `X-Frame-Options`.
- The `locale` filter refuses an inactive language instead of accepting it, and names the active languages in its message.
- The cart refuses a zero or negative quantity. Removing an article is done by deleting the line, not by setting its quantity to zero.
- `publicUrl` answers in the language that was asked for. The value came from whatever language the translation loop had left behind, which produced an address in a language nobody had requested.
- The logging handlers a shop declares win over those of the core. A core default always beat the file written by the shop, which could write thousands of lines per request into the error log.
- `/api/front/currencies` and `/api/front/currencies/{id}` serialize through a read group, and the response no longer carries `visible`, `createdAt` and `updatedAt`. A headless front that read `visible` now finds no such field, without an error.
- Writing `null` into a NOT NULL column through the API is ignored instead of failing: the column keeps its value and the call answers 200 where it used to answer 500. #3948
- When `THELIA_CACHE_DSN` names a backend, the configuration table is cached without expiry and invalidated when a setting is written through the model. A setting written straight in SQL, a restored dump or a second application writing the table stays unseen until the cache is cleared.
- On a persistent worker runtime such as FrankenPHP or RoadRunner, the memo of the active languages and of the default country is no longer reset on every request; a change written outside the model is seen when the worker restarts. PHP-FPM shops see no difference.
- A customer can open at most twenty return requests an hour, under the `order_return_request_per_client` limiter.

## Breaking changes

- `OrderService::saveTransactionRef()` takes the transaction reference as a string instead of an integer. A gateway reference is a string: a payment module passing an integer was already truncating it.
- `AdminForm::SEO` is `thelia_seo` instead of `thelia.admin.seo`. The constant named something the registry did not know. A module reading the constant has nothing to do; a module that hard-coded the string has to fix it.
- `ResourceService::preload()` takes the collection to preload and the language, instead of the collection, the resource class and the context.
- The product price filter `PriceFilter`, which nothing called, is removed.
- The `accessory` table gains a `type_id` foreign key towards the new relation types, and stops being declared as a pure junction table. Propel therefore no longer generates the many-to-many methods `getProductsRelatedByAccessory()`, `addProductRelatedByAccessory()` and their twenty-odd neighbours on `Product` and `ProductQuery`. Nothing in the core, the bundled themes or the published modules calls them; a third-party module that does goes through `AccessoryQuery`, or through `addAccessory()` and `removeAccessory()`, which are unchanged. #3920
- `Thelia\Action\Product` takes a second constructor argument, `ReservedSaleVisibility`, and its `addAccessory()` and `removeAccessory()` listeners receive the event name and the dispatcher like every other listener. A module that instantiates the action itself or calls those two methods directly has to follow; dispatching `TheliaEvents::PRODUCT_ADD_ACCESSORY` and `PRODUCT_REMOVE_ACCESSORY` is unchanged.
- `CheckoutValidationService` is built from the tagged checkout step providers instead of a `CartGuard`. A module that instantiated or decorated it with a `CartGuard` has to follow.
- `CouponCreateOrUpdateEvent::getCode()` may return null, since an automatic promotion has no code. A caller under `strict_types` that hands the value to a `string` parameter has to deal with the null, and an override has to widen its return type.
- `CustomerPersonalDataExporter::CORE_SECTION_NAMES` gains `order_returns`. A module that counted or pinned the exported sections has to follow.
- The test double `Thelia\Test\RecordingMailerFactory` drops `sendEmailToCustomer()` for `sendEmailMessageOrFail()`; only the test suite of a module is concerned.

No route or API operation is removed, no existing interface changes and no event disappears: a module that extends the core through its events, hooks and interfaces has nothing to revisit beyond the constructors listed above.

## Checkout

A visitor can order without opening an account. The guest is a `customer` row like any other, with no password, marked by `is_guest`: everything an order already hangs off, the addresses, the invoice, the history, keeps working unchanged. The guest finds the order again through its tracking token, and can turn the purchase into an account afterwards.

The feature ships switched off: the `guest_checkout_mode` setting decides, and a shop that updates keeps the tunnel it had. A product whose after-sales needs an account, a subscription or a downloadable licence, is kept out of the guest tunnel by `guest_checkout_forbidden`.

The tunnel itself is now described by configuration rather than by theme code. A `checkout_step` table carries the order, the activation and the wording of each step, while what a step does lives on a `CheckoutStepProviderInterface` service, so a module can ship a step of its own. Turning a step off removes its screen and never its check: placement runs the check of every registered provider, so a module step is enforced at payment and not only on screen. A broken configuration falls back to the shipped defaults with a warning in the log, and a cart with nothing to ship no longer sees the delivery screen. The `checkout_display_mode` setting publishes the form the theme renders, steps or a single page. Fresh installs get the four current steps; an updated shop keeps the historical wordings. The developer map is in `docs/checkout-steps.md`. #3942

The buyer accepts the terms and conditions before paying, and the merchant manages further consent boxes from the back office. A consent carries translated wording, an optional link to a content, a mandatory or optional flag and a position, and can be deactivated without being deleted. The `terms_and_conditions` consent is created on install and on update, taking over the content the `terms_conditions_content_id` setting points at. A mandatory active consent left unanswered stops the order and names the consent by the wording the buyer was shown. One `order_consent` row is written per active consent in the order transaction, freezing the wording as displayed, the answer, the date and the buyer's IP address, so a later rewording never rewrites what was accepted. Orders created from the back office or the command line record nothing, since nobody was asked. The IP address travels with the customer's personal data export, and anonymization erases it while keeping the wording, the answer and the date. #3896

## Promotions and sales

A cart promotion can apply on its own. It carries no code, is evaluated on every cart change, and shows in the summary under its public title. The engine is the coupon one: a `trigger_mode` column decides whether a code is required, and automatic promotions join the session coupons before the usual sort. #3928

A new `BuyXGetY` effect is described in data: a triggering lot (a quantity of products, of a category, of a selection, or the whole cart), what the offer covers (the same lot, a named product, the cheapest of the lot) and the discount (free, a percentage, an amount). The whole-cart lot forms a single lot whatever the cart holds and reads the triggering quantity as a floor, which is how a merchant says "one gift from a spending threshold" without seven articles producing seven gifts. When the offer names another product, the line is added by a dedicated service after the evaluation. An offered line is flagged in the database, refused on the event path and on the front API, sized down to the remaining stock, and taken back when the promotion stops applying. A gift out of stock never blocks the order: the promotion is skipped and the shopper is told. #3931

An order freezes what it used. `order_coupon` gains the coupon id and the serialized effects, so a later edit of the coupon never rewrites the order and a codeless promotion stays countable. `order_product.is_offered` copies the cart marker when the order is written (`OrderProductFactory`), and the API serves it as `isOffered` on the order lines (admin reads, and the customer's own order). Neither the back office, the invoice, the delivery note nor the refund reads it yet. A new `MatchDeliveryModules` condition covers the chosen carrier. The promotions are priced again just before the order is written, for the buyer who sat on the payment page while an automatic promotion expired or ran out of stock.

A sale can be public or reserved for named customers, and can hide its products from everyone else instead of showing them at their usual price. A reserved sale never writes `promo` or `promo_price` to the catalogue: its price is resolved at read time for entitled customers only, batched, with the same taxed-offset formula as the public path. Visibility is enforced at query level across the front API, the loops, the product view and the theme sitemap. Cart prices are settled when the cart changes, at sign-in and on restore, and an order keeps the price it was placed at. A sale also carries a countdown display setting: never, from a given number of hours before the end, or from the opening. Read-only `/front/sales` and `/admin/sales` resources expose the settings, the remaining seconds and the rewritten url. `docs/reserved-sales.md` maps the feature. #3921

## Orders

A customer can request a return, and the shop processes it to the end. Returns ship switched off, behind `order_return_enabled`, with a window of fourteen days set by `order_return_window_days`. A request carries its lines, a reason drawn from a list the merchant manages, and moves through a state machine: requested, information awaited, accepted, received, refused, settled, expired. Eligibility is checked line by line against what was already returned, the postage can only be returned once, the refund amount is computed from the order, and receiving a return can put the stock back. The return has a reference of its own, a PDF document rendered in the customer's language, back-office screens, front-office screens in the customer account, and admin and front API resources. Returns are part of the personal data export and of anonymization.

The merchant declares, status by status, which statuses an order may move to, and what runs when an order enters a status or takes a given transition. A status with no declared transition stays free, so a fresh install and an updated 3.0.0 shop behave exactly as before. The guard sits in the core status listener, so the back office, the admin API, payment modules returning from a provider and console commands are held to the same graph, and a custom status follows the graph of the canonical status it stands for. Forcing a refused transition is a right of its own, `admin.order.status-force`, traced in the admin log. Actions are services collected by tag, so a module adds an effect by declaring a service; the shipped ones are the mail to the customer, the mail to the shop managers, the stock movement, the invoice numbering and the coupon release, seeded switched off next to the existing core listeners. A failing action is journalled and skipped without undoing the status change, and the following actions still run. #3939

## Catalog

The relation between two products carries a configurable type. Three types ship and are active on a fresh install: accessory, cross-selling, which is reciprocal, and up-selling, each with a translated label and a stable code. Every relation already saved takes the accessory type, and the `accessory` table keeps its columns, so a module querying `AccessoryQuery` keeps working. The merchant creates, renames, reorders, hides and deletes the types from the back office, and deleting a type a shop still uses is refused rather than taking its relations along. Positions are scoped to the product and the type, so reordering one block leaves the others where they were. The facade gains `addAssociation()`, `removeAssociation()` and `getAssociations()`, alongside three new events; `addAccessory()`, `removeAccessory()` and the three accessory events are kept and still fire. A self-relation is refused. #3920, #3941

The product collection of the API sorts by creation date and by title. #3885

## Customers

- A visitor signing in from a page comes back to that page instead of being sent to their account. #3903
- Customer records carry free-text tags. A tag has a label and a colour, is created from the tag configuration screen or attached from a customer screen, and a label already taken is refused with the tag standing in the way named in the message. The customer list shows a tag column and filters on a tag, reading the tags of every row in one query. Two tags can be merged, and a console command, `tag:prune-orphans`, lists or removes attachments pointing at a customer that no longer exists. Anonymizing a customer drops their tags, and the personal data export handed to the customer carries no trace of them; an admin API resource exposes them.

## API

- The rewritten urls of a page resolve in one read, the relations reached under a collection are read in batches, and a paginated collection is counted once. #3910, #3905, #3907
- The addons of a resource are no longer rebuilt when a parent is reached through a back reference. #3908
- The front currency resource declares a read group, so it answers again instead of walking every accessible getter until it meets a Propel table map.

## Performance

- The kernel no longer opens a second connection on every request to ask whether the shop is installed. #3909
- The configuration of a module is read in one go, the module of a hook is resolved once per process, and the configuration table is read once per request from a shared cache entry. #3901, #3900, #3915
- The active languages and the default country keep their memo across requests, which used to be a full table read per request on a persistent worker runtime. #3916
- A cached image is decoded only when something asks for the decoded object, instead of on every call. #3917

## Cache

The cache backend is chosen with an environment variable, `THELIA_CACHE_DSN`. It is empty by default, so a shop that updates does not change engine. #3892

## Fixes

- The module chosen for delivery and for payment is judged at order time the way it was judged when the offer was made.
- Boot survives a cache clear instead of requiring files that are gone: the `sql_mode` verdict and the Propel runtime cache are rebuilt rather than read.
- A module `config.xml` that declares a loop name is honoured again. #3925
- A written module row announces its change again.
- Link positions stay untouched when a link is read.
- The kernel survives a module template directory that is gone.
- Translation catalogues are exported with `var_export`.
- Every seeded message has a subject in every install locale, and the checkout steps and consent resource titles are seeded for every shop language.
- `bin/install --help` prints the options and exits, and an unknown option is refused before anything is created or dropped, where both used to run the full install against the database the environment pointed at. #3950
- A fresh install writes the administrator address into the shop notification list when the list is empty, so order and module notifications reach the merchant without a configuration step. #3951
- A coupon carrying no condition no longer writes an ERROR line in the shop log on a path that behaves as intended. #3952
- The generated Propel models no longer raise a PHP 8.5 deprecation: the Thelia fork of Propel, 1.0.3, writes canonical casts, drops `ReflectionProperty::setAccessible()` and `xml_parser_free()`. The core requires it.
- The core no longer raises a Symfony 7.4 deprecation on a page render: validator constraints take named arguments, the two API voters accept the vote argument, and the language URL form names its default protocol. The SEOne, RecentlyViewed, HeaderHighlights and CustomDelivery modules and the back-office theme received the same treatment in their own releases. #3955
- The update script removes the compiled container and the generated Propel models of the previous release before it boots, so a shop that ran `composer update` no longer has to clear its caches by hand before `local/setup/update.php`.
- A message a module seeded for Thelia 2, with `{$order_ref}` or `{config key="…"}` in its subject or body, is interpolated instead of reaching the customer as a raw placeholder: the simple Smarty variables are rewritten to Twig before rendering. The Cheque, CustomDelivery and VirtualProductDelivery modules also rewrite their seeds in their own releases. #3958
- The country choices of the address form no longer collapse every untranslated country under one blank entry: a country without a title in the current language is labelled by the title of the default language, then by its ISO code. #3957
- The demo shop ships with a carrier: the demo import attaches the CustomDelivery module to every shipping zone with a flat price, so a fresh `--with-demo` install can be ordered from end to end. #3953

# 3.0.0

First stable release of Thelia 3. 56 commits since 3.0.0-beta5. The version number follows the update script this release ships, `setup/update/sql/3.0.0.sql`, which carries the lost password mail wording, the canonical mail template configuration row, and deactivates the module the default install no longer ships.

## Security

Two coordinated advisories are fixed and published with this release. Shops running a beta should update without waiting.

- GHSA-v6v7-757c-2w5g — the front cart items API answered for any cart item id, whoever asked. Cart items are now scoped to the cart their caller owns, whether the caller is a logged-in customer or an anonymous session, and creating a cart no longer accepts a foreign owner.
- GHSA-p2h2-2622-q773 — any authenticated back-office account reached every admin API resource. The admin API now enforces the per-resource permissions the back-office profiles define.
- Coupons are no longer readable anonymously: `/api/front/coupons` requires an authenticated customer, so restricted coupon codes stay restricted.
- The front API no longer lists the installed modules and their exact versions; `/api/front/modules` is gone, the admin endpoint is unchanged.
- The cart token is assigned server-side. The body of `POST /api/front/carts` cannot choose it any more, which closes cart fixation; a headless client reads the token in the response instead of picking one.
- The lost password mail sends a signed, single-use reset link. The shop never generates, stores or mails a new password on someone else's request, and the form no longer discloses whether an address has an account. #3840
- The remember-me cookie carries `HttpOnly`, `Secure` and `SameSite`.

## Breaking changes

- The write group of the front cart API no longer contains the cart owner, its discount, or its token: those are set by the server. A front-office client that sent them must stop; readers are unaffected.
- `/api/front/coupons` answers 401 for anonymous callers, and `/api/front/modules` no longer exists.
- The constructor of `Thelia\Action\Customer` changed with the password reset rework. #3840
- A shop configuration value has the last word over the core defaults again. A project that overrode `title`, `version` or `stateless` in its own `config/packages/api_platform.yaml` to compensate should remove those keys. #3860
- Updating a Thelia 2 database in place is refused with an explicit message instead of silently replaying the 2.5 scripts; migrating from Thelia 2 is a separate, documented path. `UPDATE.md` now describes Thelia 3 in-place updates.
- The `VirtualProductControl` module left the default install: it only ever shipped a Thelia 2 Smarty back-office hook. The update script deactivates it; the module row comes back if it is ever reinstalled on purpose.
- A message reaches the transport in one place only, `MailerFactory::sendEmailMessageOrFail()`. `sendEmailMessage()`, `sendEmailToCustomer()` and `sendEmailToShopManagers()` delegate to their `OrFail` variant and swallow the `Thelia\Mailer\Exception\EmailNotSentException` it raises, so their callers are unaffected. A module that overrode `sendEmailMessage()` must override `sendEmailMessageOrFail()` instead, or its code no longer runs.

## Front office

- The contact form linked in the footer submits: the core handles `POST /contact`, mails the store with the visitor address as reply-to, and answers on the page. #3838
- A visitor who checks several sub-categories, several brands or several values of one feature widens the list instead of emptying it. #3867, #3829, #3828, #3830
- The tfilters facets are counted from the products the visible filter keeps, and each feature and attribute facet reads in its own mode. #3830
- Front sale elements are priced in the currency being browsed, not the shop default. #3835
- Thelia forms can opt into stateless CSRF tokens, so a cached product page no longer rejects the first add-to-cart of a fresh visitor. Session tokens stay the default. #3825
- A payment return reaches the checkout routes Thelia 3 declares instead of Thelia 2 route names. #3836
- A parser rendering outside HTTP (mail from a command, PDF from a cron) reports no request instead of crashing. #3827

## Performance

- The API bridge stops paying for data the serializer discards, memoizes and batches the rewritten url lookups, and reads the config table, the default country and the active languages once per request; to-many relations of a collection load in one query each. The demo home went from about 1400 SQL queries to about 150. #3812, #3813, #3814, #3823, #3839, #3844
- The resource addons aggregate in front of the serializer metadata cache, so `cache:warmup` no longer strips them from API responses. #3834

## API

- A write answers with the translation it saved, not the one it replaced. #3831
- Thelia forms build from the injected form factory builder, so form extensions registered through `thelia.forms.extension` apply again. #3832
- The api documentation page wears the Thelia colours, title and version. #3853

## Back office

- Submitting the admin login while a session is already open redirects to the requested page instead of erroring. #3822

## Install and update

- Environment overrides stay out of the shared config cache, and the first install run wires the themes it was given. #3859, #3852
- The email template configuration lives under the single name every shop reads; the update script carries a value stored by a beta over. #3858
- The install skips the Sass build when no active theme ships Sass sources. #3842
- An order export totals an order once, whatever its number of tax and coupon rows, and totals the exported orders the way they were invoiced. #3848, #3843
- The `nl_NL` language Thelia 2 shipped is seeded again, eight languages in all. #3851
- PHP is required as `>= 8.3 < 9.0` everywhere the bound is checked, and the test suite runs on PHP 8.3, 8.4 and 8.5.

## Project

- `SECURITY.md` is a coordinated vulnerability disclosure policy with an incident response process, and every release ships a CycloneDX SBOM.
- The yaml config and the twig themes are linted on every CI run, after the propel models are built.
- The `thelia/config` and `thelia/setup` packages declare a description and a license, so `composer validate` passes on both.

# 3.0.0-beta5

8 commits since 3.0.0-beta4. The version number follows the update script this release ships, `setup/update/sql/3.0.0-beta5.sql`, which adds the legal identifier columns to the address, cart address and order address tables.

## Orders and invoicing

- The rounding rule an order is totalled with is configurable. `order_rounding_mode` keeps the historical unit-price rounding as the default, and a shop can opt into rounding the line totals instead. A console command switches the mode, reports how the figures of existing orders would move, and freezes the totals of the orders placed before the switch. The api exposes order unit amounts with the precision the order total uses. #3801
- A business address carries the legal identifiers electronic invoicing asks for: a company registration number and a VAT number, entered on the address, copied to the cart address and frozen on the order address, next to the company name they identify. The format is checked only on a value that was actually typed, and is country-aware. Neither identifier is ever mandatory and existing rows stay NULL, so nothing is required retroactively. #3798, #3804

## Front office

- Checking several values of the same feature filter widens the product list instead of emptying it: the values of one feature are OR-ed together, distinct features still narrow the list. #3810
- A rewritten url that spells out a path keeps its separators instead of losing them to the url sanitizer. A shop that wants flat urls can still forbid the slash through the configuration key. #3809
- The front controllers point at the router service and the routes a Thelia 3 install registers, so their redirects resolve instead of failing when a visitor reaches them. #3802
- A live component renders again: the Thelia view listener no longer claims the default render action of a component as an unknown view and answers 404 before the component is rendered. #3798

## Emails

- A mail message that has no template file renders the body stored in the database with the default parser, instead of being silently lost. #3803

## Install

- A fresh install of the development repository resolves again: the version of the `core/` path repository follows the release, and the bundle list no longer registers an asset bundle nothing installs. #3799

# 3.0.0-beta4

30 commits since 3.0.0-beta3. The version number follows the update script this release ships, `setup/update/sql/3.0.0-beta4.sql`. That script carries no database change: every fix of this cycle lives in code, and the file exists so that the updater finds a script matching the version marker instead of replaying the whole history.

## Updating a shop

- The update loop runs on the connection Propel hands out, and `setup/update.php` bootstraps on a thelia-project layout: updating an existing shop works again. #3769, #3770
- The backup taken before an update restores, where NULL values used to be dumped as empty strings, and it is allowed when `memory_limit` is unlimited instead of being refused outright. #3778, #3792
- An update run is reported for what it did instead of a phantom transaction error, the script aborts cleanly and exits non-zero when stdin gives no answer, and a missing backup file no longer breaks the run. #3776, #3768, #3759

## Installing a shop

- A fresh install serves its first page: `bin/install` creates `var/translations`, an AssetMapper path that `symfony/ux-translator` registers but never creates at boot. #3791
- The back office stylesheet is built during install, now that the `default-twig` theme ships on AssetMapper with sass-bundle: no npm anywhere any more, Node.js is no longer a prerequisite. #3795
- The `sql_mode` verdict cached during install is read from the server configuration, not from the session that computed it, so web requests get the session mode they need on MySQL, and `STRICT_TRANS_TABLES` stays in the session mode on both engines. #3793, #3782
- `composer/installers` 2.x is accepted, and `thelia/setup` and `thelia/config` declare a branch alias so their development line resolves. #3781, #3790

## Front office

- An unknown front office path answers 404 instead of 500. #3762
- A redirect lands on the domain of the requested language, and a rewritten url keeps its query parameters when it switches language. #3775, #3771
- SVG images are served as they are instead of being handed to the raster image pipeline. #3761

## Modules

- The module refresh keeps going when one module raises a PHP error, and resolves the descriptor path of a module before the refresh can fail on it.
- A generated module no longer ships a deprecated `routing.xml`. #3766

## Console and internals

- Deprecation logs stay out of the production error log. #3764
- The three worst-rated legacy classes were split into smaller units, without a change of behaviour. #3759
- Tests cover the virtual product download link and route, guard the core against deprecated `Request::get()` call sites, and assert the theme render instead of skipping it once the theme vendors are installed. #3763, #3765, #3756, #3757
- The Readme documents the AssetMapper asset builds, front and back, and carries the build, release and stack badges. #3789, #3796, #3760

# 3.0.0-beta3

118 commits since 3.0.0-beta1. The version number follows the update script this release ships, `setup/update/sql/3.0.0-beta3.sql`, so that a fresh install does not read itself as out of date.

## Themes

- A theme declares in `config/views.yaml` the root templates that are views rendered by a controller, not pages. The file was read but its content was ignored, so every root template of a theme stayed reachable through a url made of its own name. A theme that ships no such file keeps the previous behaviour. #3617

## Customer data

- The core can anonymise an account and export the personal data it holds. It dispatches `CUSTOMER_ANONYMIZE` and `CUSTOMER_PERSONAL_DATA_EXPORT`, ships a console command for each, and a module adds its own sections to the export through a provider interface. #3588
- An anonymised account is marked as such, and an order outlives the module it was paid or shipped with. #3692, #3713
- The admin log no longer keeps the identity of a customer erased by an anonymisation. #3719
- The form firewall records that kept ip addresses forever are purged. #3684

## Store settings

- The legal identifiers of the shop have one configuration key each, instead of a single free-text field, which is what electronic invoicing asks for. The former key is kept and still read. #3748

## Shipping and taxes

- Each delivery module can carry its own postage tax rule. #3664, #3700, #3727
- The postage tax of a mixed cart is split between the rates the cart carries. #3721
- `cart.postage` and `order.postage` now have the same meaning, and the postage estimate is read as the object it is. #3698, #3683
- The tax calculator is replaceable through a factory service, and the tax discount helpers are replaceable, their static entry points deprecated. #3587, #3647
- The customer discount rate is stored on the order and handled as the decimal it is. #3532, #3542
- A cart discount is left untouched when nothing in the cart is taxable. #3612
- The tax factor cache is indexed on the order or cart it was computed for. #3596

## Virtual products

- The virtual document of a sale element is stored in its own table, exposed on the api, carried when a product is cloned, and persisted on product update. #3720, #3687, #3691, #3550
- A virtual download is reported only when the order has a virtual document. #3545
- The virtual flags of an order product are exposed on the front order payload. #3677

## Modules

- A module is upgraded in place instead of being deleted and reinstalled, and stays activated when its upgrade is refused. #3699, #3671
- Hooks are registered on install only, not on every module refresh, and a module can declare the position of its hooks. #3710, #3585
- `hook:clean` keeps the hook positions and the ignored hooks. #3561
- Deleting a module removes the exports and imports it leaves behind. #3670
- The back office tells the admin to deactivate a module that an order still references. #3548

## API

- An item is named after the surface the request was served from. #3738
- Upload constraints are published read-only on the file resources, the shop upload policy applies to api uploads, and the upload endpoints receive their parent item. #3643, #3637, #3636
- The front address endpoints are usable and safe, a single customer title can be read, and the cart address fields answer with the cart address they point at. #3733, #3734, #3716
- Address ownership is enforced on `GET /front/account/addresses/{id}`. #3448
- The folder parent id is exposed instead of a boolean. #3618
- `OrderProduct.virtualDocument` is typed as a string, and a null price is returned as null instead of being rounded. #3541, #3553

## Security

- Lost password requests and account activation code requests are rate limited, per address and per client. #3665, #3656
- The activation code is mailed with a subject and a usable link on registration. #3672
- An admin session is denied when the admin account was deleted. #3456
- An upload policy applies to every file upload and is configurable per shop, and the declared import formats are enforced on the uploaded file. #3582, #3597

## Install, update and seed

- `setup/update.php` runs again on the Thelia 3 line, the update chain resumes from the closest known version, and the columns added after the 3.0.0-beta1 tag are migrated. #3579, #3500, #3566
- The running version is written in the database on a fresh install, and the jwt key pair is generated by `bin/install`. #3577, #3576
- `generate:sql` is runnable again and the seed is reproducible; the update script templates nothing renders were dropped. #3735, #3737
- A fresh install serves its first page: `bin/install` builds the assets the active theme needs, and the bundle list no longer names a package nothing requires. #3749
- The shipped translations are seeded when a language is added, and the seed sources use the Twig syntax the mailer renders. #3718, #3726
- The seed carries the ISO 3166-1 countries that were missing, the French departments as states of France, the ISO 4217 numeric code on currencies, and the full ISO 3166-2 code as a computed field. Several outdated seed values were corrected. #3557, #3536, #3549, #3531, #3529, #3567, #3660, #3690, #3454
- A country can carry states without requiring one, and the address forms no longer offer a hidden state. #3723, #3706
- A random `APP_SECRET` is generated when none is set, and a missing one is detected from the env files.

## Front office

- A rewritten url is never redirected to itself when the language domain is missing or is the current one, and the current page is kept when switching to another language domain. #3630, #3506, #3504
- The stored rewritten url is handed back, and the url of a deleted object answers 404. #3615
- Rewritten urls are sanitized on insert. #3507
- Invalid coupon codes are removed from the cart session, coupons are consumed when the payment is confirmed rather than when the order is created, and cart item prices and special offer status are refreshed when a cart is restored. #3499, #3525, #3526
- `search_mode=any_word` supports multi-word searches in `search_in`. #3473
- `Customer::getLocale()` no longer fatals when the account has no language. #3688

## Emails

- Customer emails are rendered in the customer language when they are sent from the back office. #3543
- The parser template definition is restored when mail rendering fails. #3539

## Errors and logging

- Uncaught exceptions are logged before the error page stops event propagation. #3484
- The transaction is rolled back when a non-Exception error escapes an action. #3613
- An unknown back office template answers 404 instead of 500. #3573

## Exports and imports

- Every order is exported when no date range is given, and the command can supply one. #3650
- Old export cache files are purged before each export. #3501
- The columns an import expects are exposed so a csv template can be built. #3598
- The shipping tax rule title is exported as text, and the delivery country in its own column. #3689

## Performance

- The tfilters facet values are aggregated in the database. #3653
- The category child id cache is indexed on the depth it was walked with. #3611
- The Propel schema is kept when a cache clear cannot have changed it. #3600

## Console and internals

- Console commands are registered with `addCommand()`, deferred cache clears run from the console, and Thelia's own cache command is reachable. #3638, #3620
- The trusted proxy and host parameters are converted to what `Request` accepts. #3649
- Declared public visibility is kept when the PSR-4 registration redefines a service, and the dead service declarations the Thelia prototype load overwrites were dropped. #3708, #3652
- Thelia services stay reachable from the test container, and the http smoke suites fail on a broken page. #3639, #3666
- The tracked env, bundles and phpunit files match what the recipes install. #3651
- A custom order status can declare the canonical status it stands for. #3533

# 3.0.0-beta1

Thelia 3 is a major version. Main changes:

- PHP 8.3 minimum, Symfony 7.4 LTS
- API Platform 4.3, installed standalone
- New back office built with Twig (`thelia/backoffice-default-twig-template`), enabled by default
- New front office template Flexy (`thelia/flexy`), built with Twig and Symfony UX
- Email and PDF templates rendered with Twig (PDF generation through dompdf)
- Smarty stays available through the TheliaSmarty module for existing templates
- Propel models generated with native PHP types

The 2.6.x line is maintained on the `2.6` branch.

# 2.5.5
- #3267 Fix wrong .env location in TinyMCE filemanager config
- #3263 fix: better get current locale
- #3261 Bump cross-spawn from 7.0.3 to 7.0.6 in /templates/frontOffice/modern
- #3258 fix : alt and title in image
- #3254 Bump http-proxy-middleware from 2.0.6 to 2.0.7 in /templates/frontOffice/modern
- #3249 feat(ci): use git deploy
- #3248 fix(ci): preprod only on main
- #3247 Bump express from 4.19.2 to 4.21.0 in /templates/frontOffice/modern
- #3246 Bump axios from 1.1.3 to 1.7.4 in /templates/frontOffice/modern
- #3245 feat(ci): put in place ci
- #3242 Fixed rounding in taxes and taxed prices caclulation
- #3241 autofill contact form if user is a customer
- #3240 Fix/lang url
- #3230 forgot a rounding
- #3228 fix : rounding in cart and order
- #3226 Fix attributes and path commerce guys address
- #3221 Feat/payment modules
- #3220 Count in admin
- #3218 Fix Export product TTC
- #3214 Feat: add php Thelia loop:info command
- #3213 Show menu bar option
- #3212 Allow feature free text value to be set to 0
- #3208 Give the possibility to modify the PDF filename
- #3205 Update order-edit.html
- #3201 Fix a wrong loop instantiation (new + init instread of new)
- #3200 Update utils.php
- #3199 Fix uploaded file mode
- #3198 fix: image source in content card
- #3196 Bump express from 4.18.2 to 4.19.2 in /templates/frontOffice/modern
- #3195 Update CustomerController.php
- #3194 Update BaseCachedFile.php
- #3193 Update FolderBreadcrumbTrait.php
- #3192 Update CatalogBreadcrumbTrait.php
- #3191 Update CatalogBreadcrumbTrait.php
- #3189 Update FeatureAvController.php
- #3188 Update Product.php
- #3187 Bump webpack-dev-middleware from 5.3.3 to 5.3.4 in /templates/frontOffice/modern
- #3186 Fix Bo pse attribute value display when product doesn't have template
- #3185 Bump follow-redirects from 1.15.2 to 1.15.6 in /templates/frontOffice/modern
- #3183 Fix bad "setContainer" call on Symfony AbstractController
- #3182 Adding products & sub categories count by categorie
- #3179 Allow to modify pse from psesByProduct plugin by event
- #3175 Add symfony debug bunudle
- #3174 Fix inverted condition in ProductTaxedPricesExport
- #3173 Update BaseHook.php
- #3171 Fix order event not being dispatched if previous dispatch stop propagation
- #3170 Fix bad select values for coupon who remove postage
- #3169 fix: change default tttl for apache mod_expires
- #3159 Update categories.html
- #3158 DockerFile: Php image changed to php:8.2-fpm-alpine
- #3155 Mon Profil > Mon profil
- #3154 Adding Taiwan SQL
- #3153 Adding Taiwan locale
- #3147 Bump semver from 5.7.1 to 5.7.2 in /templates/frontOffice/modern
- #3146 Bump word-wrap from 1.2.3 to 1.2.5 in /templates/frontOffice/modern

# 2.5.4
- #3145 Feat Change Thelia version 2.5.3 to 2.5.4
- #3137 Fix translations countries
- #3134 Fix missing routing parent call
- #3129 Fix TinyMce file upload
- #3128 Fix backoffice breadcrumb for depth > 1
- #3126 Feat Add array key on loop result add row method
- #3122 Fix error message in preview mail
- #3121 Feat Update webpack.config.js
- #3120 Fix external-schema path in cached model generation
- #3118 Fix docker root user
- #3080 Feat Add encore_entry_preload_script_tags smarty function
# 2.5.3
- #3117 Improve unmatchable condition message
- #3116 Prevent many "NPE may occur here" phpstorm EA warnings
- #3115 Fix orderProduct rounding
- #3114 Remove twitter feed
- #3113 Fix: Contact form body + add translations
- #3109 Improve asset manifest path loading
- #3106 Fix autowiring for coupon type
- #3105 Fixed refresh crash if update directory is missing
- #3104 Update Symfony components to 6.3
- #3103 Fix autoconfigure for Coupon condition
- #3098 Prevent error on index.php in public directory
- #3097 Fix for old form who are not services
- #3095 no content seo on page 2
- #3094 Add tax engine as service and allow new tax type by module
- #3093 Allow autowiring in loop constructor
- #3092 Replacement of the superglobable by in services.php
- #3091 Allow to add autowired service in form construct
- #3090 Fix manifest path when not accessible from URL (docker)
- #3082 Fixed HookNavigation module
- #3081 Update MailingSystemController.php - testAction
- #3079 Fix format_money remove_zero_decimal parameter implementation
- #3078 Send proper event type when confirming customer account creation
- #3074 Use the PDO connection instead of the wrapped connection
# 2.5.2
- #3072 Allow to hide smarty "undefined" errors
- #3071 Better module configuration route check
- #3068 Update Symfony dependencies to 6.2
- #3064 Fix wrong mail content type
- #3063 Fix csv serializer
# 2.5.1
- #3057 Fix current view
- #3056 Feat/new frontoffice template
- #3055 Add smarty plugin to prefetch js assets
- #3054 Add isInFolder and isInCategory
- #3053 Fix doc links
- #3052 Apply resize to all layers and prevent flatten to keep animation
- #3051 Add pre order pay total calculation
- #3049 Change smtp password field type + add warning message
- #3048 Licences
- #3047 Fix smtp with special chars
- #3046 Reset html2pdf to spipu vendor and fix his version
- #3045 Add mailhog to docker
- #3044 Fix tax engine getter when session is null
- #3043 Fix versions in composer.json
- #3042 Move the product visibility switch to inner toolbar
- #3041 Disable always debug for update script
- #3040 Remove default debug log on propel init
- #3039 Template configuration consistency
- #3037 Fix remote smtp is disabled and no dsn in env
- #3036 Fix module config button for route in routing.xml
- #3035 Update FrontUtils
- #3034 ApiUtils accessible globaly on window object
- #3032 Added missing hooks in modern layout.tpl
# 2.5.0
- #3020 Item image edition hook
- #2979 Upgrade pdf invoice template
- #2974 Feature symfony encore
- #2968 Autowire Hooks
- #2964 Add image size to the loop
- #2962 Fix svg render function when using absolute url
- #2960 Carousel: add format argument
- #2957 Allow to override config in .env
- #2951 Add a function to erase a customer password
- #2949 Add a smarty block to display a component
- #2948 Better phone and cellphone input validation
- #2944 Add WebP compatibility
- #2932 Improve Thelia version list in back office
- #2918 Change session path to be more symfony compliant
- #2909 Handle exif rotation meta-data
- #2908 Add weight in smarty plugin pse
- #2906 Fix filterByIsEnabled in Coupon
- #2902 Change module skeleton to add update function and external-schema
- #2891 Move propel cache to specific env cache directory
- #2888 Add database configuration to .env
- #2879 Add pagination for order product list on order edit page
- #2874 Add infinite Scroll if complex_pagination is set in BO
- #2872 Add untaxed promo price in smarty plugin
- (Multiple PR) Update Symfony, Propel and Smarty to their latest release
# 2.4.5
- #2834 Add svg support
- #3015 RestoreCurrentCart also restore currency
- #3014 Fix docker for 2.4
- #2909 Protecting content from preg_replace errors
- #2858 Adding IDs in product SEO export
- #2846 Change link tag and append javascript init on order payment gateway
- #2841 Fix Spelling Mistakes
- #2832 Fix export with no date
- #2831 Fix case where lang is null
- #2830 Fix language when multi domain is enabled
- #2828 Fix wrong id in ProductSaleElementsDocument Loop
# 2.4.4
- #2821 Fix can set not active lang in front office
- #2820 Add translations page for customer titles
- #2819 Add a more modern template for Thelia front office
- #2818 Update Smarty and Markdown
- #2817 Update email-layout.tpl
- #2815 Fix license to be detectable by github
- #2814 Fix export end date calculation
- #2813 Fix csv export for multiline
- #2812 Export locale
- #2810 Removed wrong parameter in findOne()
- #2808 Add localPickup as delivery mode allowed list
- #2807 Add i18n for HookAnalytics configurations
- #2801 Add a command to switch the front template from CLI
- #2800 Fix missing state in CartPostage getDeliveryInformation
- #2799 Deep cloning of template definition
- #2797 Added template type to template paths cache cache key
- #2796 Fix delivery when state is null
- #2795 Fix new delivery with state interface
- #2794 Fix filter by product_image_id loop parameter
# 2.4.3
- #2792 Add GithubActions
- #2791 Fix compatibility to composer 2
- #2790 Fix state not checked in deliveries modules
- #2788 Fix issue #2787 TinyMce add link to img doesn't work
- #2785 Add config value to disallow module install by ZIP
- #2784 Fix TinyMce - display preview thumbs in a subfolder
- #2783 Fix state tax in product loop
- #2782 Fix typo in base tax rule names
- #2781 Improved the readme file
- #2780 Fix a bug where the path isn't correct if the template is in a directory
- #2779 Force return to page 1 after changing the limit of displayed products…
- #2777 The checkbox not appear on the product page - Tab Image
- #2776 Fix issue #2516 loop search_in param doesn't work
- #2775 Added tweeter feed to admin home
# 2.4.2
- #2773 Add description to module composer skeleton
- #2772 Update default config values
- #2771 Better default tax rules names
- #2770 Add shared option for services (from SF 2.8)
# 2.4.1
- #2765 Tax and Taxed price variables are now rounded in OrderProduct loop
- #2764 Fix MoneyFormat when have space in number
- #2763 Improvement on delivery events
- #2762 Fix total prices and taxes in order edit page
- #2761 Improve DeliveryPostage event to get more data
- #2760 Improve Pickup locations
- #2758 add a new event MODULE_DELIVERY_GET_PICKUP_LOCATION
- #2757 Fix model generation at module activation
- #2756 Fix Url are not rewritten if no locale in url
- #2754 Fix remove zero decimal on number > 1000
- #2752 Order by alpha_reverse returns an error in feature-availability loops
- #2748 Upgrade docker compose to a more mordern stack
# 2.4.0
- #2740 Fix defaultErrorFallback templateDfinition replacement
- #2739 Fix ignored_module_hook table update
- #2738 removed versionnable from schema example
- #2737 Add php < 7.4 requirements
- #2736 Optimized exports with JSON cache file and SQL request
- #2735 Tax calculation fixes, revamped
- #2734 Use select instead of input fields to choose template in B.O configuration parameter
- #2733 Carousel module improvements
- #2732 Sales are now considered done a invoice date
- #2731 Fix #2693 contents url on search page
- #2730 Fix issue #2698 bug on sales management
- #2729 Discount field is no longer require in CustomUpdateForm
- #2728 Fixed casperjs path
- #2724 Better discount calculation for untaxed prices
- #2721 Fix template delete issue
- #2718 Bump symfony/security from 2.8.47 to 2.8.50
- #2717 Fix coupon condition matching
- #2716 New reference related parameters to order loop
- #2715 Fix bad success url for image form
- #2713 Bump symfony/http-foundation from 2.8.47 to 2.8.52
- #2712 Bump symfony/cache from 3.4.18 to 3.4.35
- #2710 Bump symfony/dependency-injection from 2.8.47 to 2.8.50
- #2707 Improve product edit
- #2706 Fix mailing export col names
- #2705 Move date filtering to query initialization
- #2704 Fix double "[]" on choice render multiple
- #2697 Fix missing event in isStockManagedOnOrderCreation
- #2696 Add ID and ORDER_PRODUCT_ID to order_product_attribute_combination loop
- #2695 An empty cart is not a virtual cart
- #2691 Modules documentation display improvements
- #2687 Added a findAllChildId() method
- #2685 Added arrow navigation to documents and images management
- #2683 Fix tax rule collection query build when a state ID is passed to getTaxCalculatorCollection()
- #2681 Fix I18n when strictly mode is enable and only one I18n is present
- #2676 Fix Tlog on reponse when ConfigQuery is not generated on cache
- #2677 Profile management improvement
- #2673 Added quantity parameter to "Added to cart" popup url
- #2672 Improved import/export loops
- #2671 A 'change.pse' event is triggered on PSE value change
- #2670 Add company on BO customer address information
- #2665 Fix bad translation key
- #2664 Add BO brand search
- #2663 Improve SHOW_HOOK
- #2661 Fix issue #2660
- #2659 Improved ajax management in CartController
- #2658 Customer email language fix when sent from the BO
- #2657 Add option to show/Hide stats bloc
- #2655 Update var name error MailerFactory.php
- #2651 Allow to load tax rule without country
- #2650 Fix attribute-edit.html smarty error
- #2649 Docker & Docker compose update
- #2648 Fix #2647 Wrong edition URL in message template
- #2646 Fix #2592 Add Delivery address in order loop search in
- #2645 Add new event on contact submit
- #2644 Change two redirection from 302 to 301
- #2642 Fix missing parent preSave and postSave in Models
- #2640 Update address-update.html
- #2638 Remove Tlog in Propel init
- #2637 New "visible" parameter to pse loop
- #2634 Add phone on create customer modal
- #2633 Update propel dependency
- #2630 Change travis configuration, composer propel repo, root-namespace special compiled PHP functions
- #2629 Improve invoice and delivery interface
- #2628 Fix bo search order status color
- #2626 Front template improvements
- #2625 Disabled output compression when generating site map
- #2624 Exclude base_url from URL parameters
- #2623 Fix Tax calculator on country with state
- #2622 Propel schema generation is now protected from concurrency
- #2621 Add sort options to PSE loop, and allow to return all PSE
- #2618 Fix smarty cache default value, add country and customer_discount
- #2617 Added missing argument 'code' to the Coupon loop
- #2616 Allow use of CDN (e.g. alternate URL) on assets and documents
- #2615 feature_values filter is now working in Product loop
- #2614 Shipping zone configuration improvement
- #2613 Pagination fix
- #2611 Fixed loop arguments cache initialisation
- #2610 MailerFactory::send() is now wrapped in an exception handler
- #2609 Order details improvements
- #2608 Fix required fields for form smtp configuration
- #2607 Fix postage update when cart or coupon changes
- #2606 Added 3 new outputs to order loop
- #2605 Fix wrong order total (issue #2604)
- #2603 Added tax rule ID parameters to product loop
- #2602 Shipping zones button is no longer extra small in module list
- #2600 Check if symlink() is working when installing Thelia
- #2595 Fix Issue #2504
- #2593 Add css class "pse_id_field"
- #2590 Fix non-numeric values in PDF templates
- #2589 Added invoice-date order criteria
- #2587 Add cache for loop ArgDefinitions
- #2586 Fix for #2505 BackOffice dashboard refresh button
- #2585 Improve propel cache
- #2584 Fix for getting choices options in forms
- #2582 Fix loop feature, filter template
- #2581 Composer remove useless dependency ramsey/array_column
- #2580 Fix module postActivation with new propel integration
- #2579 Composer remove symfony/icu on thelia core
- #2577 Set the error URL of the payment form
- #2576 Add deprecated model event
- #2575 Remove symfony/icu
- #2574 A missing hook will throw an error in dev mode only
- #2573 BO UI Fix btn edit content
- #2571 Fix thelia migration 2.3.4 -> 2.4.0-alpha2
- #2570 Fix count null value php7.2
- #2569 Prepare version 2.4.0-alpha2
- #2568 Implementation symfony dotenv
- #2567 fix invalid exception
- #2566 Update composer file core
- #2565 Change Thelia dev ip protection
- #2564 Added call to parent method in model's event dispatching methods
- #2563 Removed all round() from the code
- #2561 Order status management improvement
- #2560 Lang should be active and currency visible to be used in front office
- #2558 BO UI renderer btn create
- #2557 BO UI Add possibility to remove btn text
- #2556 Update propel with event dispatcher
- #2555 The 'zip' extension is required to install modules
- #2553 PHP 7.2 forms buildForm() signature fix
- #2552 Minor back-office UI improvements
- #2551 Fix #2525 microdata
- #2547 BO new buttons integration
- #2546 Undefined loop should be in the loop stack
- #2545 Customer preferred language selection
- #2544 Fix constants propel deprecated
- #2543 Changed Travis CI config to use trusty distribution
- #2542 Smarty upgrade to version 3.1.33
- #2541 add remove_zero_decimal parameter
- #2540 Add gitignore .DS_Store
- #2538 Minor code style fixes
- #2537 test if the module exists on the file system before generation cache
- #2536 Propel generation path fix
- #2535 Fix not countable args
- #2534 Composer update dependencies, fix symfony/var-sumper required version and add polyfill php7.3
- #2533 Fix an infinite loop when the cache is cleared
- #2532 Add url sitemap.xml
- #2528 Patch for PRODUCT page
- #2524 wrong class name on Contact subject field
- #2522 Add email with mailto directly on order
- #2521 Add a new export "product I18n"
- #2519 Added ordering by PSE reference in PSE loop
- #2518 Fixed multiple times the same line in results
- #2517 fix/choice-render-multiple
- #2512 add missing formError use on 2.3 branch
- #2509 A "tinymce-editor-setup" event is sent when TinyMCE is ready
- #2507 Fix sale activation after sale update
- #2503 Added an explanatory message to disconnected exception
- #2502 Added category and brand ID in sidebar hooks
- #2501 PHP 7.1 compatibility fix in ExportHandler
- #2500 Fix newsletter unsubscribe/subscribe
- #2499 Using better headers to generate PDF response
- #2498 Fix for PHP 7.1 warning A non-numeric value encountered
- #2497 Remove unnecessary openssl extension install step
- #2495 Prevent setting the only default PSE to non-default
- #2494 Fixed Carousel module translations
- #2493 Keep product price & information when deleting the last PSE of a product
- #2492 Removed useless notice log
- #2489 fix order color issue in customer edit form
- #2487 Update composer.json of Thelia core

# 2.4.0-alpha2

- #2486 Add compatibility with php 7.2
- #2486 Update to Symfony 2.8.35
- #2486 Add Symfony VarDumper for dev environment
- #2486 Update to Propel Alpha 8, special thanks to @bcbrr
- #2486 Update to Html2Pdf 5.2
- #2483 Fix color status in search order
- #2482 Fix FreeOrder: round total amount to avoid problems with floats

# 2.4.0-alpha1

- (related to #2266) Fix #2226 : Bad parsing of web version in db update script
- (related to #2265) Fix #2225 : Wrong version displayed in db update script
- (related to #2264) Fix #2263 : check php extension "dom" is installed
- (related to #2261) Cast position_delegate virtual column to number in product loop
- (related to #2259) Coupon - fix cart contains products & cart contains categories conditions
- (related to #2257) Coupon - fix order coupon amount
- (related to #2256) Coupon - add available on special offers in remove x amount type
- (related to #2255) Moved php shebang in the right file
- (related to #2254) Add parameter "module_code" to "modules.table-row"
- (related to #2251) Remove a forgotten debug instruction
- (related to #2250) Fix hook register listener that throws unucessary exceptions
- (related to #2249) Fix identical queries in the productSaleElement loop and the Product loop
- (related to #2243) Fixed and optimized content and product loops
- (related to #2240) Fixes #2229 : bad resource code in MailingSystemController class
- (related to #2239) Fixes #2233 : customer profile update
- (related to #2238) New method to save order transaction ref
- (related to #2237) Fixed cancelPayment method in BasePaymentModuleController class
- (related to #2235) Add amount in order coupon loop parse results
- (related to #2232) Moved to container-based infrastructure for Travis CI
- (related to #2231) Fix #2215 : loop pagination cache
- (related to #2230) Hook fixes
- (related to #2227) Fix for two problems with CART_FINDITEM event processing
- (related to #2224) Added simple message processing to MailerFactory
- (related to #2222) Fix duplicates in country loop when used with "with_area" argument
- (related to #2221) Completed default email template FR and EN translations
- (related to #2220) French translations
- (related to #2219) Fix coupons issues
- (related to #2217) Protected/hidden modules
- (related to #2214) Fix for #2213 : Nesting loops with the same argument set is now working
- (related to #2208) Fix missing model on LoopResultRow
- (related to #2207) Add delimiter and enclosure for header insertion
- (related to #2206) Add reset array pointer if $data is an array.
- (related to #2205) Fixed sale edit form
- (related to #2204) Add isEmpty(), to check if $data is empty.
- (related to #2203) Check if $error exist, specific for submit type
- (related to #2202) Fix currency creation modal (The currency field is missing in the html template)
- (related to #2201) Deprecated class NotFountHttpException because typo and removed deprecated classes
- (related to #2198) Cancel coupon usage on order cancel
- (related to #2197) Pagination of coupon list
- (related to #2191) Update BO typo
- (related to #2190) Home stats improvements
- (related to #2189) Huge performance improvement in feature-availability loop
- (related to #2188) A more effective way to solve issue #2061
- (related to #2187) Merge versions 2.1.10 2.2.4 2.3.2 in master branch
- (related to #2181) Fix CSV export cached file size
- (related to #2178) Add a coupon type to offer a product
- (related to #2174) PSR-6 + thelia.cache service and smarty cache block
- (related to #2173) Fix customer discount apply on backoffice
- (related to #2171) Fix sql syntax in setup/update/tpl/2.4.0-alpha1.sql.tpl
- (related to #2170) Fix #2166 : array to string conversion when php setup/update.php
- (related to #2168) Router redirect to last rewriting_url
- (related to #2167) Add global variable `app` to Smarty
- (related to #2166) Fixed the update process when thelia.net is out of order
- (related to #2165) Add replyTo parameter in mailer factory
- (related to #2164) Add confirmation email option after customer creation
- (related to #2163) Update fr_FR.php
- (related to #2161) State Fixes
- (related to #2160) Added missing home.block 'class' parameter
- (related to #2157) Prevent an infinite loop in new product dialog
- (related to #2155) Injects versions 2.1.9 2.2.3 2.3.1 in the master branch
- (related to #2154) Test range dates exists before testing type
- (related to #2153) Lighten placeholders color
- (related to #2150) Fix form and validator translations
- (related to #2149) Fixed status_id parameter access
- (related to #2148) Added search by EAN code to product sale elements loop
- (related to #2147) Fixed help text display if show_label is false
- (related to #2146) Fix search in i18n fields when backend_context=1, and search improvements
- (related to #2145) Fix for taxes & tax rules description display in Taxes rules page.
- (related to #2144) Fix sql_mode
- (related to #2143) Change order_adress in account-order
- (related to #2142) Force utf8 on thelia update
- (related to #2139) Start page correction
- (related to #2135) Fix ressources check for translation view
- (related to #2133) Add ORDER_UPDATE_TRANSACTION_REF event
- (related to #2132) Fix change default category and default folder
- (related to #2129) Fix order export date interval
- (related to #2128) Fix checkout issues
- (related to #2127) Fix for 2.3.0 BC break.
- (related to #2125) fix construct in GenerateRewrittenUrlEvent
- (related to #2123) Init Version 2.4.0-alpha1
- (related to #2109) Module routers priority improvement (issue #2108)
- (related to #2107) Add create function for AlphaNumStringType argument
- (related to #2106) Added order-invoice form hooks
- (related to #2093) Fix #1662 add of hooks in pdf email and account-order
- (related to #2082) Fix issue #2003 : product and pse ref in invoice template
- (related to #2081) Order Status


# 2.3.3

- (related to #2243) Fixed and optimized content and product loops
- (related to #2240) Fix #2229 : bad resource code in MailingSystemController class
- (related to #2239) Fix #2233 : customer profile update
- (related to #2237) Fixed cancelPayment method in BasePaymentModuleController class
- (related to #2231) Fix #2215 : loop pagination cache
- (related to #2230) Hook fixes
- (related to #2222) Fix duplicates in country loop when used with "with_area" argument
- (related to #2219) Fix coupons issues
- (related to #2214) Fix for #2213 : Nesting loops with the same argument set is now working
- (related to #2207) Add delimiter and enclosure for header insertion
- (related to #2206) Add reset array pointer if $data is an array.
- (related to #2205) Fixed sale edit form
- (related to #2204) Add isEmpty(), to check if $data is empty.
- (related to #2203) Check if $error exist, specific for submit type
- (related to #2202) Fix currency creation modal (The currency field is missing in the html template)
- (related to #2191) Update BO typo

# 2.3.2

- (related to #2182) Fix compatibility with sql_mode STRICT_ALL_TABLES
- (related to #2181) Fix CSV export cached file size
- (related to #2173) Fix customer discount apply on backoffice. The custome permanentr discount is also applied on the back office if the user is logged in front office
- (related to #2168) Fix router redirect to last rewriting_url
- (related to #2166) Fixed the update process when thelia.net is out of order
- (related to #2160) Added missing home.block 'class' parameter
- (related to #2157) Prevent an infinite loop in new product dialog
- (related to #2154) Add Test range dates exists before testing type

# 2.3.1

- (related to #2150) Fix form and validator translations
- (related to #2147) Fixed help text display if show_label is false
- (related to #2145) Fix for taxes & tax rules description display in Taxes rules page
- (related to #2144) Fix automatic configuration for the sql_mode
- (related to #2142) Force utf8 on thelia update
- (related to #2139) Start page correction for the loops
- (related to #2135) Fix ressources check for translation view
- (related to #2132) Fix change default category and default folder. Since the pull request #2066, it's no longer possible to change the default category of a product or the default folder of a content.
- (related to #2129) Fix order export date interval
- (related to #2128) Fix address state check in delivery cost estimation and fix login error due to symfony update
- (related to #2127) Fix 2.3.0 major BC break in Thelia\Core\Event\Order\OrderPaymentEvent
- (related to #2125) Fix construct in GenerateRewrittenUrlEvent

# 2.3.0

- #2121 Fix possible Compile Error in delivery loop
- #2117 Fix Admin update, the password is no longer required for update of an admin
- #2118 Module TinyMCE, fix the path for the Java uploader
- #2120 Fix {count} in search context, {count} doesn't work when searching (since 2.3.0 alpha-1)
- #2116 Updated translations from Crowdin
- #2110 Added a way to set specific date/time format for lang, fixed date/time format for fr_FR

# 2.3.0-beta2

- #2030 Fix ziparchive not found, add a message to prevent that the zip extension was not found on the server
- #2104 Fixed update function issue in Colissimo module
- #2096 #2103 Fix currency change, an exception was thrown if the currency does not exist
- #2097 Fixed and improved cancel order processing
- #2095 Updated translations from Crowdin
- #2092 Fix Module TheliaSmarty, replace the request service by requestStack service
- #2091 Fixed NO_ENGINE_SUBSTITUTION setting for MariaDB
- #2090 Fix GenerateRewrittenUrlEvent, add getters and setters
- #2084 Check if customer exist in coupon builder

# 2.3.0-beta1

- #2062 Remove composer dependency leafo/lessphp
- #2060 Fix BC, TaxRule action introduces a compatibility break
- #2080 Fix missing function `addoutputfields` in the loops
- #2078 Fixed checkbox and radio automatic rendrering. The "checked" status of checkboxes and radios was not correctly managed by form-field-attributes-renderer.html
- #2079 BackOffice : UX improvements on tablets, the right menu was too broad
- #2067 Fix esi render. The sub-request was not a Thelia request
- #2066 Fix the problem of position if a product or content in several sections and folders
- #2073 Use template default fallback in View Listener. Module views was not properly processed when the active front template is not "default"
- #2068 Fix customer edit view ACL, replace `update` by `view` for edit a customer
- #2063 Fix, when deleting a product with a free text feature value, the free text feature value was not removed
- #2058 Fix bug when sending the attribute combination builder form if the user had not selected attribute
- #2056 Fix UX bug on product list in the frontOffice, the grid icon or the list icon do not lock
- #2040 Fix bug when change image position on the module config page. The trait `PositionManagementTrait` was missing in `ModuleImage`
- #2054 Fix the update process for the Collissimo module

# 2.3.0-alpha2

- #1985 Add delivery and payment events `MODULE_PAYMENT_IS_VALID`, `MODULE_PAYMENT_MANAGE_STOCK`, `MODULE_DELIVERY_GET_POSTAGE`
- #2045 Moves the backOffice statistics in the new module HookAdminHome
- #2044 Add possibility to change number by default of results per page for the product list, the order list and the customer list in the backOffice
- #2042 Avoid having too many results in the backOffice search page
- #2021 Fixes hooks `mini-cart`, `sale.top`, `sale.bottom`, `sale.main-top`, `sale.main-bottom`, `sale.content-top`, `sale.content-bottom`, `sale.stylesheet`, `sale.after-javascript-include`, `sale.javascript-initialization`, `account-order.invoice-address-bottom`, `account-order.delivery-address-bottom`
- #2041 Fix possible circular reference for category tree and folder tree
- #2039 Disable the output of the url by the loops on the BackOffice
- #2034 Add column position in attribute combination table
- #2028 Fixed translation regexp prefix for templates
- #2027 Confirmation email when subscribing to newsletter, and subscription cancel page
- #2017 Add constraint of unicity in create and update hook form
- #2012 Checking MySQL version to set sql_mode automatically, this fixed the compatibility with MySQL > 5.6 for modes `STRICT_TRANS_TABLES`, `NO_ENGINE_SUBSTITUTION`
- #2009 Display PSE ref in backOffice order edit for the product list
- #2001 Check PHP version before trying to do anything in install process
- #1999 Fix Folder breadcrumb, the parent url was not good if you edit a picture in a folder or a content
- #1998 Add not blank constraint on zipcode in address create form
- #1988 Fix hide module-install if auth are not right in the BackOffice
- #1907 Administrators should now have an email address. They may use login name or email to log in the back-office. They could now create a new a password if they forgot it. New minimum_admin_password_length and enable_lost_admin_password_recovery configuration variable.
- #1962 Fix exception when cloning a product if the i18n in specific locale does not exist
- #1933 #2006 #2016 #2033 Upgrade Symfony 2.3 to Symfony 2.8
- #1995 Added order search options, improved search page in the backOffice
- #1994 Allow coupon in first cart step
- #1993 Fix the default language isocode link in backOffice languages page
- #1992 Add method to find category path `Thelia/Model/CategoryQuery::getPathToCategory`
- #1977 Fixed translation domain in NewsletterController
- #1980 Update database schema to increase module version field to 25 chars.
- #1971 #1973 Adds an address email to the administrator profile and adds the password lost functionality for administrators
- #1970 Add `CartDuplicationEvent` which provide both original and duplicated cart to listeners
- #1967 Module Colissimo : Replace country title by isoalpha2 in export for expeditor
- #1964 Fixed cart not deleted after an order placed
- #1960 Add events `CART_ITEM_CREATE_BEFORE` and `CART_ITEM_UPDATE_BEFORE`
- #1959 Add the ability to format an address by country
- #1907 Administrator email management and features
    - adds an address email to the administrator profile
    - This address email can now be used to login just like the login name
    - An administrator could now recover a lost password, just like a regular customer
- #1958 Fix missing success_url on Brand SEO update
- #1956 Fix UX right class in brand products pagination in the frontOffice
- #1948 Allow to define custom delimiter and enclosure char for CSV serializer
- #1947 Added a way to get category/product from related content ID
- #1946 Fix l'inclusion automatique of the TaxType class only if extension == php
- #1939 Add `visible` and `visible_reverse` values in Product Loop order argument
- #1936 Fixed the module name vefication for command `module:position`
- #1931 Add a optional parameters CC and BCC in method `\Thelia\Mailer\MailerFactory::sendEmailMessage`
- #1929 Mod: BaseController useFallbackTemplate set to true by default
- #1928 Hook DI alert messages thrown as exceptions in dev. mode
- #1926 Fix redirection after coupon consume
- #1923 Re enabled functional tests for back office
- #1922 Colissimo Move the prices from a json to a config
- #1921 Modules 'configuration' and 'hook' buttons behavior fix
- #1920 Fixed coupons conditions label translation
- #1917 Fixed translations bug in user mode with view only missing translations activated
- #1916 Fix upload document. The document title is missing after upload
- #1914 The module list in the translation page is now ordered by module code instead of module title
- #1913 Conservation the emails after unsubscribe on newsletter
- #1911 Add 'admin_current_location' arg for 'main.in-top-menu-items' Hook
- #1908 A fix for "terms & conditions" bootbox height
- #1906 Fix coupon create form data
- #1904 Update tinyMCE
- #1903 Added missing generateErrorRedirect()
- #1895 Add a link to the contact page in the front footer and update bootstrap
- #1881 Display only the zones affected to Colissimo in the backOffice
- #1853 Coupon, add condition match for cart item include quantity
- #1815 #1963 #1984 #1989 #1997 #2013 #2019 Import/export complete rework

# 2.3.0-alpha1

- #1907 Administrators should now have an email address. They may use login name or email to log in the back-office. They could now create a new a password if they forgot it. New ```minimum_admin_password_length``` and ```enable_lost_admin_password_recovery``` configuration variable.
- #1902 Update Colissimo export, add link to order and to customer, add package weight
- #1801 Fixed cart duplication conditions at user login/logout
- #1892 Add a name verification when creating a module with a command
- #1891 Add primary key in ```coupon_customer_count``` and ```ignored_module_hook``` tables.
- #1701 This PR improves the Order::createOrder() so that the method could be used to duplicate an order by re-using the delivery and invoice addresses defined in the original order.
- #1823 Add states/provinces concept. The objective of this PR is to separate states/provinces of countries. For now, the concept of states/provinces was managed in country model which was not the best way.
- #1878 Add module code in the lists of the BackOffice for a better understanding.
- #1832 Language improvement. Add the possibility to disable a language. It's possible to disable the language only for the front.
- #1851 Add in the module Tinymce, the possibility to choose in which text areas the editor will be used.
- #1840 Add the possibility to generate an url with the arguments ```router``` and ```route_id``` in the smarty function ```url```. Documentation ```http://doc.thelia.net/en/documentation/templates/urls-and-paths.html```
- #1872 Add next/prev buttons for orders and customers. Modify the loops of brands, categories, folders and contents so that the queries to get the next and previous objects are sent only when it is needed.
- #1850 #1859 Add hooks for email template
- #1845 Add price including taxes in the combination creation pop-up in the BackOffice
- #1868 Allow to open order-edit.html template with a specific module tab
- #1861 Add links to the appropriate pages
- #1860 Change version of Symfony Yaml components
- #1843 Fix smarty form_collection_field, a performance problem was introduced after this PR: #1613 because ​the Form::createView() method create all form view on each call.
- #1856 Convert order.invoice_date to datetime column
- #1852 Add the possibility to disable the generation of url for the loops, adds argument ```return_url``` in loops, the default value for argument ```return_url``` is ```true```
- #1857 Fix of hookblack : order.tab
- #1792 Update module Carousel, change the location of saving of the images
- #1844 #1848 Added hooks in the right column part of the edtion form of brand, content, category folder and product templates :
    - ```brand.modification.form-right.top```, ```brand.modification.form-right.bottom```
    - ```category.modification.form-right.top```, ```category.modification.form-right.bottom```
    - ```content.modification.form-right.top```, ```content.modification.form-right.bottom```
    - ```folder.modification.form-right.top```, ```folder.modification.form-right.bottom```
    - ```product.modification.form-right.top```, ```product.modification.form-right.bottom```
- #1835 Add the product combination in PDF delivery
- #1788 Remove all the AdminIncludes from the core modules.
- #1841 Add the possibility to create a product combination with several same attribute inside (2 colors in one product sales elements).
- #1830 Fix attribute title in the modal "create a new combination"
- #1780 Currency improvements. Add the possibility to disable a currency. Add the possibility to change the position of the currency symbol. Resolve #1446
- #1825 Add message if thelia project is not installed
- #1714 #1839 #1833 Hook improvements
    - Add new syntax to hook on a hook. Documentation ```http://doc.thelia.net/en/documentation/modules/hooks/index.html```
    - Add command ```php Thelia hook```
- #1824 #1829 Fix the admin home stats, On page load, the month sent to Thelia was bad
- #1821 Fix the value for constant ```AdminForm::LANG_DEFAULT_BEHAVIOR```, Resolve ##1820
- #1818 Fix BackOffice menu, hook block to integrate main link if it's used
- #1816 Fix the total price of cart if the items have a quantity greater than one, Resolve #1772, add new methods ```getTotalRealTaxedPrice```, ```getTotalTaxedPrice```, ```getTotalTaxedPromoPrice``` in the model ```Thelia\Model\CartItem```
- #1783 Fix product price exports. Resolve #1078 #1610
- #1808 Add customer's company in order mails and PDF
- #1780 Adds the ability to disable a currency and change the position of the currency symbol
- #1806 Fix the event dispatched before decoding of the import, ```TheliaEvents::IMPORT_AFTER_DECODE``` to ```TheliaEvents::IMPORT_BEFORE_DECODE```
- #1799 Fixed the redirection to rewritten URL
- #1725 Added new attributes and some aliases to the {cart} substitution
    - A new `weight` attribute is added, to get the cart total weight.
    - A new `total_price_without_discount` attribute is added, to get the cart total amount without taxes, excluding discount.
    - The following aliases of existing attributes are added, to provide a better english syntax, or a more accurate name :
        - `product_count`, alias of `count_product`
        - `item_count`, alias of `count_item`
        - `total_price_with_discount` alias of `total_price`
        - `total_taxed_price_with_discount` alias of `total_taxed_price`
        - `contains_virtual_product` alias of `is_virtual`
        - `total_tax_amount` alias of `total_vat`
- #1802 After upload, The image file name is no longer the default image title
- #1805 Add a new parameter ```locale``` for the module_config smarty plugin
- #1796 Fix regression in OrderAddressEvent cell phone can not be required in the constructor
- #1787 Add loop Overriding, Documentation ```http://doc.thelia.net/en/documentation/loop/extend.html```
- #1785 Fix undesirable carts, persist only non empty carts
- #1790 Update the default PSE ref when the product ref is updated
- #1778 #1797 Add ```manual``` and ```manuel_reverse``` order in attributeCombination loop
- #1766 Add order by ```id``` and ```id_reverse``` in product_sale_element loop
- #1760 Set order status as paid when the FreeOrder module is used to "pay" an order
- #1751 Fix for undefined currency exchange rate, add error message in the currency configuration page when an exchange rate could not be found
- #1769 Increase API key size to 48
- #1771 Add argument ```customer_id``` for hook customer.edit-js
- #1753 Fix the rounding of prices in the order product loop
- #1768 Update composer.lock file, update of the dependency thelia/currency-converter to version 1.0.1
- #1752 Add addValues method in EnumListType
- #1746 Removes deprecated classes and methods for the version 2.3
- #1745 Fix output value IS_DEFAULT in the product_sale_elements loop
- #1754 Add homepage redirection on /admin/login if the admin is already authenticate. Before this change, there was a render
- #1765 Fix for prev/next queries in Category and Content loops, and add prev/next in Product and Folder loop
- #1759 Fix for parent attribute and new exclude_parent attribute of Category loop
- #1750 Add EQUAL to product loop filter by min or max
- #1727 Add template & stock inputs on product creation
- #1722 Replaced parameter "locale" with "lang" in generated URL
- #1732 Update sql constraint for table product_sale_elements_product_image and product_sale_elements_product_document
- #1730 Change layout to only cache assets/dist
- #1734 Fix critical performance issue on ProductController HydrateObjectForm
- #1733 Fix order attribute in BaseHook
- #1729 Fix all useless DIRECTORY_SEPARATOR
- #1726 Fix method setRangeDate variable
- #1718 Autocomplete combination generation form with default pse values
- #1699 Fix missing use for BirthdayType
- #1713 Add more options for content, folder and order in search results
- #1706 Fix form coupon not found in frontOffice order invoice
- #1700 Fix source priority in ```ParserContext::getForm```
- #1588 Add document tab in frontOffice product page
- #1668 Add height limit for the select fields in the Attributes and Features tab of the admin product edit page
- #1669 Add options ```exclude_status, status_code, exclude_status_code``` and output value ```STATUS_CODE``` in Order loop
- #1674 Add options ```free_text, exclude_free_text``` in FeatureValue loop
- #1725 Add `weight` and `total_price_without_discount` attributes to the `{cart}` substitution, and some aliases to provide a better english syntax, or a more accurate name to existing attributes : `product_count`, alias of `count_product`, `item_count`, alias of `count_item`, `total_price_with_discount` alias of `total_price`, `total_taxed_price_with_discount` alias of `total_taxed_price`, `contains_virtual_product` alias of `is_virtual`, `total_tax_amount` alias of `total_vat`


# 2.2.6

- (related to #2240) Fix #2229 : bad resource code in MailingSystemController class
- (related to #2237) Fix cancelPayment method in BasePaymentModuleController class
- (related to #2231) Fix #2215 : loop pagination cache
- (related to #2219) Fix coupons issues
- (related to #2214) Fix for #2213 : Nesting loops with the same argument set is now working
- (related to #2208) Fix missing model on LoopResultRow
- (related to #2205) Fixed sale edit form

# 2.2.5

- (related to #2188) A more effective way to solve issue #2061
- #2194 Fix change currency on 2.2.x

# 2.2.4

- (related to #2182) Fix compatibility with sql_mode STRICT_ALL_TABLES
- (related to #2173) Fix customer discount apply on backoffice. The custome permanentr discount is also applied on the back office if the user is logged in front office
- (related to #2168) Router redirect to last rewriting_url
- (related to #2160) Added missing home.block 'class' parameter

# 2.2.3

- (related to #2147) Fixed help text display if show_label is false
- (related to #2144) Fix automatic configuration for the sql_mode
- (related to #2142) Force utf8 on thelia update
- (related to #2139) Start page correction for the loops
- (related to #2135) Fix ressources check for translation view
- (related to #2125) Fix construct in GenerateRewrittenUrlEvent
- (related to #2118) Module TinyMCE, fix the path for the Java uploader
- (related to #2096) Fix currency change, an exception was thrown if the currency does not exist
- (related to #2090) Fix GenerateRewrittenUrlEvent, add getters and setters
- (related to #2084) Check if customer exist in coupon builder
- (related to #2080) Fix missing function `addoutputfields` in the loops
- (related to #2078) Fixed checkbox and radio automatic rendrering. The "checked" status of checkboxes and radios was not correctly managed by form-field-attributes-renderer.html
- (related to #2068) Use template default fallback in View Listener. Module views was not properly processed when the active front template is not "default"
- (related to #2068) Fix customer edit view ACL, replace `update` by `view` for edit a customer
- (related to #2058) Fix bug when sending the attribute combination builder form if the user had not selected attribute
- (related to #2052) Fix #2040 Missing trait PositionManagementTrait in ModuleImage
- (related to #2041) Fix possible circular reference for category tree and folder tree
- (related to #2017) Add constraint of unicity in create and update hook form
- (related to #2012) Checking MySQL version to set sql_mode automatically, this fixed the compatibility with MySQL > 5.6 for modes `STRICT_TRANS_TABLES`, `NO_ENGINE_SUBSTITUTION`
- (related to #2010) Improve product price edition tab
- (related to #2005) Use a wider version requirement on thelia/installer for setup/
- (related to #1999) Fix Folder breadcrumb, the parent url was not good if you edit a picture in a folder or a content
- (related to #1980) Update database schema to increase module version field to 25 chars.
- (related to #1967) Module Colissimo : Replace country title by isoalpha2 in export for expeditor
- (related to #1962) Fix exception when cloning a product if the i18n in specific locale does not exist
- (related to #1958) Fix missing success_url on Brand SEO update
- (related to #1956) Fix UX right class in brand products pagination in the frontOffice
- (related to #1946) Fix the automatic inclusion of the TaxType class only if extension == php
- (related to #1939) Add `visible` and `visible_reverse` values in Product Loop order argument
- (related to #1936) Fixed the module name verification for command `module:position`
- (related to #1928) Hook DI alert messages thrown as exceptions in dev. mode
- (related to #1921) Modules 'configuration' and 'hook' buttons behavior fix
- (related to #1920) Fixed coupons conditions label translation
- (related to #1917) Fixed translations bug in user mode with view only missing translations activated
- (related to #1914) The module list in the translation page is now ordered by module code instead of module title
- (related to #1908) A fix for "terms & conditions" bootbox height
- (related to #1906) Fix coupon create form data
- (related to #1799) Fixed the redirection to rewritten URL
- (related to #1797) Fix order manual and manual_reverse in AttributeCombination loop
- #1901 Update Colissimo export, add link to order and to customer, add package weight

# 2.2.2

- #1901 Update Colissimo export, add link to order and to customer, add package weight
- (related to #1857) Fix of hookblack : order.tab
- (related to #1843) Fix smarty form_collection_field, a performance problem was introduced after this PR: #1613 because ​the Form::createView() method create all form view on each call.
- (related to #1830) Fix attribute title in the modal "create a new combination"
- (related to #1825) Add message if thelia project is not installed
- (related to #1824 #1829) Fix the admin home stats, On page load, the month sent to Thelia was bad
- (related to #1821) Fix the value for constant AdminForm::LANG_DEFAULT_BEHAVIOR, Resolve ##1820
- (related to #1818) Fix menu hook block to integrate main link if it's used #1818
- (related to #1806) Fix the event dispatched before decoding of the import, TheliaEvents::IMPORT_AFTER_DECODE to TheliaEvents::IMPORT_BEFORE_DECODE
- (related to #1796) Fix regression in OrderAddressEvent cell phone can not be required in the constructor
- (related to #1790) Update the default PSE ref when the product ref is updated
- (related to #1783) Fix product price exports. Resolve #1078 #1610
- (related to #1771) Add argument customer_id for hook customer.edit-js
- (related to #1769) Increase API key size to 48
- (related to #1768) Update composer.lock file, update of the dependency thelia/currency-converter to version 1.0.1
- (related to #1760) Set order status as paid when the FreeOrder module is used to "pay" an order
- (related to #1753) Fix the rounding of prices in the order product loop
- (related to #1751) Fix for undefined currency exchange rate, add error message in the currency configuration page when an
- (related to #1750) Add EQUAL to product loop filter by min or max
- (related to #1747) Fixed success_url check for contact form
- (related to #1745) Fix output value IS_DEFAULT in the product_sale_elements loop

# 2.2.1

- (related to #1699) Fix missing use for BirthdayType
- (related to #1700) Fix form retrieving
- (related to #1706) Fix coupon form
- (related to #1713) Add more options for content, folder and order in search results
- (related to #1722) Replaced parameter "locale" with "lang" in URL generated
- (related to #1724) Fix customer update input ID and indentation
- (related to #1726) Fix method setRangeDate variable in ExportHandler
- (related to #1729) Fix all useless DIRECTORY_SEPARATOR
- (related to #1730) Change layout to only cache assets/dist
- (related to #1732) Update sql constraint for table product_sale_elements_product_image and product_sale_elements_product_document
- (related to #1733) Fix order attribute in BaseHook
- (related to #1734) Fix critical performance issue on ProductController HydrateObjectForm
- (related to #1727) Add template & stock inputs on product creation

# 2.2.0

- #1692 Fix amounts displayed on the PDF invoice when a postage with tax is used (fixes #1693 and #1694)
- #1692 Fix translations for HookNavigation module
- #1692 Update hooktest-template and hooktest-module to prevent thelia-installer conflicts
- #1692 Update French, German, Italian translations
- #1692 Add Turkish translation
- #1688 Fix the permission messages in Thelia installer
- #1686 Use createForm method for front forms ```thelia.coupon.code, thelia.order.delivery, thelia.order.payment```
- #1667 Fix #1666 Display an error when trying to delete a customer which has orders
- #1665 Fix form field type date in Smarty plugin form, checks if the field type is a BirthdayType for assign a smarty variable [years, month, days]
- #1659 Fix Administrator edit action in the BackOffice, it was impossible to edit an administrator

# 2.2.0-beta3

- #1653 Remove ```AdminIncludes``` folder in the module generation
- #1649 Add index in table rewriting_url
- #1644 Allow relative path use with Tlog
- #1640 Add docker and docker-compose configuration
- #1637 Fix admin API edit button
- #1635 Add unit tests for the routing files (admin, api, front)
- #1634 Remove leftover uncallable routes (admin)
- #1631 Remove duplicate route (admin)
- #1629 Fix errors reporting of admin hooks
- #1632 Fix pagination infinite URL ; redirect on page 1 when changing products per page limit to avoid having no product on the page
- #1616 Improve statistic on homepage, add datetimepicker and fix first order
- #1601 Add set error in TheliaFormValidator when form is not valid
- #1585 Add parameters in frontOffice hooks
- #1587 Fix redirect url for the folder image and folder document
- #1590 Fix Thelia request initialization
- #1593 Fix form serialization in session that contain uploaded files
- #1594 update symfony/validator version to 2.3.31
- #1598 composer.json update dependency fzaninotto/faker to stable version 1.5
- #1583 Add German translations
- #1615 New TheliaEvents::CART_FINDITEM event to improve cart management flexibility
- #1618 Configurable faker
- #1581 Fix the prices precision
    - Not round the prices without tax in back office
    - Change the type for the price columns in database. New type : decimal(16,6)

##DEPRECATED

- Deprecated AdminIncludes, it's better to use the hooks

# 2.2.0-beta2

- Add module image edition in backoffice
- The language change links should now use the locale instead of the language code, e.g. http://www.yourshop/some-page?lang=fr_FR instead if http://www.yourshop/some-page?lang=fr. Backward compatibility is provided.
- Order status added by modules have their CSS label color handled or have a default color
- New login page style
- New general style of backoffice
- New dashboard arrangement

# 2.2.0-beta1

- Fix currency create action to set the by_default field properly.
- Add missing column default_template_id in category_version table
- The product parameter of the feature_value loop is no longer mandatory
- The product parameter new $PRODUCT variable is deprecated. $PRODUCT_ID should be used instead.
- Fix smarty `format_date` function to use consistent format when `locale` attribute is used.
- A product and all it's dependencies can now be cloned
- Fix index form error information session cleaning
- Feature's free text values now handle i18n
- URLs now have no problem with accents or case
- Add order by ```weight``` and ```weight_reverse``` in  product sale elements loop
- Add the ability to remove arguments in loops.
- new back-office is enhanced with a group button actions and a new layout
- Added an optional 'ajax-view' parameter to card add form
- Add validation groups in form from parser context
- Feature value are not translatable
- Allow multiple authors in module.xml file. Fixed #1459
- Display the mini cart with a hook. Fixed #1233
- Add date range for order export
- Klik&Pay is no more a submodule

# 2.2.0-alpha2

- Add a front office way to make an address the default one
- New translation domain that allows to redefine translation strings globally or specifically to a domain. By the way, we can safely update Thelia, modules, templates without overwriting specific translations.
- Remove ```currency_rate_update_url``` in ```setup/insert.sql```
- Add Cellphone to order address
- Add AnyListTypeArgument for loop argument
- New command ```module:position```. This command can changes module position
- Fix session serialisation
- Create a template context
- Allow relative path for the file logger from THELIA_ROOT constant
- Form error information are stored in the user session
- Fix redirection with slash ended uri. Fix #1331
- Config ```images_library_path``` and ```documents_library_path``` are now used everywhere
- Messages dispatched before and after content creation
- Add link to open pdf directly in browser in BO order/update
- Added wysiwyg.js hook where it was missing.
- Fix hook attribute in pdf template. The hook was never called.
- Cellphone column Added in order_address table
- Default front office template revamped :
    - bower and grunt can be used (but not mandatory, you can still use assetic)
    - less than 4095 css selectors (IE9 compatibility)
    - bootstrap is now fully used
    - this template is documented in its readme
- Force locale in session when loading a rewriten url
- Thelia is now fully usable with HTTPS protocol
- Do not delete the default product_sale_elements when the template of a product change
- Added standard 'error_url' parameter, like 'success_url'
- controller type can be found in the request (#1238)
- new helper to get order weight
- update selected delivery address in order process when customer change it
- new hooks for delivery modules in backoffice and pdf to add extra information

# 2.2.0-alpha1

- Add module code ($CODE variable) into payment loop outputs
- Add the 'images-folder' tag into module.xml file to deploy the modules images
- Add the 'module:list' command, that shows the modules state
- Update Admin Logs to add the resource ID when available.
- Add render smarty function, that executes the controller given in the action parameter.
- Allow modules to use document and image loop with the ```query_namespace``` argument
- Enable image zoom in image loop before cropping to guarantee that the resulting image will match the required size, even if the original image is smaller. This feature is active only if the ```allow_zoom``` parameter is true.
- When in development mode, an exception is thrown when an error occurs when processing assets, thus helping to diagnose missing files, LESS syntax errors, and the like.
- Change default order for cart loop
- New module_config Smarty function: {module_config module="module-code" key="parameter-name}
- Do not register previous url on XmlHttpRequest
- Add ACL on documents and images tabs.
- Add confirmation modal on documents deletion
- Add shop language choice on install wizard
- Remove redundant * on product-edit
- Add parameter "page_param_name" for template admin pagination.html. if "page_param_name" is empty, then the name of the parameter is "page"
- Add "Refunded" order status
- Add environment specific config file loading in modules
- Add the possibility for customers to change their email, backoffice configuration variables customer_change_email
- Add confirmation email for customers, backoffice configuration variables customer_confirm_email
- Refactor ```Thelia\Controller\BaseController::createForm``` into a factory service ```Thelia\Core\Form\TheliaFormFactory```
- Refactor ```Thelia\Controller\BaseController::validateForm``` and ```Thelia\Controller\BaseController::getErrorMessages``` into a service ```Thelia\Core\Form\TheliaFormValidator```
- Add the `failsafe=[true|false]` parameter to the assets Smarty functions (stylesheets, images, javascripts).
- A country could belong to more than one shipping zone.
- Add the `exclude_area` parameter to the Country loop.
- The Country loop now returns a proper country ISO code, left-padded with zeros, e.g. '004' instead of '4'
- The Country::getAreaId() method is DEPRECATED.
- Add the `country` and `order` parameters to Area loop
- Add the `area` parameter to Module loop
- Improved Shipping zones management
- Add cache on the graph of the home page, possibility to disable cache or change ttl cache, with the configuration variable admin_cache_home_stats_ttl
- New feature: a default product template could be defined in categories. Products created in this category will get this default product template. If no default product template is defined in a given category, it will be searched in parent categories.
- New main navigation style and position
- jquery.ui.datepicker is now DEPRECATED and will be REMOVED in 2.3. Please use boostrap-datepicker
- Add ```thelia.logger``` service to prepare the transition with another logger.
- Add 62 new admin hook
- Add stacked current form into parser context. It allows to have nested forms while using the new way to write forms.
- Module information and documentation could be viewed directly from the module list
- Add the possibility to translate text in the sql files (insert.sql, update/sql/\*.sql). to generate sql files use command `php Thelia generate:sql`. Translation can be made in the back office, in the translation page.
- format_date smarty function now handle symfony form type ```date```, ```datetime``` and ```time``` view value.
- Allow BaseController::generateOrderPdf to generate a pdf without having the rights
- SHOW_HOOK now displays parameters
- Add fallback for email template for mails sent from a module. If the template file does not exist in the current email template, it will use the one that comes with the module.
- Add dispatch of console events
- Refactor VirtualProductDelivery module. The email sending is now triggered from a new event to gain more flexibility. Now, email messages use smarty file templates located in `templates/email/default`.
- Added capability to use translator in module functions `preActivation` and `postActivation`
- Add environment aware database connection
- new 'asset' Smarty function, to get the URL of an arbitrary file from template assets, such as a video or a font.
- Imagine package is updated to 0.6.2, which provides a better support for transparency.
- Default border color of images resized with resize_mode="border" is now transparent instead of opaque white.
- The TemplateHelper class is deprecated. You should now use the thelia.template_helper service. TemplateHelperInterface has been introduced, so that modules may implement alternate versions


# 2.1.11

- (related to #2240) Fix #2229 : bad resource code in MailingSystemController class
- (related to #2237) Fixed cancelPayment method in BasePaymentModuleController class
- (related to #2231) Fix #2215 : loop pagination cache
- (related to #2214) Fix for #2213 : Nesting loops with the same argument set is now working
- (related to #2205) Fixed sale edit form

# 2.1.10

- (related to #2182) Fix compatibility with sql_mode STRICT_ALL_TABLES
- (related to #2173) Fix customer discount apply on backoffice. The custome permanentr discount is also applied on the back office if the user is logged in front office

# 2.1.9

- (related to #2144) Fix automatic configuration for the sql_mode
- (related to #2139) Start page correction for the loops
- (related to #2135) Fix ressources check for translation view
- (related to #2125) fix construct in GenerateRewrittenUrlEvent
- (related to #1920) Fixed coupons conditions label translation
- (related to #1946) Fix TaxType class only if extension == php
- (related to #1958) Missing success_url on Brand SEO update
- (related to #1967) Replace country title by isoalpha2 in export for expeditor
- (related to #1999) Update FolderBreadcrumbTrait.php
- (related to #2005) Use a wider version requirement on thelia/installer for setup
- (related to #2091) Checking MySQL version to set sql_mode automatically
- (related to #2041) Fix possible circular reference for category tree and folder tree
- (related to #2058) Fix Bug on submit combination builder empty form
- (related to #2068) Fix customer edit access
- (related to #2073) Use template default fallback in View Listener

# 2.1.8

- Fix Colissimo module external-schema (related to #1838)
- Fix attribute title in the modal "create a new combination" (related to #1830)
- Add message if thelia project is not installed (related to #1825)
- Fix the event dispatched before decoding of the import, TheliaEvents::IMPORT_AFTER_DECODE to TheliaEvents::IMPORT_BEFORE_DECODE (related to #1806)
- Update the default PSE ref when the product ref is updated (related to #1790)
- Sanitize the get arguments for admin stats (related to #1782)
- Add argument customer_id for hook customer.edit-js (related #1771)
- Increase API key size to 48 (related #1769)
- Fix for undefined currency exchange rate, add error message in the currency configuration page when an exchange rate could not be found (related #1751)
- Fix the rounding of prices in the order product loop (related to #1753)
- Add EQUAL to product loop filter by min or max (related to #1750)
- Fix output value IS_DEFAULT in the product_sale_elements loop (related to #1745)

# 2.1.7

- Fix all useless DIRECTORY_SEPARATOR (related to #1729)
- Update sql constraint for table product_sale_elements_product_image and product_sale_elements_product_document (related to #1732)
- Fix order attribute in BaseHook (related to #1733)
- Fix critical performance issue on ProductController HydrateObjectForm (related to #1734)
- Replaced parameter "locale" with "lang" in URL generated (related to #1722)

# 2.1.6

- Fix amounts displayed on the PDF invoice when a postage with tax is used (fixes #1693 and #1694).
- Check virtualProducts of order before send mail ```mail_virtualproduct```
- Add 'step' to input type number to be able to create and edit weight slices price
- Fix pagination infinite URL ; redirect on page 1 when changing products per page limit to avoid having no product on the page
- Allow relative path use with Tlog
- Prevent obscure "[] this value cannot be null" messages.
- Prevent short research and keep research in input
- Fix meta return array
- Fix hook position
- Fix Protocol-relative URL for HTTPS
- Update Copyright
- Fix translations and standardize Import and Export texts
- Fix the prices precision

# 2.1.5

- Klik&Pay is no more a submodule
- default category's parent is now 0
- check specific role in security module instead of checking if a user is logged in
- add a customer page parameter for the order loop on the customer page
- keep break line in ACE editor

# 2.1.4

- Add ```export.top``` and ```export.bottom``` hooks
- Fix slash ended rewritten url redirection
- Remove ```currency_rate_update_url``` in ```setup/insert.sql```
- Allow relative path for the file logger from THELIA_ROOT
- Fixed product loop behavior when category_default is set
- Force locale in session when loading a rewriten url
- Add port parameter for installing thelia with cli tools
- Change default param of the isPaid function, true is the good default parameter.

# 2.1.3

- Add ```\Thelia\Model\OrderProduct::setCartItemId``` and ```\Thelia\Model\OrderProduct::getCartItemId``` to remove the typo with ```cartIemId```
- A notice is displayed when the product's template is changed
- Security fix on authentication
- Rename cookie related config variables. They were prefixed with "thelia_" on insert, but not in the code

## DEPRECATED

- ```\Thelia\Model\OrderProduct::setCartIemId``` Because of a typo
- ```\Thelia\Model\OrderProduct::getCartIemId``` Because of a typo too

# 2.1.2

- Add the possibility to delete a coupon from the backoffice.
- module list is now reversed. Delivery modules appear first, then payment and finally classic modules.
- display a loader when a module is uploaded
- Change product prices export and import format to be compatible, now using product_sale_elements id as key to identify PSE.
- Fix unused variable in ```Thelia\Controller\Api\CustomerController::getDeleteEvent```
- change default order for cart loop.
- Add missing static keyword for ```Thelia\Core\HttpFoundation\JsonResponse::createError```
- Do not register previous url on XmlHttpRequest
- Fix deploy image directory destination
- Fix redirect response if a AuthenticationException is catched
- The PaymentModule log default level is now INFO instead of ERROR
- Direct instantiations of Thelia forms is deprecated. BaseController::createForm() should be used instead.
- Prevent XSS injection in error.html template
- The hook method is now stored in the ignored_module_hook table
- Allow to hardlink TinyMCE rather than symlink
- Add bootstrap paths for thelia-project
- Enlarge order dropdown menu to prevent wrapping in some languages
- Fixed langugage when previewing e-mails

# 2.1.1

- Fix update process from Thelia 2.0.* to 2.1.*

# 2.1.0

- abilities to translate email and pdf templates in modules
- support of taxes for postage amount
- sales modify price on update only if the sale is currently active
- cart can be used without thelia cart cookie. Set cart.use_persistent_cookie to 0 in your config variable panel.
- hook contains more information like the id of the current object you are working on.
- fix module skeleton location


# 2.1.0-beta2

- config :
    - environment variable can be used in the database.yml file. See [https://github.com/thelia/thelia/pull/968](https://github.com/thelia/thelia/pull/968)
    - Allow other projects to override thelia directories constants by using composer "autoload"["file"] entries
- smarty:
    - Add the "current" argument on smarty "url" function that allows you to get the same page but with differant url parameters
- new method ```manageStockOnCreation``` in PaymentModuleInterface. If return false, the stock will be decreased on paid status instead of order creation.
- Thelia:
    - Split Thelia on multiple repositories to allow a better version management with composer. For creating a new project, see [https://github.com/thelia/thelia-project]
    - Extract all the default modules into other repositories
    - Field type :
        - added area_id, category_id, folder_id, content_id
        - thelia type support render_form_field
- loop `product_sale_elements` : added `ref` argument and implemented `SearchLoopInterface`
- Updated `hasVirtualProduct`  in `Order` model to not test the presence of filename, as modules could implement the process differently
- new method ```Thelia\Model\Module::getDeliveryModuleInstance()``` return the delivery module instance for the current record.
- 'freesans' is now the default font of PDF documents
- Anonymous cart is no longer duplicated on customer login


# 2.1.0-beta1

- Autoload : the autoloader can be cached with Apc or XCache. See new index.php file.
- Update : add missing API table creation
- The default Tlog level is now TLog::ERROR instead of Tlog::DEBUG
- Add error message pages instead of white pages. But you can disable them by setting 0 into the config variable "error_message.show".
- Front Office Template: new page to display the details of an order
- email can be previewed in the back office
- some smarty classes are still present in the core of thelia not to break backward compatibility. Those classes will be deleted in version 2.3 :
    * Thelia\Core\Template\Smarty\AbstractSmartyPlugin
    * Thelia\Core\Template\Smarty\SmartyPluginDescriptor
- the default address label is now translated
- fixed "strictly use the requested language"
- new config variable :
    * session_config.lifetime : Life time of the session cookie in the customer browser, in seconds
    * error_message.show : Show error message instead of a white page on a server error
    * error_message.page_name : Filename of the error page. Default : error.html
- All cs issues are fixed, Thelia is now fully PSR2 compliant
- Allow possibility to upload a module with github suffix (eg : paypal-master.zip)
- Added a fallback for template to use the default template. it's useful for modules that are used on a website that doesn't use the default template

# 2.1.0-alpha2

- Update Process :
    - update command has been removed and replaced by a php script and a web wizard. Read the UPDATE.md file
- Templating :
    - Smarty is now a dedicated Module and no more present in the core of Thelia
    - All the template logic works now with abstracted class or interface, so it is possible to create a new Module for
an other template engine
    - A new interface has been introduced, the ParserHelperInterface : its purpose is to parse a string and get all
parser's function and block with theirs arguments.
    - A new service has been introduced : thelia.parser.helper and it must be the implementation of ParserHelperInterface
    - If you want to create a new Template module, you must declare those services :
        - thelia.parser : the class that implements ParserInterface
        - thelia.parser.helper : the class that implements ParserHelperInterface
        - thelia.parser.asset.resolver : the class that implements AssetResolverInterface
- Routing :
    - new notation ```a:b:c``` => ```Foo:Bar:Baz``` will execute ```Foo\Controller\BarController::BazAction``` method
- Module :
    - New schema for modules
    - Module installation from back office
    - Dependency check to Thelia version and other modules during installation, activation, deactivation and deletion
- Smarty :
    - new plugin ```flash``` to support symfony flash message.
    - new plugin ```default_locale```. This function is used for forcing the usage of a specific locale in all your template. Useful for email and pdf. eg : ```{default_locale locale="en_US"}```
    - function ```intl``` has a new argument : ```locale```. If used, this locale will be used instead of session's locale
- Loop :
    - new method addOutputFields in order to add custom fields in an overridden loop
- Tests:
    - Move tests from ```core/lib/Thelia/Tests``` to ```tests/phpunit/Thelia/Tests```
    - Update PHPUnit from 4.1.3 to 4.1.6
- Symfony components:
    - Update from 2.3.* to 2.3.21
- REST API:
    - Implement the first version of the REST API. You can find the documentation [here](http://doc.thelia.net/en/documentation/api/authentication.html)
- Forms: New implementation of Symfony form component that now handles form types, form extensions and form type extensions
    - You can use the tags ```thelia.form.type```, ```thelia.form.extension``` and ```thelia.form.type_extension``` to declare yours
    - Implementation of many form types for thelia, see the namespace Thelia\Core\Form\Type

## DEPRECATED

- ```\Thelia\Core\HttpFoundation\Session\Session::getCart``` is deprecated. Use ```getSessionCart``` instead.
- ```\Thelia\Cart\CartTrait``` trait is deprecated. Use ```\Thelia\Core\HttpFoundation\Session\Session::getSessionCart``` for retrieving a valid cart.

#2.1.0-alpha1

- Added sale management feature
- Added `module_id` parameter to Area loop
- Added "Shipping configuration" button to the delivery module list, with a warning if no shipping zone is assigned to the module.
- Added the `show_label` parameter to the `render_form_field Smarty` function.
- Added the `exclude` parameter to `form_hidden_field` function.
- Added the `product` parameter to the `attribute_availability` loop.
- Added the `sale` parameter to the `product` loop.
- Added visible argument to image/document classes
- Added `new`, `promo` and `default` parameters to `product_sale_elements` loop
- Added `store_notification_emails`, which contains the recipients of shop notification (such as order placed)
- Added admin notification e-mail for order placed
- Improved other emails (specially text versions)
- Added ORDER_SEND_NOTIFICATION_EMAIL event
- class-loader component is removed, it was not used anymore.
- Updating stock when changing order : canceled status
- Added virtual products feature.
    - Added new delivery module for virtual products.
- Added meta data feature to associate core elements and various data.
- Added `allow_negative_stock` configuration variable to allow negative stock or not (default is no)
- Added the ModuleConfig table, to provide modules an easy way to store their configuration parameters, with I18n if required.
- Added the `module-config` loop
- Added getConfigValue() and setConfigValue() static helper methods to BaseModule to offer an easy way to get/set a module parameters
- Refactored the Cheque module, to use the new ModuleConfig, and send an email to the customer when its payment is received.
- Added the wysywig.js hook to official hooks, so that any page which needs a WYSYWIG editor will only have to put this hook in the JS section to get one.
- Refactored Tynimce module according to wysywig.js hook
- Moved cart and order flush in the Order action, triggered by the ORDER_CART_CLEAR event. Payment modules which redirects to a non-strandard route (e.g., not /order/placed/{order_id}) should fire this event.
- Refactored assets generation.
- `file` parameter of asset related smarty functions (`stylesheets`, `javascripts`, ìmages`, ...) should not contains ../
- Added remember me feature for customer sign in process

##DEPRECATED

Redirect methods are deprecated. You have now two ways for generating a redirect response :
- Throwing a Thelia\Core\HttpKernel\Exception\RedirectException with a given URL
- If you are in a controller, return an instance of \Symfony\Component\HttpFoundation\RedirectResponse
- Never ever send a response. Only the HttpKernel class is allowed to do that.

### Deprecated methods :

- Thelia\Controller\BaseController::redirect
- Thelia\Controller\BaseController::redirectSuccess
- Thelia\Controller\BaseController::redirectToRoute

# 2.0.12

- Sanitize the get arguments for admin stats (related to #1782)
- Add EQUAL to product loop filter by min or max (related to #1750)
- Fix output value IS_DEFAULT in the product_sale_elements loop (related to #1745)

# 2.0.11

- Fix critical performance issue on ProductController HydrateObjectForm (related to #1734)

# 2.0.10

- Add 'step' to input type number to be able to create and edit weight slices price
- Fix pagination infinite URL ; redirect on page 1 when changing products per page limit to avoid having no product on the page
- Allow relative path use with Tlog
- Prevent obscur "[] this value cannot be null" messages.
- Prevent short research and keep research in input
- Fix Protocol-relative URL for HTTPS
- Fix fatal error that occurs when store does not use the default order_configuration email

# 2.0.9

- Klik&Pay is no more a submodule

# 2.0.8

- Allow relative path from thelia root for the file logger (by default log/log-thelia.txt)
- Force rediction on admin login even when connected to the front

# 2.0.7

- Change TokenProvider behavior to be more flexible
- More secure csrf token
- Fix ```templates/backOffice/default/includes/inner-form-toolbar.html``` change currency destination
- Fix install bug if the admin password doesn't match

# 2.0.6

- Do not register previous url on XmlHttpRequest

# 2.0.5

- add new function to smarty ```set_previous_url```. The parameter ```ignore_current``` allows you to ignore the current url and it will not be store as a previous url
- 'freesans' is now the default font of PDF documents
- fix bug with cart foreign key constraint #926
- fix typo with '}' #999
- add missing 'admin.search' resource
- add default translation for '/ajax/mini-cart'
- fix product add to cart
- fix form firewall variable name
- add more module includes in order-edit.html
- do not allow failure anymore on travis php5.6

#2.0.4

- Updating stock when changing order : canceled status
- order table is versionnable now.
- product_sale_elements_id is added to order_product table.

#2.0.3

- Fix js syntax in order-delivery template
- price are now save without any round.
 /!\ Check in your templates if you are using format_money or format_number function. Don't display prices directly.
- change Argument type for ref parameter in Product loop
- Fix export template
- [Tinymce]fix invisible thumb in file manager

#2.0.3-beta2

- fix update process
- fix coupons trait
- update schema adding new constraints on foreign keys
- previous url is now saved in session. use ```{navigate to="previous"}``` in your template

#2.0.3-beta

- New coupon type: Free product if selected products are in the cart.
- New feature: Product Brands / Suppliers management
- New 'brand' loop and substitution. product, image and document loop have been updated.
- Images and document processing have been refactored.
- Added store description field for SEO
- Added code editor on textarea on email templates page
- Fixed issues on position tests
- Fixed issues on RSS feed links
- Update SwiftMailer
- Fix bugs on customer change password form and module "order by title"
- Add the ability to place a firewall on forms. To use this in a module, extend Thelia\Form\FirewallForm instead of BaseForm
- Add Exports and Imports management
- Default front office template:
     - Display enhancement
     - Optimization of the uses of Thelia loops to gain performances and consistency
     - Optimization for SEO : meta description fallback, title on category page, ...
     - new PSE layout in product page, attributes are separated
     - Support of 'check-available-stock' config variable
     - Terms and conditions agreement is now in the order process
- Default pdf template:
     - Added list of amount by tax rule
     - Display enhancement
     - Added legal information about the store
- Demo:
     - Support for brand
     - Added folders and contents data.

#2.0.2

- Coupon UI has been redesigned.
- New coupon types:
    - Constant discount on selected products
    - Constant discount on products of selected categories
    - Percentage discount on selected products
    - Percentage discount on products of selected categories
- New coupon conditions :
    - Start date
    - Billing country
    - Shipping country
    - Cart contains product
    - Cart contains product from category
    - For specific customers
- Free shipping can now be restricted to some countries and/or shipping methods
- session initialization use now event dispatcher :
    - name event : thelia_kernel.session (see Thelia\Core\TheliakernelEvents::SESSION
    - class event : Thelia\Core\Event\SessionEvent
    - example : Thelia\Core\EventListener\SessionListener
- Creation of Thelia\Core\TheliakernelEvents class for referencing kernel event
- Add new command line that refresh modules list `Thelia module:refresh`
- Coupon internals have been simplified and improved.
- Error messages are displayed in install process
- Add pagination on catalog page in Back-Office
- Add Hong Kong to country list
- Fixed issue #452 when installing Thelia on database with special characters
- implement search on content, folder and category loop.
- all form are documented
- template exists for managing google sitemap : sitemap.html

#2.0.1

- possibility to apply a permanent discount on a customer
- display estimated shipping on cart page
- export newsletter subscribers list
- Fix redirect issues
- enhancement of coupon UI
- enhancement of admin menu. Coupon is now in Tools menu
- front office, email and pdf templates are translated in Russian and Czech
- fix bugs : https://github.com/thelia/thelia/issues?milestone=4&page=1&state=closed

#2.0.0

- Coupons values are re-evaluated when a product quantity is changed in the shopping cart
- You can declare new compilerPass in modules. See Thelia\Module\BaseModule::getCompilers phpDoc
- Add ability to load assets from another template. See https://gist.github.com/lunika/9365180
- allow possibility to use Dependency Injection compiler in Thelia modules
- Add Deactivate Module Command Line
- Add indexes to  database to improve performance
- Order and customer references are more human readable than before
- Refactor intl process. A domain is created for each templates and modules :
    - core => for thelia core translations
    - bo.template_name (eg : bo.default) => for each backoffice template
    - fo.template_name (eg : fo.default) => for each frontoffice template
    - pdf.template_name (eg : pdf.default) => for each pdf template
    - email.template_name (eg : email.default) => for each email template
    - modules :
        - module_code (eg : paypal) => fore module core translations
        - module_code.ai (eg : paypal.ai) => used in AdminIncludes templates
        - bo.module_code.template_name (eg : bo.paypal.default) => used in back office template
        - fo.module_code.template_name (eg : fo.paypal.default) => used in front office template
- new parameter for smarty ```intl``` function. The parameter ```d``` allow you to specify the translation domain (as explain before). This parameter is optional
- the ```d``` can be omitted if you use ```{default_translation_domain domain='bo.default'}``` in your layout. If you use this smarty function, the ```d``` parameter is automatically set with the domain specify in ```default_translation_domain``` function
- We changed Thelia's license. Thelia is published  under the LGPL 3.0+ License


#2.0.0-RC1

- Remove container from BaseAction.
- fix sending mail on order creation
- less files in default templates are already compiled in css.
- all validator message are translated
- type argument is now a default argument and used for generating loop cache
- fix total amount without discount in backoffice. Fix #235
- description is not required anymore in coupon form. Fix #233
- Do not allow to cumulate the same coupon many times. Fix #217
- colissimo module is now fully configurable
- test suite are executed on PHP 5.4, 5.5, 5.6 and HHVM. Thelia is not fully compatible with HHVM
- add new attributes to loop pager (http://doc.thelia.net/en/documentation/loop/index.html#page-loop)
- we created a new github repo dedicated for modules : https://github.com/thelia-modules

#2.0.0-beta4

- Tinymce is now a dedicated module. You need to activate it.
- Fix PDF creation. Bug #180
- Fix many translation issues.
- The TaxManager is now a service
- Loop output is now put in cache for better performance
- loop count is refactored. It used now count propel method instead of classic loop method
- UTF-8 is used during install process, no more encoding problem in database now
- an admin can now choose a prefered locale and switch language in admin panel
- module repository is available on github : https://github.com/thelia-modules
- import module from Thelia 1 is available. It works from Thelia 1.4.2 : https://github.com/thelia-modules/importT1

#2.0.0-beta3

- Coupon effect inputs are now more customisable (input text, select, ajax, etc.. are usable) and unlimited amount of input for coupon effect are now possible too
- when a category is deleted, all subcategories are deleted
- delete products when categories are removed. Works only when the category is the default one for this product
- Manager update exists now. Run ```php Thelia thelia:update```
- Coupon works now
- Improved tax rule configuration

#2.0.0-beta2

- http://doc.thelia.net is available in beta.
- Increase performance in prod mode.
- Front part (routes and controller) are now a dedicated module.
- allow to create a customer in admin panel
- translation is implemented :
	- I18n directory in template or module.
	- multiple extensions are available. We choose to use php but you can use other.
	- You can translate your template or module from the admin.
- Admin hooks exist. With this hooks, a module can insert code in admin pages
- Admin hooks can be display using SHOW_INCLUDE=1 in your query string and in dev mode (http://doc.thelia.net/en/documentation/modules/hook.html)
- change memory_limit parameter in installation process. 128M is now needed
- assets can be used from template directory and from module
- Product, Category, Folder and Content have a dedicated SEO panel
- Allow to configure store information like email, address, phone number, etc.
- email management : http://doc.thelia.net/en/documentation/templates/emails.html
- "How to contribute ?" see http://doc.thelia.net/en/documentation/contribute.html
-Cache http (use it carefully, default template is not compatible with this cache) :
	- if you don't know http specification, learn it first http://www.w3.org/Protocols/rfc2616/rfc2616.html
	- esi tag integrated, use {render_esi path="http://your-taget.tld/resource"}
	- if no reverse proxy detected, html is render instead of esi tag
	- if you can't install a reverse proxy like varnish, use the HttpCache (just uncomment line 14 in web/index.php file)
	- resources :
		- http://www.mnot.net/cache_docs/ (fr)
		- http://tomayko.com/writings/things-caches-do (en)
		- http://symfony.com/doc/current/book/http_cache.html#http-cache-introduction (en and fr)
