# 24-pos-receipt-history

| Steps | Roles |
|---|---|
| `01-receipt-and-share`: invoice, 80 mm and 58 mm strips, shipping label and their PDFs, Share copies a public link a guest opens, WhatsApp link from the history; `02-history-list`: row columns, print link, invoice and date filters with empty message, cashier sees own sales and super admin all; the date reads as a date, not a raw UTC timestamp (#134). Manual: thermal printer, cash drawer and camera barcode scanner | cashier, super-admin |
| `03-pay-denied-discount-difference` (`@BR-1`..`@BR-3`, `@TC-1`, `@TC-2`): a denied cash discount keeps the cash in its shift and collects the difference; a denied non-cash discount keeps the money in the non-cash recap | cashier, manager |
