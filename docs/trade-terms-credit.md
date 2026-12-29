# Trade terms, credit account and payment on account

A merchant selling to professionals agrees conditions with each of them: pay within 30 days end of month, a credit limit of
5,000, free delivery from 500, no cash on delivery. Trade terms name those conditions, a credit account says how much a
customer may still owe, and a payment on account lets the customer order now and pay later, by transfer or cheque, outside
the shop. The core resolves the terms of a customer, counts what they owe, filters what the checkout offers, judges an
order against the limit under a lock, and records the settlements. A separate module, `PayOnAccount`, is the payment
module that ships with it.

It is written for developers who work on the feature or build a module on top of it. The behavior itself is specified by
the test suites named at the end.

## The model

```mermaid
erDiagram
    trade_terms ||--|| trade_terms_i18n : "title"
    trade_terms ||--o{ trade_terms_assignment : "who the terms apply to"
    trade_terms ||--o{ trade_terms_module : "payment and delivery modules allowed or denied"
    trade_terms_assignment }o--o| customer_group : "exactly one target per row"
    trade_terms_assignment }o--o| customer : "exactly one target per row"
    trade_terms_assignment }o--o| company : "exactly one target per row"
    customer ||--o{ order : "order.customer_id"
    order ||--o{ order_settlement : "what the customer paid, never deleted"

    trade_terms {
        string code "unique machine name"
        int payment_delay_days "0 to 3650 in the back office"
        string payment_delay_start "invoice_date or end_of_month"
        decimal early_payment_discount "percent, informative"
        decimal free_shipping_from "default currency, NULL for none"
        decimal credit_limit "default currency, NULL for no right to pay on account"
        int priority "default 100, lowest first"
        bool active
    }
    trade_terms_module {
        int module_id
        string access "allow or deny"
    }
    order_settlement {
        decimal amount "currency of the order"
        date paid_at
        string method
        string reference "nullable"
        string note "nullable, plain text"
        int admin_id "plain column, no foreign key"
        string admin_login
        datetime cancelled_at "NULL while it counts"
        string cancel_reason
    }
    order {
        date due_date "set at invoicing"
        bool outstanding "counts in the outstanding"
    }
    customer {
        bool credit_blocked
        datetime credit_override_until "NULL when none"
    }
```

