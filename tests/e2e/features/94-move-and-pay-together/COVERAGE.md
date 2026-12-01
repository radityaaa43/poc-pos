# 94-move-and-pay-together

| Steps | Roles |
|---|---|
| `01-move-table` (REQ-009 AC-13, AC-15, AC-21): a cashier moves an accepted order from one table to another, the guest status page shows the new table, and the audit log holds the who/from/to; a user without `dine-orders-move` gets no move button | cashier, dine-orders |
| `02-move-english` (AC-22): the move button, the modal and its success message read in English | cashier |
