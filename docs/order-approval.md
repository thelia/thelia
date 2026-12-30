# Order approval

A buyer of a company whose order goes over a rule of the company does not pay at once: the cart is frozen in an
approval request, an approver of the company accepts or rejects it, and the buyer pays only once it is accepted, at the
prices that were frozen. An order is only ever born from an accepted request: a request is not an order status, it does
not count in the statistics, and it takes no order number.

It is written for developers who work on the feature, build a theme screen or a module on top of it. The behavior itself
is specified by the test suites named at the end.

## The model

```mermaid
erDiagram
    company ||--o{ order_approval_request : "company_id"
    customer ||--o{ order_approval_request : "customer_id, the buyer who asked"
    order_approval_request ||--o{ order_approval_request_item : "frozen lines"
    order_approval_request ||--o{ order_approval_request_event : "history"
    order_approval_request ||--o{ order_approval_request_coupon : "frozen coupons"
    quote |o--o{ order_approval_request : "quote_id, the quote the cart carried"
    coupon |o--o{ order_approval_request_coupon : "coupon_id, NULL once deleted"
    order_approval_request |o--o| order : "order_id, one at most"
    order_approval_request ||--o{ cart : "cart.order_approval_request_id, the rebuilt cart"

    order_approval_request {
        string status "pending, accepted, rejected, expired, cancelled"
        text trigger_reasons "JSON: code, message, details of each rule"
        text buyer_comment
        int currency_id "the order is placed in it"
        decimal total_amount "taxes, postage and wrapping included, discount removed"
        decimal total_amount_default_currency
        text delivery_address "JSON copy of the cart address"
        text invoice_address "JSON copy of the cart address"
        text gift_wrapping "JSON copy of the wrapping line: price, tax rule, taxes"
        int quote_id "NULL for an ordinary cart"
        int quote_revision "the accepted revision"
        int sale_unit_id "the sale unit of the cart, NULL for the national shop"
        bool vat_exempted "whether the taxes and the discount were frozen without VAT"
        datetime expires_at
        datetime reminded_at
        datetime decided_at
        int decided_by_customer_id "an approver of the company"
        int decided_by_admin_id "an administrator in place of an approver"
        text decision_reason
    }
    order_approval_request_item {
        int product_sale_elements_id "NULL once deleted"
        string title
        double quantity
        decimal price "without taxes, as the cart line held it"
        decimal promo_price
        decimal taxed_price "what the buyer is charged for one unit"
        text taxes "JSON: the tax lines of one unit"
        int quote_item_id "the line of the quote, NULL for an ordinary line"
        bool is_offered "a line a promotion offers"
        int offered_by_coupon_id "the promotion that offers it"
    }
    order_approval_request_coupon {
        int coupon_id "NULL once the coupon is deleted"
        string code
        decimal amount "what the coupon took off the frozen cart"
    }
    order_approval_request_event {
        string action "created, commented, accepted, rejected, expired, cancelled, extended, reminded, resumed, ordered"
        string actor_type "customer, admin, system"
        string actor_name "as it was then"
        text comment
    }
```

Two columns complete the rules: `company.approval_threshold` (an amount in the default currency, NULL for none)
and `company_customer.approval_always` (0 or 1).

The status is a constrained column, not a workflow engine: only a pending request changes, once. `OrderApprovalStatus`
holds the five values, and every change is a conditional update that only moves a request still in the state it was read
in.

## The rules

`OrderApprovalRuleEvaluator` asks every rule once per attempt to pay, never when the cart is shown. The four rules of the
core:

| Rule | Code of the trigger | When |
|------|---------------------|------|
| `OrderLimitRule` | `company-order-limit-exceeded` | the order goes over the limit of one order of the buyer |
| `PeriodLimitRule` | `company-period-limit-exceeded` | the order and the orders of the period go over the limit of the period |
| `CompanyThresholdRule` | `company.approval_threshold` | the order goes over the threshold of the company |
| `AlwaysApproveRule` | `company.approval_always` | every order of the buyer |

Amounts are judged in the default currency, taxes, postage and gift wrapping included. Every rule that triggers is kept
on the request, with its message and its figures: `OrderApprovalReasons` tells the rules of the core again in the language
of the reader, and the rule of a module as it was written.

