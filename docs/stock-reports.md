# Stock reports

The back office answers three questions about the stock on one screen, **Reports > Stock**: what it is worth, how fast it sells and what does not sell. The figures are read straight from the tables, one row per combination (`product_sale_elements`), 25 rows per page. Virtual products are left out.

| Tab | Route | Period | Export (reports category) |
|---|---|---|---|
| Valuation | `/admin/reports/stock/valuation` | none, the stock now | `thelia.export.stock_valuation` |
| Rotation | `/admin/reports/stock/rotation` | the period picker, as the other reports | `thelia.export.stock_rotation` |
| Dormant stock | `/admin/reports/stock/dormant` | the last N days (`days`) | `thelia.export.dormant_stock` |

The exports are schedulable like the others and sit under the existing `admin.export` right. The Export button of the screen sends the figures of the tab on display. The cost and the value at cost need `admin.purchase-price` on top: without it, the screen values the stock at the selling price only, and the exports leave out their `cost` and `value` columns, and the valuation file is then sorted by the value at the selling price, so that its order does not tell the costs (so does a report sent by e-mail).

## Valuation

Lists the combinations in stock (quantity above zero), with the total value on top. The value of a combination is its quantity times its unit value. Two methods, switched on the screen (`method=selling` in the URL, the first one is the default):

- **Cost, else selling price**: the unit value is the reference cost of the combination when it is known, the one of the margins (its purchase price, else the price of its main supplier converted to the default currency, see [purchase-price.md](purchase-price.md)), the selling price excl. tax otherwise. Each row says which one it used.
- **Selling price excl. tax**: the cost is ignored.

The selling price is the one in the default currency of the shop, the promotion price when the combination is on promotion and a promotion price is entered. A combination with neither a cost nor a price has no value: its row shows none, it is not counted as 0, and the total is the sum of the values shown.

The first method mixes costs and selling prices as soon as one combination has no cost, so the screen says the total is a mixed figure and not an accounting value.

The valuation export keeps both values in two columns, at the cost else the selling price and at the selling price, whichever method the screen shows.

A combination on promotion is valued at its promotion price excl. tax when one is entered, on the screen as in the exports.

The valuation uses the **current** cost: the history of purchase prices is not kept, so a past stock is not revalued at the cost it had then. The screen says it.

## Sales counted

The rotation and the dormant stock read the order lines by the reference of the combination they kept (`order_product.product_sale_elements_ref`, indexed by `idx_order_product_sale_elements_ref`). An order counts when it was **created** in the period and its status is *paid*, *processing* or *sent*. Not paid, cancelled, refunded or failed orders do not count. The screen says it.

## Rotation

`rotation = sold / average stock`, over the period. The average stock is an **estimate**: the stock now plus half of what sold in the period. The orders do not keep the stock level at the time, so the real average cannot be rebuilt; the screen and the column title say "estimate".

A combination without a sale in the period turns over zero times and is listed, unless its stock is empty too. When the estimate is zero, the rotation is empty. The default order is ascending, the slowest first; the column header reverses it. An empty rotation sorts before every number, so those combinations come first in ascending order and last when reversed.

## Dormant stock

The combinations with no sale (as counted above) in the last N days, the biggest stock first. N is the `days` parameter of the screen, from 1 to 3650, 180 by default; any other value falls back to 180. A combination with an empty stock is listed too. The same method switch as the valuation prices the stock left. The export takes no period: it reads the same `days` filter, and without it (a scheduled report, a job, the console) the last 180 days. It gives the quantity, the cost, the selling price excl. tax, the value (cost else selling price) and the value at the selling price.
