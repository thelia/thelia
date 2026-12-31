# Upgrade from 3.4 to 3.5

## For the merchant

Read these before and after the update.

- **Themes.** Update the four themes together with the core (see "Before the update").
- **Modules.** Run `php Thelia module:refresh` after the update script, so the modules apply their own schema changes. Without it, a screen of a module that gained a column can answer 500.
- **Rounding of the orders.** A shop updated to 3.5 keeps its rounding mode, and the update warns you about it: with the historical mode, a product shown at 9.99 in the cart can be ordered at 10.00. A new shop is installed with the exact rounding. To switch, run `php Thelia thelia:order:rounding-mode rounding-of-sums`. The orders already placed keep their total.
- **Several currencies.** The amount of a coupon, the price of a gift wrapping and a tax of a fixed amount are typed in the default currency and now converted at the rate of the currency of the cart, where the same figure used to apply in every currency. Choosing another default currency rewrites the product prices that followed the rate and the discounts of the public sales on them, but no other amount: check the ones you typed by hand.
- **Taxes by state.** A shop with tax rules by state now taxes the lines of an order, its postage and its listings at the rate of the state of the address, as the cart already showed them. The tax taken off with a discount now follows what each rate weighs in the order. Orders already placed do not change.
- **Postage without VAT.** The postage of a delivery module stays untaxed until a tax rule applies to it. Configuration > Taxes names the modules concerned.
- **Articles on sale at 0.** The update gives their price as promo price to the articles that are not on sale and have a promo price of 0. An article on sale at 0 is left alone, since a sale at 100% off looks the same. List them and correct the ones you did not mean:

```sql
SELECT `pse`.`ref`, `price`.`price`, `price`.`currency_id`
FROM `product_price` AS `price`
INNER JOIN `product_sale_elements` AS `pse` ON `pse`.`id` = `price`.`product_sale_elements_id`
WHERE `pse`.`promo` = 1 AND `price`.`promo_price` = 0 AND `price`.`price` > 0;
```

- **Payment journal.** The update writes the payment capture of the orders paid before the journal existed, lowers the capture of an order paid with a gift card to what the provider took, and writes a refund for each return already settled. Check what is left to refund on the orders you care about.
- **Credit notes issued before the update.** On a discounted order, a credit note issued before CreditNote 5.1.1 keeps its amounts when printed again, and its VAT differs from the one of the sales journal. Check with your accountant.
- **Sales journal.** A new export of a period can differ from the one you already sent to your accountant, on credit notes with untaxed fees or a fixed tax. See "Fixed" in the CHANGELOG.
- **Returns.** The update fills the new columns of `order_product` from the returns already received and from the refunded or cancelled orders. It changes no stock: an item received unfit for sale that an earlier refund put back in stock stays there until you correct the stock.
- **Payment modules.** Update Cheque, WireTransfer, StripePayment, PayPal and PayzenEmbedded to the versions published with 3.5. With Stripe Checkout, add the events `checkout.session.async_payment_succeeded` and `checkout.session.async_payment_failed` to the webhook in the Stripe dashboard: without the first one, a bank debit order stays unpaid. If you follow up unpaid orders, delay the reminders of Stripe orders or exclude the module.
- **Test e-mails.** With `MAILER_DSN=null://null`, the value shipped in `.env`, the two test sends of the back office are now refused. Set a mail server.
- **Sales representatives and modules.** AdminOrderCreation 3.1.6, CreditNote 5.1.2, EasyCustomerManager 3.0.2, EasyOrderManager 3.1.1, PayzenEmbedded 3.9.2 and ProductQuestion 1.3.1 keep a sales representative inside their portfolio. With an older version of one of them, a sales representative still reaches every customer through it.
- **Lines and amounts of an order.** An integration that writes them needs `admin.order.edit` with the update access, so grant it to its profile. One that only moves the status or the references needs nothing more. When it sends `orderProducts`, it sends every line back, because a line left out is a deletion and now answers 403.
- **Product page.** Flexy no longer promises free delivery, shipping within 24 hours, card or PayPal payment or 30-day returns. It shows the delivery and payment methods of the shop and its return delay. A child theme that overrides the page keeps its own text.
- **Files placed by hand in the public document cache.** On a shop older than 3.4.9, the update removes from `public/cache/documents/<type>/` every file that serves no visible document. Move your own files out of it before the update, then empty the cache of your CDN if it keeps `/cache/documents/`.
- **New rights and scheduled tasks.** See the two sections below.

