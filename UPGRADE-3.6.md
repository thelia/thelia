# Upgrade from 3.5 to 3.6

## For the merchant

- **Suppliers in the automatic sending mode.** They receive one supplier order a day, at their sending hour (17:00 by default), where each paid order sent its own at once. Check the hour on the sheet of each supplier, and that the scheduled task below runs: without it, nothing leaves.

### Scheduled tasks

A shop that runs a worker (`messenger:consume scheduler_thelia`) has nothing to do. A shop on a crontab adds this line, and never uses both ways at once.

```
*/5 * * * * php /path/to/shop/Thelia supplier-order:send-due
```

## Deprecations

### `orderId` of the supplier orders

The field and the filter `orderId` of `/api/admin/supplier_orders`, and the column `supplier_order.order_id` with its Propel methods (`getOrderId()`, `setOrderId()`, `filterByOrderId()`), are deprecated since 3.6 and will be removed in 4.0. A supplier order opened by a sale is now completed by the next ones: `orderId` gives the customer order that opened it, not the others.

Read the customer orders on the lines instead:

- API: `customerOrders` (`orderId`, `orderRef`, `quantity`) on each line of `/api/admin/supplier_orders/{id}`.
- PHP: `SaleTriggeredSupplierOrders::supplierOrdersAskedBy($orderId)` for the supplier orders a customer order asked something of, `SupplierOrderLineOrderQuery` for the detail.
