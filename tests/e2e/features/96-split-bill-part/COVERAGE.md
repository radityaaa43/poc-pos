# 96-split-bill-part

| Steps | Roles |
|---|---|
| `01-part-gateway` (REQ-009 AC-09, AC-22): a split part is paid by QRIS — its own `BP{id}` charge, the QR on the bill page; a signed Midtrans webhook books it, the page polls to paid and offers **Cetak struk**, which shows the part receipt. The money/webhook core (claim, book-vs-flag, stale, recap, cancel guard) is PHPUnit `TableBillGatewayPartTest` | cashier |
| `02-part-transfer` (REQ-009 AC-09, BR-3, BR-4): a part is paid by bank transfer (pending, waiting), confirmed with step-up, and books — **Cetak struk** appears | cashier |