## Breaking changes

These changes ship in a minor release, which departs from `BC-PROMISE.md`. Each entry says what changed and what to do; `CHANGELOG.md` holds the full detail.

### Before the update

- **Staying on 3.4.** A plain `composer update` moves a 3.4 shop to 3.5. To keep receiving the fixes of 3.4 only, pin `"thelia/core": "~3.4.0"` in the `composer.json` of the project. The setup scripts and the themes follow the core.
- **Encryption key.** Generate a key with `openssl rand -base64 32`, declare it as `THELIA_ENCRYPTION_KEY`, update, then run `php Thelia thelia:secrets:encrypt` once. The `thelia:secrets:*` commands arrive with 3.5 and cannot run before the update. Without the key the shop runs and reads the secrets stored in clear, but saving a secret raises `EncryptionKeyException` and no payment method can be stored.
- **Themes.** A 3.5 core needs the back-office theme 2.0: the product sheet of the 1.4 theme fails on it. Update `thelia/backoffice-default-twig-template` (`^2.0`), `thelia/flexy`, `thelia/email-default-template` and `thelia/pdf-default-template` with the core, in the same `composer update`.
- **Packages your project requires itself.** The skeleton of 3.5 takes new major versions of three packages. A project whose own `composer.json` still asks for an older one stays on 3.4, and `composer update` reports no error. Raise `thelia/backoffice-default-twig-template` to `^2.0`, `thelia/wire-transfer-module` to `^3.0` and `thelia/paypal-module` to `^7.0`, or remove the line if you do not need it. Then check the result with `composer show thelia/core`.
- **TntSearch.** The skeleton of 3.5 accepts TntSearch 4.3.4 and 5.0, and the update installs 5.0. Run `php bin/console thelia:search:reindex` after it, because 5.0 answers in a language only once its index is rebuilt. 5.0 no longer has `TntSearch\Index\{Product,Category,Brand,Content,Folder}`, `Search\FlexyProductSearchEngine`, `Service\Synonym`, `Form\SynonymForm` and `Tokenizer\SynonymResolverTrait`, so a project whose code uses one of them no longer starts and the update stops on "Cannot autowire service". Such a project requires `thelia/tnt-search-module` `^4.3.4` in its own `composer.json` before the update, and moves later to the search of the core, with `Thelia\Domain\Search\SearchService` to run a search and `Thelia\Domain\Search\Contract\SearchEngineInterface` to provide an engine. In 5.0, `WeightEvent` and `ExtendQueryEvent` only apply to the indexes of the customers and the orders, so a listener that tunes the search of the catalog no longer has any effect. A project that does not install the skeleton stays on 4.3 without a warning, because 4.3 sets no condition on the core: it requires `^5.0` itself.
- **PHP 8.3.** 3.5 is the last minor that supports it, and the next one needs PHP 8.4. Plan the move of your server before you leave 3.5.
- **Session cookie over HTTPS.** It is now `Secure`, so a visitor who goes from HTTPS to HTTP loses the session. Redirect HTTP to HTTPS. Behind a proxy that ends TLS, declare the proxy in `framework.trusted_proxies`, otherwise the shop takes the request for HTTP and the cookie is not `Secure`.
- **LiipImagineBundle.** A project created before 3.5 sets `templating: false` under `liip_imagine` in `config/packages/liip_imagine.yaml`, or runs `composer recipes:update liip/imagine-bundle`.

- **API Platform.** `thelia/core` requires `api-platform/symfony` `^4.4.13`. A project that pins an older version in its own `composer.json` raises it.
- **A shop already on a 3.5 development version** runs `setup/update/sql/3.5.0.sql` again (it can be replayed), then empties `var/propel` and the cache. An instance whose `trade_terms` table lacks the `restricts_payment_modules` column is reinstalled, since the script only creates it with the table.

### Customer passwords