The spending limits are no longer refusals in the tunnel: the step `company.spending_limit` only refuses what no approver
can lift (a suspended company, a company without a billing address, a role without `order.place`). The placement still
refuses an order over a limit that no approver accepted: going over one there means the checkout did not ask.

A module adds a rule by implementing `Thelia\Domain\OrderApproval\Rule\OrderApprovalRuleInterface`: autoconfiguration
tags it `thelia.order_approval.rule` and `RegisterOrderApprovalRulePass` hands it to the evaluator. `#[AsTaggedItem(priority: …)]`
asks it earlier.

## The checkout

```mermaid
sequenceDiagram
    participant T as Theme or API
    participant P as CheckoutPaymentService
    participant G as OrderApprovalGate
    participant S as OrderApprovalSubmitter
    T->>P: pay / place
    P->>G: releaseAChangedCart (before the prices are settled)
    P->>P: settle the prices of the lines
    P->>G: stopIfApprovalIsRequired
    G->>S: submit (a rule triggered)
    S-->>T: OrderApprovalRequestedException, cart frozen and emptied
```

The gate sits in `CheckoutPaymentService::payAndReturnOutcome()`, which every placement from the front office goes
through: `CheckoutFacade::pay()`, `CheckoutPlacementService::place()` (front API) and the express payment buttons. A
customer without a company costs nothing: the evaluator answers on the membership the checkout already read.

When a rule triggers, `OrderApprovalRequestedException` (a `CheckoutException`, code `order-approval-requested`, detail
`approvalRequestId`) tells the caller that nothing was placed. A theme sends the buyer to the page that explains the wait;
a theme that does not know about approvals shows the message. The front API and the express confirmation route answer
`202 Accepted` with `approvalRequestId`, `status`, `expiresAt` and `message`; the express module is told nothing was placed.

The freeze copies the lines (the ones a promotion offers included, as the frozen discount pays for them), their taxes as the order would compute them, the total, the
currency, the addresses, the carrier, the payment module, the delivery choices and the coupons kept for the cart, then
empties the cart and gives back the stock it held, in one transaction. The stock is not held while the request waits.

Once a rule triggers, and before the cart is frozen, the gate prices the promotions of the cart one last time, as
`ORDER_PAY` does before an order is written, and asks the rules again on the new amount: a coupon used up, expired or
disabled since the cart was priced gives no discount to the request.

When the cart already carries an unpaid order (a payment that failed, a buyer who chose another way to pay), that order is
the one the new one replaces: it is not counted in the limit of the period next to the cart, and it is cancelled when the
cart is frozen in a request.

The cart of a quote gives its quote to the request (`quote_id`, `quote_revision`, `quote_item_id` on the lines) and the
rebuilt cart takes it back, so the order placed is the order of the quote: one at most, whatever the number of requests. No
promo code is frozen with it. The emptied cart no longer names the quote, and the ordinary cart set aside while the quote
was being paid comes back into the session.

A buyer who pays the same quote again while their request for this revision waits, or is accepted and still matches the
cart, is answered with that request and nothing new is frozen. An accepted request that the cart no longer matches
(another address, another VAT regime) gives a new one. Two colleagues who pay the same quote open one request each.
Once the quote is ordered, the other open requests are closed without an e-mail.

An accepted quote does not expire: the validity date only closes a quote still waiting for the answer of the buyer. The
request of a quote can be decided, and the quote ordered, after that date.

## Coupons

A coupon is not played again when the cart is rebuilt: the discount the approver saw is frozen with the request, and the
coupons it comes from are kept in `order_approval_request_coupon` with their amounts. The coupons in the session of the
buyer are let go once the cart is frozen, as after an order, and a coupon typed in later is refused on the rebuilt cart
(`OrderApprovalCouponRefusedException`) while it holds what was approved: it would send the order back to the approver.

A request pending and not past its delay, or accepted and not ordered yet, holds a usage of each limited coupon it froze,
as an unpaid order does (`Coupon::getUsagesLeftForANewOrder()`): a single-use coupon serves one request, and another cart
cannot spend it meanwhile. A request rejected, expired or closed gives the usage back. The order placed from the request
writes the frozen coupons on `order_coupon` at their frozen amounts; their usage is counted when the order is paid, like
the coupons of any other order. An accepted request never ordered keeps its usage until the shop closes it.

## Decisions

`OrderApprovalDecider` makes every change of state under the lock `thelia.order_approval.<id>` (`symfony/lock`) and a
conditional update: two decisions at once give one decision and one refusal.

