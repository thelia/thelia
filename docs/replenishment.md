# Replenishment

The replenishment ("To order") lists what to order again, from whom and how much. It is computed by `Thelia\Domain\Purchasing\Replenishment\ReplenishmentCalculator` and served to the administrators by `/api/admin/replenishment_lines`.

## When an article is proposed

- its stock plus what is on order is at or under its low stock threshold, or
- its stock plus what is on order does not cover the sales forecast over the lead time plus the safety days.

Draft supplier orders do not count here, as nothing is ordered yet: an article the drafts cover stays listed with a quantity of zero.

## Quantity proposed

The forecast sales over the lead time, the safety days and the coverage days, less the stock and what is expected, drafts included; at least what brings the article back above its threshold. It is then raised to the minimum of the supplier and rounded up to its pack. The forecast, simple or seasonal, is made over that whole duration.

## Safety days

A margin of sales kept against a late delivery or a sales peak, from 0 to 3650 days.

- The value of the supplier the article is proposed from, when set, else the setting of the shop (`replenishment_safety_days`, 0 by default). An article with no supplier takes the setting of the shop.
- With 0 the list and the quantities are those computed without any margin.
- A seasonal forecast depends on its horizon, so an article with safety days is forecast with and without them: the margin never removes an article nor lowers its quantity.
- They change neither the expected arrival date, nor the orders placed at each sale, nor the overstock report.

## Limit with the overstock report

The overstock report ignores the safety days. With a large margin, an article may be proposed and then judged overstocked once delivered, when the margin plus the coverage days exceed the duration that report allows (`overstock_coverage_days`, 180 days by default).