- **Removed methods.** `Customer::verifyPasswordLength()` and `CustomerRegistrationInput::validatePasswordLength()` are removed. A form that takes a customer password uses the constraint `Thelia\Domain\Customer\Validator\CustomerPassword`.
- **Stronger rule.** On an updated shop that never set `password.length`, the minimum goes from 4 to 12 characters, and a new password also needs a lowercase letter, an uppercase letter, a digit and a special character. This applies to registration, guest account creation, password change and reset, the customer sheet of the back office and the API. Existing passwords still sign in. A child theme or a module that states or checks the old minimum (help text, `minlength`, script) updates it, and an integration that creates customers through the API sends passwords that meet the rule. `password.length` changes the minimum length only.

### Back office and installation

- **Messages edited in the back office.** Their subject and their body use an allow list of Twig tags, filters, functions and objects since TwigEngine 1.1.9. Run `php Thelia mail:check-messages` after the update, because a message it refuses is no longer sent and only the logs of the shop say so.
- **CSRF token in the URL.** The token is read from the `_token` body field or the `X-CSRF-Token` header only. A module that builds `?_token=` links answers 403 or 400: send the token in the body. While you update it, `thelia.token.accept_query_string: true` under `parameters` in `config/services.yaml` accepts it again.
- **Web installation wizard removed.** `THELIA_SETUP_WIZARD_DIRECTORY` is no longer defined: drop any use of it, and install with `bin/install`.
- **Delivery block of the order page.** The hook `order-edit.delivery-module-bottom` loses its `module` argument and calls every module that listens to it, where it called only the carrier of the order. A module that relied on it shows its block on the orders of other carriers: compare `module_id` with the id of the module.
- **Product sheet of `default-twig`.** An overridden sheet that still posts `price[]`, `quantity[]`, `reference[]`, `weight[]`, `sale_price[]` or `ean_code[]` is not saved, and the back office says so. Name each field by the id of its combination (`price[12]`), and drop `price_with_tax` and `sale_price_with_tax`. The hooks `product.details-pricing-form`, `product.details-details-form` and `product.details-promotion-form` move into the unfolded line of the grid and receive the id of the combination in `pse`: a script of a module that looks for the old form around its block is adapted.
- **Translation domain of `default-twig`.** The back-office theme (2.0.0) translates in the `backoffice` domain (`translations/backoffice.<locale>.php`). A project that overrides a back-office text in `translations/messages.<locale>.*` moves it to `translations/backoffice.<locale>.*`, and code that translates such a text outside `/admin` names the domain.
- **Search log classes of `default-twig` removed.** The search tab of the conversion report gives way to the new search screens. `SearchLogReportBuilder`, the classes of `Service\Report\SearchLog`, `DTO\Report\{SearchLogAvailability,SearchLogReport,SearchTerm}` and `reports/_search_log.html.twig` no longer exist: a project that extends or overrides one of them drops it.
- **Access on each module.** A profile that manages modules needs the access on each module it works on, on top of `admin.module` (since 3.4.6). Give it in the Modules tab of the profile; until then the back office and the admin API answer 403 for that module.
- **Attributes and features added to the templates.** A module that creates one with `AttributeCreateEvent` or `FeatureCreateEvent` and wants it in every product template calls `setAddToAllTemplates(true)`: without it, the attribute joined them all until now.
- **Invokable admin controllers.** A controller with `__invoke()` that extends `BaseAdminController` now needs a signed-in administrator. Set the route default `not-logged` to `'1'` when it has to stay open.

### New rights

Three rights are copied from the right on the products, with the same access: `admin.supplier`, `admin.supplier-order` and `admin.purchase-price`. A profile that manages the catalog therefore sees the purchase prices and the margins after the update, so remove `admin.purchase-price` from the profiles that must not. `admin.search.log` is given in read-only to the profiles that could read the products.

These are granted to no profile: `admin.company`, `admin.quote`, `admin.customer.credit`, `admin.order.payment-refund`, `admin.customer.impersonation`, `admin.customer.impersonation.log`, `admin.newsletter` and `admin.configuration.state`. Only super administrators reach their screens until you give them.

The return settings screen (`/admin/configuration/order-returns`) is opened by `admin.configuration.order-return-reason`, not by a new right. A profile that could view and update the return reasons can also switch returns on and change their settings after the update, so remove that right from the profiles that must not.

