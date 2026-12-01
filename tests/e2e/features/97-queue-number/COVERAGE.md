# 97-queue-number

| Steps | Roles |
|---|---|
| `01-settings` (REQ-012 AC-01, AC-31): an outlet that never saved is off with the defaults; the owner sets the format, reset, timeout and chime, the preview follows, the values stay and the change is audited with old and new; a prefix with a digit is refused and nothing is saved | super-admin |
| `02-no-permission` (AC-02): a role with `outlets-access` but not `outlets-update` sees no edit button and the server answers 403 | a role created by the step |
| `03-sequence` (AC-04, AC-06): dine-in and takeaway kitchen sales get A001 to A003 on the sale page and in the history; searching A002 finds that one sale | cashier |
| `04-who-gets-a-number` (AC-05): no number for a delivery sale, a sale with nothing for the kitchen, or any sale while the queue is off | cashier |
| `05-skip-held-number` (AC-07): an open order holds A002, so the next sale gets A003 | cashier |
| `06-add-on` (AC-09): Tambah pesanan keeps the order's A005 and the counter does not move | cashier |
| `07-idempotent` (AC-08): a double-clicked checkout makes one sale; its number stays after reopening and reloading | cashier |
| `08-offline` (AC-11): a sale made offline syncs without a number; the online sale before it keeps A001. Offline, the kitchen notice adds that a dine-in order has no queue number; a delivery order gets only the kitchen sentence | cashier |
| `09-receipt` (AC-04): the number is on the 80mm and 58mm receipt previews, hidden when the A4 invoice view is printed and absent from the public invoice page. The text of the PDF invoice and PDF receipts is PHPUnit only | cashier, guest |
| `10-kitchen` (AC-12): the number leads the kitchen card, large above the invoice, and starts the printed ticket; an unnumbered sale's card and ticket look as before | cashier |
