# Sales representatives and impersonation

A **sales representative** is an administrator whose view of the shop's customers is
bounded by a **portfolio**: the customers assigned to them one by one, the customers of
the customer groups assigned to them, and the buyers of the companies assigned to them.
A representative can also **act on behalf of** a customer of their portfolio on the
storefront, to prepare a cart, check what the customer sees, or place an order for them
when the shop allows it.

The feature is off until an administrator is marked as a sales representative. An
administrator who is not marked sees every customer, exactly as before, and pays no
query for it.

## The portfolio

| Table | Holds |
|---|---|
| `admin.is_sales_rep` | the marker: only a marked administrator is bounded |
| `sales_rep_portfolio` | one row per assignment: a customer, a customer group or a company |

The marker decides, whatever the profile: a marked administrator with the superadmin
profile is bounded too. An assignment to a group or a company follows its members: a
customer who joins the group, or a buyer attached to the company, enters the portfolio
with no new row. Deleting the administrator, the customer, the group or the company
deletes the assignments that name it.

`SalesRepPortfolioService` writes the assignments and the marker. `PortfolioResolver` is
the one place that answers which customers an administrator reaches:

| Method | Answers |
|---|---|
| `isRestricted(?Admin)` | whether the administrator is bounded at all |
| `reaches(int $customerId, ?Admin)` | whether one customer is in the portfolio (memoized per request) |
| `restrictQuery(ModelCriteria, string $column, ?Admin)` | bounds a Propel query on a customer id column |
| `sqlCondition(string $column, ?Admin)` | the same bound for raw SQL (`1 = 1` when not restricted) |
| `customerIdsSubqueryForAdminId(int)` | the bound for a job or report that only carries an admin id |

With no administrator given, the resolver reads the one signed in to the back office or
authenticated on the admin API.

### Where the portfolio applies

| Surface | Bound |
|---|---|
| Admin API (`/api/admin/...`) | customers, addresses, orders and their lines, shipments, returns, payments, carts, quotes, company buyers, subscriptions, saved payment methods, and the price list assignments, assortment rules and tags that name a customer. A row out of the portfolio answers 404, like a row that does not exist; a write naming a customer out of the portfolio is refused as for an unknown customer |
| Reports | `SalesReportCriteria::$portfolioOfAdminId`, applied in `ReportQuery::scopeCondition()` |
| Exports | export types implementing `CustomerPortfolioScopedExportInterface`; an export job carries the administrator who launched it |
| Sales journal, due payments, order approvals | the admin readers take the administrator's id |

The companies themselves are not bounded: with the right on the companies (`admin.company`), a sales representative reads
and edits every company of the shop, its roles and its settings. The portfolio narrows their buyers only. Leave that right
out of the profile of a representative who should not see the other companies.

The newsletter screen is not bounded either: it has its own right, `admin.newsletter`, which no profile holds until an
administrator gives it. Leave it out of the profile of a representative who should not see every subscriber.

A console export or a scheduled report has no administrator and stays unbounded. The
conversion funnel counts carts, most of them anonymous, and no portfolio narrows it: it is
hidden from a sales representative, like the scheduled reports. Its export implements
`ShopWideExportInterface`, which `ExportHandler::export()` refuses when a portfolio bounds
the export. The VAT by country export is refused in the same way: the shop declares its VAT
as a whole.

## Acting on behalf of a customer

The administrator stays signed in to the back office and the customer is put in the same
session, as a sign-in would, without the sign-in itself: no `CUSTOMER_LOGIN` event, no
remember-me cookie, no cart taken along. Symfony's `switch_user` is not used: it needs a
single firewall and user provider for administrators and customers, which Thelia keeps
apart.

### Who may

Both are required, checked when the link is issued, when it is opened, and again on every
request of the impersonation:

- the `admin.customer.impersonation` resource with the VIEW right;
- the customer in the administrator's portfolio (an administrator who is not marked
  reaches every customer).

A guest customer, or a disabled one when e-mail confirmation is on, cannot be
impersonated. One impersonation at a time per session.

### The entry link

`ImpersonationService::entryUrl($customerId)` returns a URL to `GET /impersonation/start`
(route `impersonation.start`), signed by `UriSigner` and valid for two minutes. It carries
a random token only: the customer it opens is kept in the session of the administrator who
asked for it, so the link opens nothing in another browser. The token is spent on first
use, and the unique key on `impersonation_log.token_fingerprint` (a SHA-256 of the token)
refuses it a second time in any session.

`POST /impersonation/stop` (route `impersonation.stop`, CSRF token id
`impersonation_stop`) ends it and redirects to the customer's sheet in the back office,
or to the back office home.

### What is refused while it runs