A profile that could save texts under `admin.configuration.language` also gets the update right on `admin.configuration.translations`.

### Scheduled tasks

A shop that runs a worker (`messenger:consume scheduler_thelia`) has nothing to do. A shop on a crontab adds these lines, and never uses both ways at once.

```
20 * * * * php /path/to/shop/Thelia order:unpaid-followup
45 3 * * * php /path/to/shop/Thelia order-return:expire-unanswered
10 * * * * php /path/to/shop/Thelia order-approval:process
50 3 * * * php /path/to/shop/Thelia quote:expire
```

The first two do nothing until you save a schedule or a delay in their settings. `UPDATE.md` says what each of them does once you have.

### Install scripts

`bin/install` and `thelia:install` stop on a database that holds customers or orders other than demonstration data. A script that reinstalls over one passes `--erase-existing-data`. Both commands take `--default_language=fr` to install the shop in another language than English.

### Constructors and method signatures

- **Copies of core classes.** A project that replaces a class of the core with its own copy, such as `Thelia\Model\Order` or `OrderAmountSql`, makes the copy again from the 3.5 sources. The core calls methods an older copy does not have, and the back office answers 500 on its first page.

A class built by the container, and a module that only reads a service from it, needs nothing. A project or a module that extends, decorates or builds one of these classes by hand declares the new arguments and passes them to `parent::__construct()`.

- **Core.** `Action\Customer`, `OrderFactory`, `PdfRender`, `PriceTierPublisher` (second argument), `PriceListLineImport`, `ReservedSalePriceResolver` (second argument, a `TaxCalculatorLoader`), `ReachableOrder`, the admin API processors of company customers, order returns, order shipments and quotes, `EffectivePriceListener`, `ProductSaleElementsAccessService`, and the final services listed under "Breaking changes" in the CHANGELOG.
- **`PriceListCsvRow`** takes `?string $productReference` before `$error`: a call that passes the error by position passes it by name.
- **`default-twig`.** `PriceListController`, `PriceListWriter`, `DashboardStatsProvider`, `ConversionReportProvider` (which also loses the `$currentTab` argument of `compute()`), `OrderController`, `OrderListRowPresenter`, `SaleUnitValuesWriter`, `SaleUnitValuesContextBuilder`, and the controllers, repositories and services that read customers (`PortfolioAccess`).
- **Flexy child themes.** `Forms\Address\Base`, `Forms\Address\Account`, `Layouts\AccountOrders\Base`, `Organisms\QuickOrderTable\Base`, `Organisms\Delivery\Base`, `Form\AddressEditForm` and the cart and checkout actions of `CheckoutController` take new arguments.
- **Flexy `format_quantity`.** `FlexyBundle\Twig\QuantityExtension` loses `getFilters()` and `formatQuantity()`: the filter of the core applies. PHP code uses `Thelia\Domain\Catalog\Quantity\QuantityFormatter::format()`.
- **Imports.** A class that extends one of the imports of the core, declares `importData(array $data): ?string` and returns the result of its parent widens the return type to `string|TranslatableMessage|null`.
- **New optional arguments.** A class that overrides one of these methods adds the arguments to its signature: `ExportHandler::export()` (`?array $filters`, `bool $purchasePrices`, `?int $portfolioOfAdminId`), `ImportHandler::import()` (`?Admin $admin`), `AddressService::createAddressEvent()` (`bool $mayBecomeDefault`), `Action\Coupon::resolveCouponModel()` (`?int $saleUnitId`), `BasePriceLoader::load()` (`?int $currencyId`), `ComposerHelper::addPsr4NamespaceToComposer()` (`?string $projectRoot`), `ImportJob::getRowErrorList()` (`?string $locale`), `OrderProductFactory::createOrderProduct()` (`?array $knownCosts`) and `createBundleLine()` (`array $componentQuantities`, `?array $knownCosts`).
- **Flexy account actions** take new required arguments. `AccountController::addressCreate()` and `addressUpdate()` also receive `EventDispatcherInterface` and `CompanyFacade`, `address()` and `addressDefault()` receive `AddressAccess`, `AccountOrderController::order()` receives `Request` before `$orderId`, and `AccountSubscriptionController::show()` receives `StoredPaymentMethodsAvailability` after `$id`. A child theme that overrides one of them takes the new signature.
- **`OrderEditRefusal`** has a new case, `BelowInstantPayments`, refused when an edit leaves the payment provider nothing to charge. An exhaustive `match` on the enum adds it.
- **A theme other than Flexy** that resumes the cart of a sale unit without a domain calls `Session::setSaleUnitId()` itself.
- **`setCustomerDefaultDeliveryAddress()`** (`DeliverySetupService`, `ShippingFacade`) returns a `bool` instead of nothing. It does nothing for a guest customer.
- **`OrderStatusTransitionRefusedException`** is no longer `final`.

