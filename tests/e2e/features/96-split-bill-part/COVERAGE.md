# 96-split-bill-part

| Steps | Roles |
|---|---|
| `01-part-gateway` (REQ-009 AC-09, AC-12, AC-22, BR-1, BR-2): a split part is paid by QRIS, its own `BP{id}` charge with the QR on the bill page; a signed Midtrans webhook books it, the page polls to paid and **Cetak struk** shows the part receipt. While a charge waits, **Batalkan split** is disabled with the reason; a failed charge frees the part, and its late payment after cash shows **Bayar ganda — refund manual**; the waiting panel reads in English. The money core (claim, book-vs-flag, stale, recap, lock order) is PHPUnit `PaymentWebhookBillPartTest`, `BillPaymentDecideTest` and `TableBillGatewayPartTest` | cashier |
| `02-part-transfer` (REQ-009 AC-09, BR-3, BR-4, BR-5): a part is paid by bank transfer (waiting, part held), confirmed with step-up so it books with its receipt, or cancelled so it is payable again | cashier |
