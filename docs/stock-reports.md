# Stock reports

The back office answers three questions about the stock on one screen, **Reports > Stock**: what it is worth, how fast it sells and what does not sell. The figures are read straight from the tables, one row per combination (`product_sale_elements`), 25 rows per page. Virtual products are left out.

| Tab | Route | Period | Export (reports category) |
|---|---|---|---|
| Valuation | `/admin/reports/stock/valuation` | none, the stock now | `thelia.export.stock_valuation` |
| Rotation | `/admin/reports/stock/rotation` | the period picker, as the other reports | `thelia.export.stock_rotation` |
| Dormant stock | `/admin/reports/stock/dormant` | the last N days (`days`) | `thelia.export.dormant_stock` |

The exports are schedulable like the others and sit under the existing `admin.export` right. The Export button of the screen sends the figures of the tab on display. The cost and the value at cost need `admin.purchase-price` on top: without it, the screen values the stock at the selling price only, and the exports leave out their `cost` and `value` columns, and the valuation file is then sorted by the value at the selling price, so that its order does not tell the costs (so does a report sent by e-mail).

## Valuation

Lists the combinations in stock (quantity above zero), with the totals on top. Two methods, switched on the screen (`method=selling` in the URL, the first one is the default):

- **Cost**: each row shows the value at cost and the value at the selling price excl. tax, each with its total over the whole stock, not only the page on display. The value at cost is the quantity times the reference cost of the combination, the one of the margins (its purchase price, else the price of its main supplier converted to the default currency, see [purchase-price.md](purchase-price.md)). Without a known cost, the unit cost and the value at cost are empty, not 0, and the total at cost leaves the row out. A cost of zero is a known cost. The rows without cost come after the rows with one.
- **Selling price excl. tax**: the cost is ignored, and there is one total.

The selling price is the one in the default currency of the shop, the promotion price when the combination is on promotion and a promotion price is entered. A combination without a price has no value at the selling price.

In both methods, each value is rounded to 2 decimals on its row, and a total is the sum of the rounded values, so the screen and the export add up to the same figures.

In cost mode, the number of combinations without cost, counted over the whole stock, shows above the total. It leads to the list of those combinations only (`without_cost=1` in the URL, kept from page to page), from which you can return to the full list. The totals and the number stay those of the whole stock while the filter is on.

The cost mode, its number and its filter need `admin.purchase-price`. Without it, the screen is at the selling price and `without_cost` is ignored.

The valuation export has the value at cost (column `Value at cost`, empty without a cost) and the value at the selling price, whichever method the screen shows. It has no summary row: the sum of each value column equals its total on the screen. It is sorted by the value at cost, the biggest first, the rows without cost at the end.

A combination on promotion is valued at its promotion price excl. tax when one is entered, on the screen as in the exports.

The valuation uses the **current** cost: the history of purchase prices is not kept, so a past stock is not revalued at the cost it had then. The screen says it.

## Sales counted

The rotation and the dormant stock read the order lines by the combination they name (`order_product.product_sale_elements_id`). A line that names none (a wrapping, an order of the oldest versions) or one that no longer exists (combinations generated again) counts for the combination holding its reference (`order_product.product_sale_elements_ref`, indexed by `idx_order_product_sale_elements_ref`). Two combinations sharing a reference do not share the sales of the lines that name them. An order counts when it was **created** in the period and its status is *paid*, *processing* or *sent*. Not paid, cancelled, refunded or failed orders do not count. The screen says it.

## Rotation

`rotation = sold / average stock`, over the period. The average stock is an **estimate**: the stock now plus half of what sold in the period. The orders do not keep the stock level at the time, so the real average cannot be rebuilt; the screen and the column title say "estimate".

A combination without a sale in the period turns over zero times and is listed, unless its stock is empty too. When the estimate is zero, the rotation is empty. The default order is ascending, the slowest first; the column header reverses it. An empty rotation sorts before every number, so those combinations come first in ascending order and last when reversed.

## Dormant stock

The combinations with no sale (as counted above) in the last N days, the biggest stock first. N is the `days` parameter of the screen, from 1 to 3650, 180 by default; any other value falls back to 180. A combination with an empty stock is listed too. A method switch prices the stock left: **Cost, else selling price** (the default) or **Selling price excl. tax**. Unlike the valuation, the first one falls back on the selling price for a combination without cost, and each row says which one it used. The export takes no period: it reads the same `days` filter, and without it (a scheduled report, a job, the console) the last 180 days. It gives the quantity, the cost, the selling price excl. tax, the value (cost else selling price) and the value at the selling price.