An assignment row targets one customer group, one customer or one company, and a set is assigned to a given target at
most once (one unique key per target). Deleting a set, a group, a customer or a company deletes the assignments that
point to it. `trade_terms_module.access` is `allow` or `deny`; the semantics are in [Checkout](#checkout).
`order_settlement.admin_id` and `cancelled_by_admin_id` are plain columns with no foreign key, and the login is copied on
the row, so a settlement outlives the account of the administrator who entered it. `customer.credit_blocked` and
`credit_override_until` are also columns of `customer_version`: the history of blocks and overruns, with their dates and
authors, is the version history of the customer. The update script `3.5.0.sql` creates the tables and columns, the right
`admin.customer.credit` and the setting `credit_outstanding_includes_unshipped`; a shop that uses none of it behaves as
before.

## Which terms apply to a customer

`Thelia\Domain\TradeTerms\TradeTermsResolver::for()` returns the one set that answers for a customer, never a blend of
several (`ApplicableTradeTerms`: the set and its `TradeTermsOrigin`, `Customer`, `Company` or `CustomerGroup`).

- A set applies when it is active and assigned to the customer, to their company or to their customer group.
- The lowest `priority` wins. A tie goes to the set assigned to the customer, then to the one assigned to their company,
  then to the one assigned to their group, then to the oldest set (lowest id).
- A visitor, a guest account and an account not stored yet have no terms: a guest row is reusable by e-mail, which proves
  no membership anywhere.
- The group and the company are read back from the database, not from the object the session holds.
- The answer is remembered for the request. A caller that changes the assignments of a customer in the same request calls
  `forget($customerId)`.
- A shop with no active set costs a signed-in customer one statement per request (`shopHasActiveTerms`), not three, and
  every consumer below short-circuits on a `null` answer.

A customer whose terms have no `credit_limit` has terms but no right to pay on account.

## The outstanding

`Thelia\Domain\Credit\Service\OutstandingCalculator` computes what a customer owes. It is never a counter, so it cannot
drift: one SQL statement sums it from the orders and the settlements.

What counts:

- The orders of the customer flagged `order.outstanding`, cancelled and refunded orders left out (the status lists of
  `OrderStatusQuery`, so custom statuses that stand for them are left out too).
- The total of the invoice (`OrderAmountSql`, taxes and postage included) less the settlements that were not cancelled.
- What an instant payment module (a gift card, a credit note) took of the order comes off it as well, until the part is
  given back. A part never taken is owed: a settlement pays it, and the one that clears the balance moves the order to paid.
- An order never takes the outstanding below zero for the others: an order edited down under what was settled owes
  nothing, it does not lend.
- The shop setting `credit_outstanding_includes_unshipped` (1 by default, seeded by the install and by the update; `0` is a
  value, not an absence). At 0, an order counts only once it has an invoice reference or a shipped status.

The outstanding is in the default currency of the shop. Each order is divided by the rate it was placed at.
`order.currency_rate` is a `FLOAT`, which stores 0.85 as 0.8500000238...: the division reads it as `CAST(... AS
DECIMAL(16,6))`, so the calculator and the checkout, which reads the rate as 0.85, judge the same figure.

Example. A customer orders in a currency whose rate is 0.85. The order totals 850.00, 170.00 were settled, so 680.00 is
left in the currency of the order and the outstanding is 680.00 / 0.85 = 800.00.

| Method | Use |
|--------|-----|
| `outstandingOf($customer)` | Remembered for the request. For display and for the checkout. |
| `outstandingWithoutMemo($customerId, $connection)` | For a decision under a lock. Nothing is kept. |
| `settledOnOrder($orderId)` | Settlements not cancelled, plus the parts instant modules paid, in the currency of the order. |
| `balanceOfOrder($orderId)` | Total less what `settledOnOrder()` holds, in the currency of the order. Negative when edited down. |
| `balanceLeftOnAccount($orderId)` | For the check at placement: the balance less the instant parts about to be taken. |
| `ageingOf($customerId, $today)` | What is owed by bracket: not due, 1 to 30, 31 to 60, 61 to 90 and over 90 days after `due_date`. An order with no due date is not due. |

`Thelia\Domain\Credit\Service\DuePaymentsReader` lists the orders still to settle, oldest due date first (no due date
last), 25 to a page (`page()`), or in chunks of 500 for an export (`each()`). It counts the very orders the calculator
counts, and an order with nothing left is not listed, so the remaining amounts of a customer add up to their outstanding.
`DuePaymentsFilter` narrows by customer, company and ageing bracket (`AgeingBracket`). Selection, count and sum are
computed by the database.

## The due date

`SetDueDateOnInvoicingListener` listens to `ORDER_UPDATE_STATUS` at priority 63, right after the invoice date is written
and the invoice reference numbered (priority 64). It writes `order.due_date` once, for an order flagged `outstanding`
whose customer has terms at that moment. Changing the terms later does not move an invoice already due. It reads the
invoice date, not the reference, so it does not depend on the reference numbering being on.

`PaymentDelayStart` has two starting points. With an invoice dated 2026-12-10 and a delay of 30 days:

| `payment_delay_start` | Due date |
|-----------------------|----------|
| `invoice_date` | 2027-01-09 |
| `end_of_month` | 2027-01-31 (the end of the month the invoice date plus the delay falls in) |

## Settlements

`Thelia\Domain\Credit\Service\SettlementService` records what a customer paid on an order, outside the payment module.

- `record($order, $amount, $paidAt, $method, $reference, $note, $admin)` holds the order row for the whole operation, so
  two settlements recorded at the same moment cannot add up to more than the order owes. The amount is in the currency of
  the order. The note has its tags stripped.
- It refuses, with `InvalidSettlementException`: an amount that is not a positive decimal, one more precise than the
  currency (10.555 in euros), an amount above the balance left, a missing method, a method over 100 characters, a reference over 255, an order that is cancelled or refunded, an
  unknown order.
- A balance that holds a fraction of the smallest coin is cleared by its rounded amount: 3695.35 settles 3695.345, and the
  settlement holds 3695.345.
- When the balance reaches zero on an order in a not-paid status, the service moves it to paid with `ORDER_UPDATE_STATUS`,
  in the same transaction: both are written, or neither. An order in any other status keeps it.
- A settlement is never deleted. `cancel($settlement, $reason, $admin)` keeps the row with who cancelled it, when
  and why (reason required, 255 characters at most; an already cancelled settlement is refused). It does not move the order
  back to unpaid: what a payment taken back means for the order stays a decision of the shop.
- `replace($settlement, $reason, $amount, $paidAt, $method, $reference, $note, $admin)` changes a settlement without losing
  the previous value: under the lock of the order, it cancels the settlement with the reason given and records the new one,
  linked to it by `replaces_settlement_id`. The column is unique, so a settlement is replaced once; the new amount is checked
  against the balance the order would have without the old one, and the outstanding follows it.
- The payment journal of an order on account gets its capture when the balance reaches zero, not when the order ships, even
  if it was shipped long before (see [payment-transactions.md](payment-transactions.md)). Marking the order paid by hand
  while a balance is left writes no capture: record the settlement. The capture holds what was settled, and follows the
  settlements made, cancelled or replaced afterwards, so a cheque that bounced is no longer refundable.
- `CREDIT_SETTLEMENT_RECORD` and `CREDIT_SETTLEMENT_CANCEL` (`SettlementEvent`) are dispatched after the commit, both of them
  for a replacement.

The service takes the administrator as an argument and checks no right: the right and the anti-replay token are the job of
the caller (the back office does it, see [Back office](#back-office)).

## Blocking a customer and granting an overrun

`Thelia\Domain\Credit\Service\CreditAccountService` gives the position of a customer (`positionOf()`: limit, outstanding,
available, block, overrun, and the terms that apply) and writes what only an administrator decides.

- `block()` and `unblock()` write `customer.credit_blocked`. A block removes the payment on account whatever the available
  is, and is stronger than a running overrun.
- `grantOverride($customer, $until, $admin)` lets the customer pay on account beyond the limit until a moment. It is a date,
  never a flag: it ends by itself, and a date that is not in the future is refused (`InvalidCreditOverrideException`).
  `revokeOverride()` clears it.
- `available` is the limit less the outstanding and goes negative past the limit; it is `null` without a limit.
- Each write is read back from the database, saved with the login of the administrator as version author, and announced
  by `CREDIT_ACCOUNT_BLOCK`, `CREDIT_ACCOUNT_UNBLOCK`, `CREDIT_ACCOUNT_OVERRIDE_GRANT` or `CREDIT_ACCOUNT_OVERRIDE_REVOKE`
  (`CreditAccountEvent`).

## Checkout

### Payment and delivery modules

`TradeTermsModuleFilter` answers which payment and delivery modules the terms of a customer leave open, on top of the
restriction by customer group, which stays what it is.

- A `deny` always closes the module.
- Once the set has an `allow` for at least one module of a kind (payment or delivery), only the modules of that kind it
  allows stay open. The other kind is left alone.
- Deleting the last module of a kind a set allows does not open the others: `trade_terms.restricts_payment_modules` or
  `trade_terms.restricts_delivery_modules` goes to 1 and the kind stays closed, until the set allows a module of that kind
  again. Taking the last `allow` off by hand on the sheet opens the kind, as before.
- `VirtualProductDelivery`, which the shop sets by itself on a cart of virtual products, stays open next to an `allow`
  on another carrier. Only a `deny` closes it.
- A customer with no terms, a visitor and a guest are not restricted.

Payment: `TradeTermsPaymentOfferListener` listens to `MODULE_PAYMENT_IS_VALID` at priority 1024. It refuses a closed
module and stops the propagation, so the answer holds whatever a module would say. It never declares a module valid: the
judge of the core does. The options of the checkout (API and loop) and `CartGuard::checkValidPayment()` are built on this
event, and the guard asks the filter itself as well, as it does for the groups, so a listener above cannot reopen a module.

Delivery: `DeliveryModuleEligibilityChecker`, the `delivery` loop, `PostageEstimator` and the cart postage in
`Action\Cart` all leave out a carrier the terms close (one taken off the cart, as one a product excludes), and
`CartGuard::checkValidDelivery()` refuses it.

### Free delivery

`TradeTermsFreeShipping` waives the postage from `trade_terms.free_shipping_from` (default currency). The threshold is
read against the goods of the cart, taxed and net of the discount, without postage nor gift wrapping.
`ProductShippingRuleQuoter` applies it in `quote()` and `quoteOptions()`, which every postage quote goes through: the
carrier is asked first, and what it quoted is set to 0, the surcharges of the products included. The options listed
before the delivery address is complete are judged in the state of that address (the `State` is passed through
`DeliveryOptionsProvider`). The core has no free delivery threshold of its own for the shop; a coupon or a carrier that
waives the postage comes first.

### Eligibility for the payment on account

`OnAccountPaymentModuleInterface` is an empty marker extending `PaymentModuleInterface`. A payment module that implements
it takes no payment when the order is placed: the core, not the module, flags the order and gives it a due date.

`OnAccountEligibility::decide(?Customer, ?string $amount)` and `decideForCart(Cart)` return an `OnAccountDecision`:

| `OnAccountStatus` | When |
|-------------------|------|
| `not_entitled` | A visitor, a guest, no terms, or terms with no credit limit. |
| `blocked` | The account is blocked. Checked before the amount. |
| `over_limit` | The amount exceeds what is left of the limit and no overrun is running. An amount of zero never does. |
| `available` | None of the above. |

The decision carries the payment delay of the terms (`paymentDelayDays`, `paymentDelayStart`) and no amount, limit or
outstanding. The amount of a cart is the total the checkout charges, postage and gift wrapping included, brought back to the
default currency, less what a gift card or a credit note takes of it when the module can be combined with them
(`BalanceChargingPaymentModuleInterface`). A cart not priced yet (no carrier, no address) is judged on the customer alone. A module on account is
valid only when the decision is `available`.

`GET /api/front/payment/modules` adds `onAccount` (`status`, `paymentDelayDays`, `paymentDelayStart`) to a module on
account, for a customer who has the right to pay on account. It is `null` for any other module and customer, and for a
module the terms close, so no reason is given for it. It never carries a figure.

### The step `credit.on_account`

`OnAccountCreditStepProvider` is a mandatory step at position 2, skipped for a cart whose payment module is not on
account. It refuses with a `CreditOrderRefusedException` whose code a theme or the API can branch on, and whose message
holds no figure:

| Violation | Class |
|-----------|-------|
| `credit-limit-exceeded` | `CreditLimitExceededException` |
| `credit-account-blocked` | `CreditAccountBlockedException` |
| `credit-on-account-not-entitled` | `OnAccountNotEntitledException` |

The step is created in the checkout configuration the first time it is synchronized, like the company spending limit
step. Turning it off removes its screen, never its check (see [checkout-steps.md](checkout-steps.md)).

### Judgment under a lock at placement

The step judges the cart outside any lock: two carts of the same buyer can both pass it. When the order is written for a
buyer at the keyboard, `CreditPlacementGuard`, called by `OrderFacade`, judges it again inside the transaction of the
order.

1. `prepare()` returns a hold only when the payment module is on account.
2. `lock()` runs `SELECT ... FOR UPDATE` on the `customer` row, after the lock of the company row when there is one. The
   order is always company, then customer.
3. `verify()` forgets the terms and the outstanding the request remembers, reads them again without memory, and refuses
   when the account is blocked, when the customer has no right, or when what the order leaves on account exceeds what is left of the
   limit (unless an overrun is running).
4. An order that stands is flagged `outstanding` in the same transaction, so no moment exists where it is committed
   unflagged. `CountOnAccountOrderInOutstandingListener` (`ORDER_BEFORE_PAYMENT`, priority 200) flags the orders that
   reached the event by another road and never unflags one.

A refusal rolls the order back. `CheckoutPlacementService` answers it as it answers the company limits, with the step
`credit.on_account` in the violation. An order written from the back office or by a subscription is flagged and not
judged.

## Payment on account

The module `PayOnAccount` (separate repository `thelia-modules/PayOnAccount`, type `payment`, delivered inactive)
implements `OnAccountPaymentModuleInterface`. `pay()` returns `null`, `isValidPayment()` is always true: who may use it
and within which limit is decided by the core. On the confirmation page, its theme hook `order-placed.additional-payment-info`
reminds the buyer of the due date when the core already knows it, otherwise of the payment delay of the terms, and never
of an amount.

A module of another provider that wants the same treatment (flag, outstanding, due date, filtering) implements the marker
interface and writes nothing of the credit.

## Back office

The back office screens belong to the `default-twig` theme and run on the services above. All of them are under the right
`admin.customer.credit`.

| Screen | URL | What it does |
|--------|-----|--------------|
| Trade terms | `/admin/configuration/trade-terms` | List, create, edit, delete a set (code, title, delay and its start, discount, free delivery threshold, credit limit, priority, active, modules allowed or denied). A blank amount means no value. |
| Assignments | `/admin/configuration/trade-terms/{id}/assignments/...` | Assign a set to groups, customers or companies. Picking a customer or a company asks for the right to view them. |
| Credit account | `/admin/customer/{id}/account` | Terms that apply, limit, outstanding, available, ageing, orders to settle, settlements. Block, unblock, grant or revoke an overrun (until the end of the day chosen). `?recalculate=1` reads the outstanding again from the orders. A link on the customer sheet leads to it. |
| Settlements | sheet of an order, and the credit account | Enter a settlement (`POST /admin/credit/orders/{id}/settlements`), change one with a reason (`POST /admin/credit/settlements/{id}/replace`) or cancel one with a reason (`POST /admin/credit/settlements/{id}/cancel`). The history shows the previous value, who changed it, when and why. The block shows only for an order flagged `outstanding`. |
| Due payments | `/admin/credit/due-payments` | The orders still to settle by age, filtered by customer, company and bracket, with the total left. |

The screens refuse a settlement dated in the future and a day that is not a date; the amount may use a comma. The
messages of the core are worded in the language of the administrator by the theme.

Every write goes through one gate: the right and its verb (view is not enough to write), then the anti-replay token, then
the write. A refusal of the rules is shown to the administrator, a failure is logged and shown as an internal error. A
write that went through is entered in the administration log (`admin_log`) with its author, on the resource
`admin.customer.credit`.

### The due payments export

`DuePaymentsExport` (`thelia.export.due_payments`, in the Orders category) writes one row per order still to settle:
`order_ref`, `ordered_at`, `customer`, `company`, `due_date`, `days_overdue`, `currency`, `total`, `settled`, `balance`
(in the currency of the order) and `remaining_default_currency`. Launched from the due payments screen, it applies the
filters of the screen (customer, company, lateness band) through `FilterableExportInterface::filterWith()`; launched
without filters, or as a scheduled export, it exports everything that counts. The job keeps the filters it was launched
with (`export_job.filters`). The names are protected against spreadsheet formulas.

It implements `ResourceRestrictedExportInterface::requiredResource()`, here `admin.customer.credit`. The back office asks
the administrator for that resource on top of the right on the exports: the export is not listed, not opened and not
launched without it, and its launch is entered in the admin log. Another export can use the same interface for data
that the right on the exports does not cover.

## Front: Flexy

The Flexy theme reads `onAccount` on the payment modules and says as little as the core.

- `blocked` or `over_limit`: one message above the payment methods, without any figure (the buyer would deduce the limit
  from one): "Payment on account is not available for this order: choose another payment method." A buyer with no right
  to pay on account sees nothing.
- A module offered on account shows the payment delay of the terms: due on receipt, at the end of the month, or N days
  from the invoice date or end of month. A delay of 0 days is not announced as "0 days".
- A refusal at the step `credit.on_account`, or at the order placement, drops the payment module from the cart and sends
  the buyer back to the payment step, which says the reason once. The step has no screen of its own and is left out of
  the progression bar.

## Rights

The right is the resource `admin.customer.credit` (`AdminResources::CUSTOMER_CREDIT`), created by the install and by
`3.5.0.sql` and given to no existing profile. The core services do not check it: the back office does, per verb (view for
the screens, the export and the account, create, update and delete for the writes). Customers never write any of this; the
front only reads `onAccount`.

## Extension points for a module

### Make a payment module one on account

Implement `Thelia\Module\OnAccountPaymentModuleInterface` and keep `pay()` and `isValidPayment()` free of credit logic.
See `PayOnAccount`.

### Read the credit of a customer

Inject `CreditAccountService::positionOf()` (limit, outstanding, available, block, overrun) or
`OnAccountEligibility::decide()` to know whether a customer may pay an amount on account. `TradeTermsResolver::for()` gives
the terms; after changing assignments in the same request, call `forget()`. A decision that depends on the outstanding
under a lock reads `OutstandingCalculator::outstandingWithoutMemo()`.

### Record and cancel settlements

Call `SettlementService::record()` and `cancel()`, with an `Admin` as author, from a console command or an import. The
status change to paid follows by itself when the balance reaches zero.

### React to a decision

`CREDIT_ACCOUNT_BLOCK`, `CREDIT_ACCOUNT_UNBLOCK`, `CREDIT_ACCOUNT_OVERRIDE_GRANT` and `CREDIT_ACCOUNT_OVERRIDE_REVOKE`
(`CreditAccountEvent`), `CREDIT_SETTLEMENT_RECORD` and `CREDIT_SETTLEMENT_CANCEL` (`SettlementEvent`) are dispatched after
the write.

### Add a step before the payment

The step is a `CheckoutStepProviderInterface`, see [checkout-steps.md](checkout-steps.md).

## Known limits

- The lock at placement is tested with two real processes (`OnAccountPlacementConcurrencyTest`, outside the test
  transaction): it drives `CreditPlacementGuard` in the order of the placement, not the whole `OrderFacade`.
- An order created in the back office or by a subscription is counted in the outstanding but not judged against the limit.
- The `onAccount` status (`available` or `over_limit`) lets a customer find their limit by trying carts of different
  totals. No amount is exposed.
- With `credit_outstanding_includes_unshipped` at 0, several orders on account that are not shipped yet do not count
  against each other: each is judged against the outstanding of the shipped ones.
- The free delivery threshold is read when the postage is quoted: it is not computed again after a coupon is applied.
- The change to paid at a zero balance happens in the transaction of the settlement: a listener of `ORDER_UPDATE_STATUS`
  that fails rolls the settlement back.
  An e-mail that listener sent before the failure is not taken back.
- The limit and the outstanding are counted per customer, not per company: two buyers of the same company each have the
  whole limit of its terms.
- A return refunded on an order on account does not lower the outstanding by itself: record a settlement of the amount of
  the credit note on the order. The payment journal then counts that amount as collected, and so as refundable: on an order
  of 800 with a credit note of 200, it holds a capture of 800 where the customer paid 600. Give back no more than the 600.
- The early payment discount is informative: stored and shown, never applied.

## Test map

- `tests/Integration/Credit/TradeTermsSchemaTest`, `TradeTermsMigrationTest` (the tables, and a fresh install against the
  update script)
- `tests/Integration/Credit/TradeTermsResolverTest` (priority, ties, guest and visitor)
- `tests/Integration/Credit/OutstandingCalculatorTest`, `DuePaymentsReaderTest`, `tests/Unit/Domain/Credit/CreditAmountTest`
  (what counts, the decimal rate, balance, ageing, the pages)
- `tests/Integration/Credit/SettlementServiceTest`, `CreditAccountServiceTest` (settlements, block, overrun)
- `tests/Integration/Credit/OnAccountOrderTest`, `tests/Unit/Domain/Credit/PaymentDelayStartTest` (the flag and the due
  date)
- `tests/Integration/Credit/TradeTermsPaymentOfferTest`, `OnAccountEligibilityTest`, `TradeTermsShippingTest` (payment
  and delivery filtering, free delivery, eligibility)
- `tests/Integration/Credit/OnAccountPlacementTest` (the step, the judgment at placement, block, overrun)
- `tests/Integration/Domain/Checkout/CheckoutStepConfigurationTest` (the credit step among the steps)
- `tests/Integration/Domain/DataTransfer/DuePaymentsExportTest` (the export)
- `default-twig`: `tests/Http/TradeTermsBackOfficeTest`, `CustomerCreditBackOfficeTest`, `SettlementBackOfficeTest`,
  `DuePaymentsBackOfficeTest`, `DuePaymentsExportAccessTest`
- `flexy`: `tests/Component/Checkout/CheckoutOnAccountTest`, `tests/Unit/OnAccountOfferTest`
- `PayOnAccount`: `Tests/Integration/PayOnAccountModuleTest`, `OrderPlacedThemeHookTest`