### PDF themes

A theme that overrides the invoice or the credit note of the CreditNote module has three new Twig functions.

- `order_fixed_taxes_in_base(order_id)` gives the part of the bases of `order_tax_breakdown` that is made of taxes of a fixed amount, such as an eco-contribution. Print it under the table by rate, otherwise the bases add up to more than the total without tax.
- `order_line_totals(order_id)` gives the total without tax of each line, by order line id. They add up to the total of the items in both rounding modes.
- `credit_note_amounts(credit_note_id)` gives `lines` (by credit note line id: `rate`, `untaxed`, `taxed`), `rates` (`rate`, `base`, `tax`), `rates_before_discount`, `fixed_taxes`, `gross`, `untaxed_discount`, `untaxed`, `tax` and `taxed`, or `null` for an unknown credit note. `rates_before_discount` is true for a credit note issued before CreditNote 5.1.1 on a discounted order: the amounts are the original ones and the rates come before the discount, so print them above it. A `credit-note.html.twig` that computes the taxes from the lines gives them before the discount.

### Loops

The `customer`, `address` and `order` loops return no row when nobody is signed in and the template does not say whose rows it wants. Check the templates rendered without a signed-in customer, such as e-mails, PDF documents and back-office pages.

- `customer` takes `current="false"`.
- `order` takes `customer="*"` or the id of a customer.
- `address` takes the id of a customer.

### Delivery modules

`getAllDeliveryData()` and `clearDeliveryData()` now read the session. What a module stores with `setDeliveryData()` is erased once the order is placed, where it used to stay.

### Payment modules

- A module that does not support payment retries (`supportsPaymentRetry()`) and keeps its provider reference in its own table can be asked to charge twice for an unpaid order the shop edited. Write the reference in `order.transaction_ref`, or support retries.
- A PayPal theme override of the `paypalScript` block of `paypal-payment.html.twig` posts the subscription to `/paypal/api/subscription` in `onApprove`, as the template of the module does.

### API

- **Newsletter subscribers.** `/api/admin/news_letters` asks for `admin.newsletter` instead of `admin.customer`. No profile holds it after the update, so grant it to the profiles whose API clients read or write the subscribers.
- **Order statuses.** `POST /api/admin/order_statutes` ignores `protectedStatus`, and answers 422 to an unknown `equivalentCode` or to an empty or used code.
- **Price lists.** `/api/admin/price_list_items` answers 422 to a price or discount that is not a number.
- **Default address.** Deleting it answers 409.
- **Partial credit notes.** An integration that took the discount off a partial credit note created by `POST /api/admin/credit_notes` itself stops doing so. CreditNote 5.1.1 does it.
- **Purchase price.** A client without the right `admin.purchase-price` that sends `purchasePrice` inside a product answers 403: it drops the property.
- **Another customer's order or address** answers 404 instead of 403 on `/api/front/account/orders/{id}` and `/api/front/account/addresses/{id}`.
- **Stock refusal.** A status change refused for lack of stock answers 409 on `PATCH /api/admin/orders/{id}` instead of 500.
- **Offline catalog.** `/api/front` serves the products, the categories and the brands that are online, with what belongs to them. The address of an offline one answers 404. If your application lists the products of an offline category, for a selection on its home page for example, put this category online or read it through the admin API from your server. If it shows past orders, take the title, the reference and the price from the order line, and expect a 404 for a product that is offline and for its images. A theme that uses `resources()` has nothing to change.
- **Hidden images and documents.** `/api/front` no longer serves an image or a document set as not visible. If your application shows one, make it visible or read it through the admin API from your server. A theme that uses `resources()` has nothing to change.
- **Files of hidden documents.** A document set as not visible is no longer copied to the public document cache, and the update removes the copies already there. A page or an e-mail that links to the file of a hidden document stops working, so make the document visible if your customers need it. If your code hides documents with a bulk query (`->update(['Visible' => 0])`) or in SQL, the copy stays because no model is saved. Save each document instead.

