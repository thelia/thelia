# Purchase price of a sale element

A combination (`product_sale_elements`) carries its unit cost in `purchase_price`.

| Aspect | Rule |
|---|---|
| Column | `DECIMAL(16,6)`, nullable. Added by `setup/update/sql/3.5.0.sql` only when missing, so the script can be replayed. No existing row is rewritten. |
| Empty | Null means not entered. It is never a cost of zero: a report must tell a combination without a cost from one that costs nothing. |
| Currency | The currency of the shop accounts. The column holds one figure per combination, not one per currency. |
| Value | The current cost only. There is no history, and no cost frozen on the order line. |
| Front | Never exposed. The property `purchasePrice` of the `ProductSaleElements` API resource is in the admin groups only. |

## Writing it

- Admin API: `purchasePrice` on the combination, zero or more, null to clear.
- Event: `ProductSaleElementUpdateEvent::setPurchasePrice()`. An event that does not call it leaves the stored value alone, so a caller that does not know the field never wipes it; `null` clears it; a negative value throws `\InvalidArgumentException`.

## Exports

`ProductPricesExport` and `ProductTaxedPricesExport` carry a `purchase_price` column, empty when not entered. It is under the existing `admin.export` right: whoever may export the prices may export the costs.