- `accept()` refuses a line that can no longer be ordered (`OrderApprovalLinesUnavailableException` lists the lines: deleted,
  hidden, or short of stock when the shop checks its stock). What the shop can supply is read as for a cart, on the sale
  unit the cart was frozen on: a bundle by its components, a sale element with its out-of-stock policy.
- `reject()` needs a reason, stored without markup and shown to the buyer.
- A pending request past `expires_at` is expired the moment a decision meets it (`OrderApprovalExpiredException`), whether
  or not the command ran.
- `cancel()` closes a pending request, or an accepted one not ordered yet; the cart rebuilt from it loses its
  frozen prices, and the discount, the offered lines and the free delivery that were frozen with them, unless it is the
  cart of a quote. The promotions that still apply give theirs back when the cart is priced.
- `extend()` gives a pending request a new expiry and reminds the approvers again.

Who decides is checked by `OrderApprovalAccess`: a buyer of the same company whose role grants `order.approve`, never the
buyer who asked unless the setting `order_approval_self_approval` is 1. A request of another company is answered as one
that does not exist. An administrator decides through `OrderApprovalAdministration`, under the rights of the orders
(`admin.order`, VIEW to read, UPDATE to act): the history records them as an administrator, and the journal of the
administration gets a line.

A buyer who leaves the company (detached, or anonymized) has their pending requests and their accepted ones not ordered
closed, without an e-mail.

## Paying an accepted request

```mermaid
sequenceDiagram
    participant B as Buyer
    participant F as Theme route checkout.approval.resume
    participant R as OrderApprovalResumer
    participant O as OrderFacade
    B->>F: signed link from the e-mail
    F->>R: resume(full URL, signed-in customer)
    R-->>F: rebuilt cart (cart.order_approval_request_id set)
    F->>B: payment step of the tunnel
    B->>O: pay
    O->>O: frozen currency and taxes, claim of the request in the order transaction
```

The link is signed and dated (`UriSigner`, 72 hours): it names the request in its `request` query parameter and nothing
else. Any fault — altered, expired, another buyer's request, a request not accepted or already ordered — gives the same
`OrderApprovalResumeRefusedException`. The resume is rate limited per client (`order_approval_resume_per_client`).

When stock is reserved, the resume releases what the other carts of the buyer hold of the approved sale elements, since
that hold would refuse them the payment. Those carts keep their lines. A new sign-in does not hand the approved cart
back: the link of the e-mail gives it again.

The cart is rebuilt once: followed again, the link hands back the same cart while it still holds what was approved. Its
lines keep the frozen prices (`CartLinePricer` leaves a cart naming a request alone) and the rules are not asked again.
The order is written in the currency of the request with the frozen taxes of each line, the frozen postage (whatever the
carrier quotes for the rebuilt cart), the frozen gift wrapping line and the frozen discount, and claims the request inside
its own transaction (`order_id` set only while empty): a second order of the same request is rolled back, whatever the
server.

The rebuilt cart stays approved while it holds the frozen lines at the frozen prices, in the frozen currency, shipped by
the frozen carrier to the frozen delivery address (compared field by field: another address of the book or an address
edited since both count as a change), and while the buyer is under the VAT regime of the request: an exemption obtained or
lost since changes the taxes and the discount the approver saw, so the approval is asked again.

The cart is rebuilt on the sale unit it was frozen on, and the link opens the domain of that unit when it has one. A unit
without a domain is only known by the session of the buyer: the page that resumes the cart puts it back there
(`Session::setSaleUnitId()`), without which the cart would become a national one. A unit turned off since leaves the
request to the national shop, whose stock the acceptance then reads.

A payment that fails does not cost the approval. The request names the order placed from it (`order_id`), and the cart
stays approved while that order is its own: paid again, the order is presented again or replaced by another that claims
the request. An order that is cancelled lets its request go (`FreeTheRequestOfACancelledOrder`), whatever its status
before: the link and the cart serve again, unless the buyer left the company, in which case the request is closed. An
order brought back to life takes its request again when no other order did.

A cart the buyer changed since loses its request and is priced and judged like any other: the approval is asked again
when a rule still triggers, and the accepted request stays unordered.

Two limits. A request closed while the buyer is on the payment page, on a cart that triggers no rule any more, gives an
order without the frozen discount and without a message, as for a promotion that expired meanwhile. An approved cart of a
sale unit without a domain, opened in another session without the link of the e-mail, goes back to the national shop.

