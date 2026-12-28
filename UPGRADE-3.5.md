# Upgrade from 3.4 to 3.5

## Breaking changes

These changes ship in a minor release, which departs from `BC-PROMISE.md`. Each entry says what changed and what to do; `CHANGELOG.md` holds the full detail.

### Before the update

- **Encryption key.** Generate a key with `openssl rand -base64 32`, declare it as `THELIA_ENCRYPTION_KEY`, update, then run `php Thelia thelia:secrets:encrypt` once. The `thelia:secrets:*` commands arrive with 3.5 and cannot run before the update. Without the key the shop runs and reads the secrets stored in clear, but saving a secret raises `EncryptionKeyException` and no payment method can be stored.
- **LiipImagineBundle.** A project created before 3.5 sets `templating: false` under `liip_imagine` in `config/packages/liip_imagine.yaml`, or runs `composer recipes:update liip/imagine-bundle`.

- **API Platform.** `thelia/core` requires `api-platform/symfony` `^4.4.11`. A project that pins an older version in its own `composer.json` raises it.
- **A shop already on a 3.5 development version** runs `setup/update/sql/3.5.0.sql` again (it can be replayed), then empties `var/propel` and the cache.

### Customer passwords

- **Stronger rule.** On an updated shop that never set `password.length`, the minimum goes from 4 to 12 characters, and a new password also needs a lowercase letter, an uppercase letter, a digit and a special character. This applies to registration, guest account creation, password change and reset, the customer sheet of the back office and the API. Existing passwords still sign in. A child theme or a module that states or checks the old minimum (help text, `minlength`, script) updates it, and an integration that creates customers through the API sends passwords that meet the rule. `password.length` changes the minimum length only.

### Back office and installation

- **CSRF token in the URL.** The token is read from the `_token` body field or the `X-CSRF-Token` header only. A module that builds `?_token=` links answers 403 or 400: send the token in the body. While you update it, `thelia.token.accept_query_string: true` under `parameters` in `config/services.yaml` accepts it again.
- **Web installation wizard removed.** `THELIA_SETUP_WIZARD_DIRECTORY` is no longer defined: drop any use of it, and install with `bin/install`.
- **Translation domain of `default-twig`.** The back-office theme (2.0.0) translates in the `backoffice` domain (`translations/backoffice.<locale>.php`). A project that overrides a back-office text in `translations/messages.<locale>.*` moves it to `translations/backoffice.<locale>.*`, and code that translates such a text outside `/admin` names the domain.
- **Search log classes of `default-twig` removed.** The search tab of the conversion report gives way to the new search screens. `SearchLogReportBuilder`, the classes of `Service\Report\SearchLog`, `DTO\Report\{SearchLogAvailability,SearchLogReport,SearchTerm}` and `reports/_search_log.html.twig` no longer exist: a project that extends or overrides one of them drops it.
- **Access on each module.** A profile that manages modules needs the access on each module it works on, on top of `admin.module` (since 3.4.6). Give it in the Modules tab of the profile; until then the back office and the admin API answer 403 for that module.
- **New rights.** `admin.order.payment-refund` and `admin.customer.credit` are among the new rights. Only super administrators reach a new screen until you give its right to the profiles that need it.
- **Scheduled tasks.** `order:unpaid-followup` and `order-return:expire-unanswered` are part of the Thelia scheduler. A shop that runs a worker (`messenger:consume scheduler_thelia`) has nothing to do; a shop on a crontab adds them.

### Constructors and method signatures

A class built by the container, and a module that only reads a service from it, needs nothing. A project or a module that extends, decorates or builds one of these classes by hand declares the new arguments and passes them to `parent::__construct()`.

- **Core.** `Action\Customer`, `OrderFactory`, `PdfRender`, `PriceTierPublisher` (second argument), `PriceListLineImport`, `ReservedSalePriceResolver` (second argument, a `TaxCalculatorLoader`), `ReachableOrder`, the admin API processors of company customers, order returns, order shipments and quotes, `EffectivePriceListener`, `ProductSaleElementsAccessService`, and the final services listed under "Breaking changes" in the CHANGELOG.
- **`PriceListCsvRow`** takes `?string $productReference` before `$error`: a call that passes the error by position passes it by name.
- **`default-twig`.** `PriceListController`, `PriceListWriter`, `DashboardStatsProvider`, `ConversionReportProvider` (which also loses the `$currentTab` argument of `compute()`), `OrderController`, `OrderListRowPresenter`, `SaleUnitValuesWriter`, `SaleUnitValuesContextBuilder`, and the controllers, repositories and services that read customers (`PortfolioAccess`).
- **Flexy child themes.** `Forms\Address\Base`, `Forms\Address\Account`, `Layouts\AccountOrders\Base`, `Organisms\QuickOrderTable\Base`, `Organisms\Delivery\Base`, `Form\AddressEditForm` and the cart and checkout actions of `CheckoutController` take new arguments.
- **Flexy `format_quantity`.** `FlexyBundle\Twig\QuantityExtension` loses `getFilters()` and `formatQuantity()`: the filter of the core applies. PHP code uses `Thelia\Domain\Catalog\Quantity\QuantityFormatter::format()`.
- **Imports.** A class that extends one of the imports of the core, declares `importData(array $data): ?string` and returns the result of its parent widens the return type to `string|TranslatableMessage|null`.
- **`setCustomerDefaultDeliveryAddress()`** (`DeliverySetupService`, `ShippingFacade`) returns a `bool` instead of nothing. It does nothing for a guest customer.
- **`OrderStatusTransitionRefusedException`** is no longer `final`.

### API

- **Purchase price.** A client without the right `admin.purchase-price` that sends `purchasePrice` inside a product answers 403: it drops the property.
- **Another customer's order or address** answers 404 instead of 403 on `/api/front/account/orders/{id}` and `/api/front/account/addresses/{id}`.
- **`expectedQuantity`** (`/api/admin/replenishment_lines`, the overstock export) no longer counts draft supplier orders. A client that read it as "ordered or in draft" adds `expectedInDraft`.
- **Stock refusal.** A status change refused for lack of stock answers 409 on `PATCH /api/admin/orders/{id}` instead of 500.

### Prices, stock and orders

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
- **API refresh tokens** issued before the update are refused, so each API client logs in once more. Code that calls `RefreshTokenService::issue()` passes `CredentialMark::of($user)` as fourth argument.
- **Browser sessions** end when the password changes, except in the browser that changes it. Sessions open during the update are kept: empty them once if you suspect an intruder.

### Imports and exports

- **Rights on the exports.** The exports drawn from orders, returns and customers need the view right on what they hold, on top of the right on the exports. Give it to the profiles that run them, scheduled reports included.

A file produced or read by an external tool is worth checking after the update: the product price imports refuse unknown currencies and `promo` values other than `0`, `1`, `true` or `false`, and several exports change their rows or columns. See "Fixed" in the CHANGELOG.

## Deprecations

### `Loop\Cart::getDispatcher()`

`Thelia\Core\Template\Loop\Cart::getDispatcher()` is deprecated since 3.5 and will be removed in 4.0. Read the protected `$dispatcher` property, typed on `EventDispatcherInterface`.