`ImpersonationGuardListener` refuses with 403, by route name and before any controller
runs, every action listed in `ImpersonationGuardListener::FORBIDDEN_ROUTES`: changing the
password, the e-mail address or the identity of the account, exporting the personal data,
the forgotten-password and reset flows, signing in or registering another account, and
inviting someone to a company or accepting an invitation (the account it creates or attaches
would outlive the impersonation). The decisions kept under the name of the customer are refused
too: editing the company or its buyers, answering or commenting on an order approval, and
pausing, resuming or cancelling a subscription or changing its payment method. The company, the
buyers, the answer to an approval and the life of a subscription have their screen in the back
office, where the administrator decides under their own name. Signing the customer out ends the impersonation instead and
redirects like the stop button: the theme's logout never runs, so the account the browser was
signed in with before stays signed in, with its remember-me cookie.

Any other write goes through and leaves a line in `admin_log` under the name of the administrator,
with the resource `admin.customer.impersonation` and the id of the customer. This is how a quote
accepted on behalf of a customer can be told from one the customer accepted.

The front API (`/api/front/...`) is stateless and authenticated by JWT: it never reads
this session, so no token can be obtained for the customer through an impersonation.

### It ends by itself when

| `end_reason` | When |
|---|---|
| `resumed` | the administrator stops it, or signs the customer out |
| `out_of_portfolio` | the customer left the portfolio |
| `revoked` | the right was taken away, or the session holds another customer |
| `admin_logout` | the administrator signed out or is no longer in the session |
| `expired` | reserved for an impersonation closed after the session expired |

The end always succeeds, whatever state the session is in, and gives the session back the
customer, the cart, the promotion codes, the consents and the delivery and payment choices it held before.

### The cart

The impersonation starts on an empty cart of the customer. The cart cookie of the browser
is neither read nor written while it runs: the administrator's own anonymous cart is never
handed to the customer, and is found again afterwards. A session the customer opened
elsewhere is not touched.

### Payment

`impersonation_payment_mode` decides what the administrator may pay with, through
`CustomerGroupPaymentPolicy`, the one judge every payment path asks:

| Value | Effect |
|---|---|
| `forbidden` (default) | no payment module is offered and no order can be placed. The representative sees the shop as the customer does. The cart they fill stays in the impersonation, the customer does not find it in their own session |
| `deferred` | only modules implementing `DeferredPaymentModuleInterface`: payment on account for now, as Cheque and WireTransfer do not implement it yet |
| `allowed` | every module the customer could use |

Any other value reads as `forbidden`. `OnAccountPaymentModuleInterface` extends
`DeferredPaymentModuleInterface`; a payment module that takes no payment when the order
is placed implements it, with nothing to write.

### Orders placed on behalf

The order keeps the administrator in `order.placed_by_admin_id` (no foreign key: the trace
survives the administrator). It is set from the session that places the order, never from
the request. The order is counted on the impersonation's log line, and the customer
receives the `order_placed_by_sales_rep` e-mail (variables `order_id`, `order_ref`,
`sales_rep_name`) unless `impersonation_notify_customer` is `0`. The `order` loop publishes
`PLACED_BY_ADMIN_ID` and `PLACED_BY_ADMIN_NAME` (empty when the customer placed the order or
the administrator was deleted); the default PDF theme prints the name on the invoice.

### What a theme shows

The default front-office theme renders a banner on every page while an impersonation runs,
outside of any block a page could override, with no way to close it: the name of the
customer and a form that posts to `impersonation.stop`. It reads
`ImpersonationService::current()`, which costs no query. Its `acting_on_behalf()` Twig
function hides the forms the guard refuses. A theme of its own must show the same banner:
the guard refuses the actions, the banner is the one sign the administrator sees.

The default e-mail theme ships `order_placed_by_sales_rep.html.twig` and
`order_placed_by_sales_rep.txt.twig`.

## The log

`impersonation_log` keeps one line per impersonation: the administrator (id and login,
kept if the administrator is deleted), the customer, the start, the end and its reason,
the IP address and the number of orders placed. An impersonation that cannot be logged
does not start. The resource `admin.customer.impersonation.log` gives access to it in the
back office. A sales representative reads their own lines only, on the screen as in the
export, whatever the filters ask: `PortfolioResolver::restrictImpersonationLog()`.

## Events

| Event (dispatched by class name) | When |
|---|---|
| `ImpersonationStartedEvent` | the customer is in the session and the log line is written |
| `ImpersonationEndedEvent` | the session is given back, with the reason |

## Settings

| Config key | Default |
|---|---|
| `impersonation_payment_mode` | `forbidden` |
| `impersonation_notify_customer` | `1` |

No profile is granted the new resources by the update: an administrator with a profile
gets them by an explicit choice.