### Prices, stock and orders

- **Cancelling an order.** `Order::setCancelled()` leaves the order alone when its status changed in the database since it was read. Code that depends on the outcome reloads the order and checks `isCancelled()`.
- **Sales journal.** It refuses a line whose recorded percentage has no account in the chart, however low its price. A cheap line used to go under a neighbouring rate, so give each rate of the shop its account.
- **Orders shipped before they were paid.** The update writes the payment capture of each order that is paid, processing or sent and has no payment journal, so that it can be refunded. An order shipped on account before 3.5 and still unpaid gets one too: check that the money came in before you refund it.
- **Quantities.** An integration that receives, ships, returns or quotes a fraction of an article sold by the piece is refused: give the article its decimals on the product sheet, or send whole quantities.
- **Price tiers.** A new install uses the `lowest` tier policy: a price list line no longer wins over a cheaper promotion or discount. An updated shop keeps `tier`.
- **VAT regime.** The default, `per_country_rules`, changes no tax. Before choosing `one_stop_shop`, give each tax rule a rate for every member state the shop sells to.
- **Quantities with decimals.** `ReferenceQuantity::$quantity`, `QuickOrderLine::$quantity` and the column `customer_list_item.quantity` become decimal numbers. Code that reads them as `int` casts them or compares with `QuantityScale::isTheSameQuantity()`.
- **"Adjust the stock" status action.** It now chooses the stock operation applied with the status change, so the stock moves once. A listener of `ORDER_GET_STOCK_UPDATE_OPERATION_ON_ORDER_STATUS_CHANGE` checks `isSimulation()` and writes nothing then.
- **Guest carts with virtual products** no longer receive an address of the guest record: they use their own delivery or billing address.
- **Sale units.** `PRODUCT_SALE_ELEMENTS_LOW_STOCK_REACHED` and `StockIncrementer::incrementInAscendingId()` also report the own stock of a sale unit (`getSaleUnitId()`, `saleUnitId`): code that acts on the national stock skips those.
- **Coupon codes.** A code may name the promotions of several sale units: look one up with `CouponQuery::findOneByCodeForSaleUnit($code, CouponSaleUnitScope::current())` or `FacadeInterface::findOneCouponByCode()`.

### Customer addresses and tokens

- **Address reads** by the checkout, the delivery, the cart and the account go through `AddressAccess`: with a customer in context, an address of another customer is not found.
- **Stored tokens.** Remember-me and administrator password renewal tokens are stored as fingerprints. Code that writes `remember_me_token` or `password_renew_token` itself writes `TokenFingerprint::of($token)`. Administrators who relied on "remember me" sign in once more.
- **API refresh tokens** issued before 3.4.7, or before 3.3.6 on the 3.3 line, are refused, so an API client that holds one logs in once more. Code that calls `RefreshTokenService::issue()` passes `CredentialMark::of($user)` as fourth argument.
- **Browser sessions** end when the password changes, except in the browser that changes it. Sessions open during the update are kept: empty them once if you suspect an intruder.

### Imports and exports

- **Rights on the exports.** The exports drawn from orders, returns and customers need the view right on what they hold, on top of the right on the exports. Give it to the profiles that run them, scheduled reports included.

A file produced or read by an external tool is worth checking after the update: the product price imports refuse unknown currencies and `promo` values other than `0`, `1`, `true` or `false`, and several exports change their rows or columns. The prices export has a new last column, `exchange_rate`: a tool that reads the file by column position allows for it. A price in a currency imported before 3.5 that had no effect is sold as soon as the same file is imported again. See "Fixed" in the CHANGELOG.

## Deprecations

### `Loop\Cart::getDispatcher()`

`Thelia\Core\Template\Loop\Cart::getDispatcher()` is deprecated since 3.5 and will be removed in 4.0. Read the protected `$dispatcher` property, typed on `EventDispatcherInterface`.
