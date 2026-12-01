# 94-move-and-pay-together

| Steps | Roles |
|---|---|
| `01-pay-together` (AC-14): a table's bill page picks a second table, groups both bills, pays them in one cash payment, and both bills read paid afterwards (a second attempt has nothing to pay) | cashier |
| `02-pay-english` (AC-22): the pay-together picker, the per-table list and the cash form read in English | cashier |
| `03-pay-together-transfer` (#663 TC-1..TC-3): two tables paid together by bank transfer wait; confirming (after the password check) pays both; while waiting a cash payment from a second window is refused; cancelling reopens both | cashier with `transactions-confirm-payment` |
| `01-move-table` (REQ-009 AC-13, AC-15, AC-21): a cashier moves an accepted order from one table to another, the guest status page shows the new table, and the audit log holds the who/from/to; a user without `dine-orders-move` gets no move button | cashier, dine-orders |
| `02-move-english` (AC-22): the move button, the modal and its success message read in English | cashier |