## For a theme

| Need | Call |
|------|------|
| List the requests of a buyer (their company's when they approve or see the company's orders) | `OrderApprovalReader::listFor(Customer, OrderApprovalListFilter)` |
| List for the back office, by company, status, buyer | `OrderApprovalReader::list(OrderApprovalListFilter)`, `pendingCount(?companyId)` |
| One request, lines with price gap and availability, history | `OrderApprovalReader::viewFor(id, Customer)` / `view(id)` |
| Show a decision button | `OrderApprovalAccess::mayDecide(Customer, OrderApprovalRequest)` |
| Decide as an approver | `OrderApprovalDecider::accept()` / `reject()` with `OrderApprovalActor::customer()` |
| Comment as the buyer | `OrderApprovalCommenter::comment(id, Customer, text)` |
| Rebuild the cart | `OrderApprovalResumer::resume(signedUrl, Customer)` |

Routes the core links to from its e-mails: `checkout.approval.resume` (no path parameter) and `account.approval.show`
(parameter `approvalRequestId`). Without them, the links fall back to `/checkout/approval/resume` and
`/account/approvals/{id}` under `url_site`.

## E-mails

| Message | To | Variables |
|---------|----|-----------|
| `order_approval_requested` | each approver | `approval_request_id`, `company_name`, `requester_name`, `requester_email`, `approver_name`, `total`, `currency_code`, `postage`, `discount`, `gift_wrapping`, `gift_wrapping_title` (each null when its amount is zero), `triggers`, `trigger_codes`, `buyer_comment`, `created_at`, `expires_at`, `lines` (`title`, `product_ref`, `quantity`, `unit_price`, `total`), `approval_url` |
| `order_approval_decided` | the buyer | the same common ones, `status` (`accepted`, `rejected`, `expired`, `cancelled`), `reason`, `decided_by_shop`, `decided_by_name`, `resume_url` and `resume_link_lifetime_hours` (accepted only), `approval_url` |
| `order_approval_reminder` | each approver | as `order_approval_requested` |

Amounts, dates and the reasons of the core rules (`triggers`) are written in the language of the recipient. No e-mail carries a link that decides by a click.

## Settings and command

| Setting | Default | |
|---------|---------|---|
| `order_approval_expiry_days` | 7 | days a pending request waits |
| `order_approval_reminder_hours` | 24 | hours before the expiry at which the approvers are reminded, 0 for none |
| `order_approval_self_approval` | 0 | 1 lets a buyer who approves orders approve their own |

`php Thelia order-approval:process [--batch-size=100]` writes the expiry of the requests past their delay and sends the
reminders, by bounded batches. Running it again changes nothing. The scheduler of the shop runs it every hour
(`THELIA_SCHEDULE_ORDER_APPROVAL`, `10 * * * *`, empty to leave it to a crontab), next to `quote:expire`, which expires
the quotes past their validity once a day (`THELIA_SCHEDULE_QUOTE_EXPIRY`, `50 3 * * *`). A shop that consumes no schedule
adds both commands to its crontab.

## Events

`TheliaEvents::ORDER_APPROVAL_CREATE`, `ORDER_APPROVAL_DECIDE` (accepted, rejected) and `ORDER_APPROVAL_CLOSE` (expired,
cancelled) carry an `OrderApprovalRequestEvent` (request, action, actor), sent once the transaction is committed.

## Personal data

The export of a buyer lists their requests. The anonymization, and the deletion of the account, empty the copies of the addresses and the comment of the
buyer, and the name of the buyer in the history of every request; the amounts and lines stay, for the company.

## Tests

- `tests/Unit/Domain/OrderApproval/`: the four rules alone and together, the signed link, amounts and text.
- `tests/Integration/OrderApproval/`: the walk of the US, concurrent decisions, double resume, links refused alike,
  departure from the company, frozen amounts across a change of currency and taxes, a rebuilt cart sent to another
  address or carrier, a limited coupon frozen once (`OrderApprovalCouponTest`), two companies, expiry, command,
  back office, comment, anonymization, and a customer without a company placed without any statement of the approval.
- `tests/Integration/Company/OrderSpendingLimitStepTest.php`, `OrderSpendingCheckoutTest.php`: the limits as triggers.
