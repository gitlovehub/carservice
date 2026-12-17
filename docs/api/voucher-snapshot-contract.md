# Voucher snapshot API contract

Quotation and invoice responses expose `voucher_code` and `voucher_snapshot` from the saved document snapshot. They do not resolve a voucher name from the current voucher record.

Newly sent voucher quotations store this snapshot:

```json
{
  "code": "SPRING-10",
  "name": "Giảm giá mùa xuân",
  "discount_type": "PERCENT",
  "discount_value": "10.00",
  "max_discount_amount": "100000.00",
  "min_order_amount": "500000.00"
}
```

The customer billing endpoint (`GET /api/me/repair-orders?include=billing`) returns the saved quotation snapshot under `quotations[].voucher_snapshot` and copies it to `invoice.voucher_snapshot` when an invoice is issued. Snapshot values remain unchanged if the live voucher is renamed or deactivated.

`name` is optional because records created before this contract update have snapshots without it. Clients must display `voucher_snapshot.code` when `name` is absent. A null snapshot means no voucher snapshot is recorded.

The snapshot's `name` is display-only. Discount calculations use only `discount_type`, `discount_value`, `max_discount_amount`, and (for the approved-subtotal minimum) `min_order_amount`.
