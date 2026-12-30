# Purchase price of a sale element

A combination (`product_sale_elements`) carries its unit cost in `purchase_price`.

| Aspect | Rule |
|---|---|
| Column | `DECIMAL(16,6)`, nullable. Added by `setup/update/sql/3.5.0.sql` only when missing, so the script can be replayed. No existing row is rewritten. |
| Empty | Null means not entered. It is never a cost of zero: a report must tell a combination without a cost from one that costs nothing. |
| Currency | The currency of the shop accounts. The column holds one figure per combination, not one per currency. |
| Value | The current cost only, without history. An order line freezes the cost it had when the order was placed (`order_product.unit_cost`). |
| Front | Never exposed. The property `purchasePrice` of the `ProductSaleElements` API resource is in the admin groups only. |
| Right | `admin.purchase-price` (`PurchasePriceVoter`). An administrator without it neither reads nor writes `purchasePrice` in the admin API: the property is left out of the answer, and a `PUT` or `PATCH` of a combination that sends it is refused with a 403, nothing written. |

## Reading it

`Thelia\Domain\Purchasing\Cost\ReferenceCostProvider` gives the reference cost of a combination: its purchase price, else the price of its main supplier converted to the default currency, else unknown (null, never zero). The margins, the replenishment and the stock reports read the cost there; `ReferenceCostProvider::sqlExpression()` is the same cost for a query that sorts or sums it.

## Writing it

- Admin API: `purchasePrice` on the combination, zero or more, null to clear.
- Event: `ProductSaleElementUpdateEvent::setPurchasePrice()`. An event that does not call it leaves the stored value alone, so a caller that does not know the field never wipes it; `null` clears it; a negative value throws `\InvalidArgumentException`.
- Reception of a supplier order: unless told not to (`updatePurchasePrice`, the box "Recalculate the average cost" of the back office), the cost of each combination received becomes the weighted average of its stock and of what arrives: `(stock × cost + quantity × price) / (stock + quantity)`, rounded to six decimals. 100 in stock at 3.00 and 10 received at 4.50 give 3.136364.
  - The stock is the national stock of the combination, read under the lock of the reception, before the goods come in.
  - The price is the unit price of the line, converted to the default currency at the rate of the day. Several lines of the same combination are added up first; a line without price does not move the cost.
  - The cost is the purchase price, else the reference cost (the price of the main supplier). Without any cost, or with a stock at zero or below (sold ahead, pre-orders), the price received becomes the cost.
  - Cancelling the last reception puts back the purchase price it found, unless the price changed since (a later reception, a price entered by hand).
  - The orders already placed keep the cost frozen on their lines (`order_product.unit_cost`): their margins do not move.

## Expected quantity: "On order" and "In draft"

`Thelia\Domain\Purchasing\SupplierOrder\ExpectedQuantity` says what the open supplier orders of a combination must still deliver. One rule: only an order that was sent counts as ordered.

| Figure | Label | Rule |
|---|---|---|
| `expectedQuantity` | On order | What the sent and the partially received orders still bring. Drafts are excluded. `ExpectedQuantity::ordered()` is the only definition of "ordered". |
| `expectedInDraft` | In draft | What the drafts bring, shown apart. |

- Ordered covers: a draft never covers an article in "To order", in overstock, or for the order triggered by a sale. The restock date ignores drafts and counts partially received orders.
- Exception, the proposal: the quantity proposed by the replenishment deducts the drafts as well as the ordered quantity, so an article is not proposed twice.
- Exception, the sales: an order triggered by a sale deducts what the other sales already asked of the drafts they opened (`ExpectedQuantityReader::askedOfSaleDrafts()`), never a draft the merchant made by hand. The sales of a supplier gather in one draft, each line keeping the customer orders that asked for it. A paid order cancelled or edited down is counted by the same rule on every draft of the sales that holds one of its articles, what the merchant added by hand to a line (`supplier_order_line.merchant_quantity`) staying his.
- `expectedQuantity` is exposed by `/api/admin/replenishment_lines` and the overstock export; `expectedInDraft` comes next to it.

## Exports

`ProductPricesExport` and `ProductTaxedPricesExport` carry a `purchase_price` column, empty when not entered. The exports stay under the `admin.export` right; the column is left out of the file of an administrator without `admin.purchase-price`, and of a report sent by e-mail (the exports implement `PurchasePriceScopedExportInterface`, told by the `$purchasePrices` argument of `ExportHandler::export()`; an export nobody told leaves the column out). From the console, the column is there. The prices import (`ProductPricesImport`) does not write that column: a file that fills it is imported without it, and the report says so once.
