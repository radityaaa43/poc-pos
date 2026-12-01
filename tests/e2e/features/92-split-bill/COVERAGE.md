# 92-split-bill

| Steps | Roles |
|---|---|
| `01-equal-split-and-cancel` (REQ-009 AC-06, AC-08, AC-09, AC-10, AC-11): a table with a QR bill and a POS add-on lists both and their total; **Bagi rata** 3 previews 6.666 / 6.666 / 6.668 (remainder on the last); part 1 is paid in cash and gets its own "Bagian 1 dari 3" receipt; cancelling keeps the paid part and leaves the rest owed; paying the rest in full makes the shift recap count each rupiah once (20.000 cash, expected 120.000, 2 transactions). The DB rows behind the refusal and the cancel are read back with `dine.split-state` | cashier |
| `02-split-refused-while-guest-pays` (AC-12): a bill with a pending guest online payment refuses the split with the message and writes nothing (0 splits, 0 parts) | cashier |
| `03-english` (AC-22): the table bill page, its preview and the split's labels read in English | cashier |
| `04-served-table-bill-from-pos` (AC-06): a pay-later table is accepted, made and served unpaid, so it leaves the Orders queue; the POS **Belum Lunas** panel still lists its bill and its **Tagihan meja** link opens the table's bill, which names the invoice | cashier |
| `05-part-gateway` (AC-09, AC-22): a part is paid by QRIS — its own `BP{id}` charge, the QR on the bill page; the signed Midtrans webhook books it, the page polls to paid and offers Cetak struk, which shows the part receipt. The money/webhook core (claim, book-vs-flag, stale, recap) is PHPUnit `TableBillGatewayPartTest` | cashier |
| `06-part-transfer` (AC-09, BR-3/BR-4): a part is paid by bank transfer (pending, waiting), confirmed with step-up, and books — Cetak struk appears | cashier |
