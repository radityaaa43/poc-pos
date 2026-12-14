# POS & Transactions

Kembali ke indeks dokumentasi: `docs/README.md`

## Daftar Isi

- Tujuan
- Fitur Saat Ini
- Halaman dan Route
- Permission
- Alur User
- Integrasi Data
- Batasan Saat Ini
- File Sentral

## Tujuan

Menyediakan alur kasir cepat untuk pencarian produk, pengelolaan cart, checkout, hold/resume, dan distribusi dokumen transaksi.

## Fitur Saat Ini

- cari produk via barcode / pencarian
- cart multi-item
- menu dengan modifier: panel opsi dan catatan per baris, harga dan stok opsi dihitung server ([`modifiers.md`](modifiers.md))
- update qty cart
- hold transaction
- resume held cart
- clear held cart
- checkout tunai, split payment (maksimal dua tender), bank transfer, Midtrans, Xendit, pay later
- transfer tunggal dan bagian transfer pada split payment menunggu konfirmasi: transaksi tetap `pending` ("Menunggu") sampai user dengan izin `transactions-confirm-payment` mengonfirmasi; konfirmasi menandai tender transfer dan transaksi `paid`, dan transfer tunggal baru masuk rekap non-cash shiftnya saat itu (selama menunggu ia dihitung Rp 0; shift yang sudah ditutup memakai rekap tersimpannya). Bagian tunai langsung tercatat dan masuk ke kas laci shift
- **Tolak transfer** / "Reject transfer" (#599): user dengan izin `transactions-confirm-payment` menolak transfer yang masih menunggu, dari dialog konfirmasinya, dengan alasan 3 sampai 255 karakter (web dan `POST /api/v1/transactions/{transaction}/reject-transfer`, keduanya dengan step-up). Transaksi dan tender transfernya menjadi `failed` ("Gagal") dan dibayar dengan metode apa pun lewat jalur yang sudah ada (bayar ulang, Bayar selisih untuk split yang sudah menerima uang, atau Belum Lunas untuk tagihan). Tidak ada stok atau uang yang berubah; alasannya hanya tersimpan di audit log (`transaction.transfer_rejected`). Ditolak bila transfernya sudah diterima, sudah dilunasi, atau diskonnya masih menunggu persetujuan. Penjualan Bayar sekarang yang ditolak dan belum menerima uang dibatalkan saat shift ditutup, seperti pembayaran gagal lain
- print invoice / receipt / shipping label
- **Nama pesanan** / "Order name": optional, max 20 characters (a customer or buzzer number), typed under the order type at checkout (web, mobile API and offline sync, field `order_name`; blank is stored empty). The unpaid-bills list (**Belum Lunas**) leads the row with it. It prints on the receipts ("Nama pesanan: X": invoice view, 58/80 mm preview and PDF, printer and thermal browser preview; not on the A4 PDF invoice, the public invoice or the customer portal) and is the number on the kitchen card and ticket. It is set once at checkout, is cleared whenever the cart empties (so a held cart does not keep it), and table orders keep the table name
- share invoice publik
- pelanggan berbatas piutang yang ditolak: dialog bayar sekarang atau minta pengecualian persetujuan (lihat `receivables.md`)
- add customer langsung dari POS
- **Menu habis hari ini** (#695): user dengan `menu-sold-out-manage` menandai sebuah menu **Tandai habis hari ini** dari kartu menu POS untuk outlet shift-nya; kartunya berlabel **Habis hari ini** dan tidak bisa ditambahkan, sampai **Tersedia lagi** atau tanggal berganti (`APP_TIMEZONE`). Keranjang yang sudah memuatnya ditolak saat checkout (semua metode, termasuk persetujuan kredit), saat dikirim sebagai pesanan meja, dan di API mobile (`sold_out` juga `true` di daftar produknya), sebelum ada pembayaran yang ditulis; keranjangnya tetap. Penjualan offline yang memuatnya tetap diterima saat sinkronisasi. Tanda tidak mengubah stok atau HPP; setiap perubahan tercatat di audit log (`menu.sold_out_marked`, `menu.sold_out_cleared`)
- **Menu habis hari ini di QR dan filter POS** (#696): tab **Habis hari ini (n)** di POS menampilkan hanya menu yang ditandai (tersembunyi bila tidak ada). Di menu QR meja outlet itu menunya berlabel **Habis** dan tidak bisa ditambahkan. Pesanan QR yang memuat menu yang baru ditandai ditolak saat dikirim (pesanan tamu tetap di halaman), dan staf tidak bisa menerima pesanan QR yang masih menunggu dan memuatnya; stok tidak berubah, dan pesanan yang sudah diterima tidak tersentuh. POS offline menampilkan tanda dari katalog yang terakhir dimuat saat online
- penjualan walk-in: tunai, QRIS, dan transfer selesai tanpa memilih pelanggan; pelanggan wajib hanya untuk memakai poin, voucher, atau harga member; pay later (Bayar Belakangan) tidak lagi butuh pelanggan: tamu cukup mengisi catatan minimal 2 karakter
- Bill settings (**Tagihan**: service charge, PPN or PB1, cash rounding) are set per outlet; see [tax management](tax-management.md#bill-settings-tagihan-per-outlet). The service charge and the tax type change the total ([how](tax-management.md#how-a-bill-is-computed)); cash rounding changes only the cash handed over: at a rounding outlet the checkout button asks the rounded due (and refuses cash below it), the receipt prints **Pembulatan** and **Total tunai**, and the sale, its tax and every non-cash payment stay as computed. Cash rounding is computed per cash payment, so a split's cash tender rounds on its own amount and a retry or a settled bill rounds what it asks.
- **Layar Pesanan Siap** / "Order-ready display" settings are set per outlet (Settings → Outlets → edit, or `PUT /api/v1/settings/outlets/{outlet}`; `outlets-update` and a recent password confirmation): `queue_enabled` (default off), `queue_prefix` (0 to 2 letters, stored upper case; empty clears it), `queue_digits` (2 to 4, default 3), `queue_reset_time` (HH:MM, default 00:00), `queue_ready_minutes` (1 to 120, default 15) and `queue_chime` (default on). An absent field is unchanged. Each effective change writes one `outlet.queue_settings_updated` audit row with the old and new values; the outlet lists return them as `queue_settings`. Only `QueueNumberSettingsService` reads or writes them.
- **Nomor antrean** / "Queue number" (REQ-012): at an outlet with the feature on, a counter or takeaway sale (`in_store`, `takeaway`; web and API) with at least one item for the kitchen gets the next number at checkout, shown on its page, in the sales list (the invoice search finds it too) and as `queue_number` in the API. Delivery, a sale without an order type, table orders and sales synced from offline get none. Numbers start at 1 each business day (reset time, app time zone), per outlet, and start again at 1 after the highest. A number is skipped while another order of the outlet holds it: food accepted, being made or ready and not handed over, or payment awaited before the kitchen, for at most 48 hours. An add-on carries the number of the order it joins. When every number is held the sale goes through without one and the cashier is told (**"Nomor antrean habis, pilih format dengan lebih banyak digit"**; API `meta.queue_warning`). `QueueNumberService`; the counter row (`queue_counters`) is the last lock of the checkout. The number prints large on the thermal receipts (screen preview, ESC/POS, 58 and 80 mm PDF; the text preview has the line "Nomor antrean: A012") and never on the A4 or public invoice or the customer portal. An order queued offline says "Pesanan ini tidak memiliki nomor antrean." where the outlet numbers orders.
- The pricing preview takes `order_type` and its summary returns `service_charge`, `tax_kind`, `tax_base` and `bill_basis` (the inputs of the total) beside the tax and total. The POS previews again when the order type changes, so the Service charge row follows Di Tempat / Bawa Pulang / Diantar.

## Halaman dan Route

- `dashboard/transactions`
- `dashboard/transactions/history`
- `transactions.searchProduct`
- `transactions.addToCart`
- `transactions.updateCart`
- `transactions.destroyCart`
- `transactions.hold`
- `transactions.resume`
- `transactions.clearHold`
- `transactions.held`
- `transactions.store`
- `transactions.print`
- `transactions.tables` and `transactions.table-orders.store` (table orders: `docs/features/dine-in.md` "Pesanan meja dari POS")
- `transactions.public`
- `transactions.sync`, `transactions.offline-discard` (antrean offline: `docs/features/offline-mode.md`)
- `transactions.menu-sold-out.store`, `transactions.menu-sold-out.destroy` (menu habis hari ini; `menu-sold-out-manage` dan shift aktif)

## Permission

- `transactions-access`
- `menu-sold-out-manage` (tandai dan batalkan menu habis hari ini)

Operasi transaksional tertentu juga mewajibkan middleware `active_shift`.

## Alur User

1. kasir membuka halaman transaksi
2. jika shift aktif, kasir dapat cari produk dan membangun cart
3. cart dapat di-hold lalu di-resume
4. checkout membuat transaksi, detail, profit (harga baris setelah semua diskon dan PPN yang termasuk di dalamnya, dikurangi HPP), dan pengurangan stok
5. jika `pay_later`: hanya tersedia bila outlet mengaktifkan **Bayar Belakangan** (Pengaturan → Outlet, izin `outlets-update`, tercatat di audit log) dan POS online; checkout ditolak bila setting mati. Transaksi tetap `unpaid` (`is_pay_later`) dan langsung masuk dapur. Receivable dibuat hanya untuk pelanggan dengan flag *Boleh piutang* (wajib tanggal jatuh tempo); tamu atau pelanggan tanpa flag tidak punya receivable, dan tamu wajib mengisi catatan. Antrean offline lama yang berisi pay later ditolak saat sinkronisasi. Pelanggan yang punya batas piutang ditolak bila melewati batas atau punya piutang lewat jatuh tempo; kasir menerima pembayaran sekarang (`receivables.md` → Batas Piutang)
6. tagihan Bayar Belakangan tanpa piutang (tamu atau pelanggan tanpa flag) muncul di bagian **Belum Lunas** POS dengan label (catatan atau nama pelanggan), jumlah, dan umur. Kasir dengan `transactions-access` dan shift aktif di outlet tagihan melunasinya penuh dengan metode apa pun (`POST /dashboard/transactions/{transaction}/settle`); setelah retur sebagian jumlahnya sisa total, tagihan yang diretur penuh tidak tampil, dan bila dua kasir melunasi bersamaan yang pertama menang. Pelunasan dihitung di shift yang menerimanya dan tidak membuat item dapur kedua. A gateway method is charged after the payment commits, exactly as for a dine-in bill (`dine-in.md`, "Pembayaran tagihan belum lunas"): a failed charge leaves the bill payable, and one left without an answer for 120 s can be paid again. Transactions History offers the same **Bayar** for such a sale whose gateway claim was abandoned; a live claim still shows **Lihat QR**.
7. user diarahkan ke dokumen print / invoice

## Retry a failed payment

When an online payment (QRIS, Midtrans, Xendit, bank transfer) of a POS sale is `failed` or `expired`, the cashier
recovers the sale from its receipt (`transactions.print`) instead of cancelling it:

- **Coba lagi** starts the same method again. **Bayar dengan cara lain** offers cash, QRIS, a gateway or bank transfer.
- Requires `transactions-access` and an open cashier shift in the sale's outlet (route `transactions.retry-payment`,
  `TransactionPaymentRetryService`). The sale then counts in the shift where the retry happens.
- Each retry is a new *payment attempt* (`transactions.payment_attempt`). The gateway order id is `{invoice}-r{n}`,
  so the webhook can tell attempts apart. A callback for any attempt but the current one never overwrites the sale. A late *paid* one
  is booked as the payment only when the sale is not paid, no pending or paid tender holds it and the amount is what is still owed (audit
  `payment.late_after_failed`); otherwise it sets `late_superseded_payment_at`, writes the audit entry `payment.late_superseded`
  (or `payment.late_after_failed` with `booked: false`) and shows "Bayar ganda — refund manual" in the transactions history
  (filter "Perlu refund"); the refund itself is manual. History also marks a sale of any method that was paid after its shift closed — a gateway sale, a dine-in bill paid at the till, or a
  pay-later sale retried in cash — with "Dibayar setelah shift ditutup" (filter chip of the same name). A sale that was restocked is never booked late. A failed sale of attempt 0 takes the late path when it has a gateway charge of its own (#380): a gateway tender row, a single-method
  QRIS, Midtrans or Xendit sale (the web POS writes no tender rows for it), or a credit sale charged through the customer portal (a receivable;
  its late payment settles the receivable, and the amount it must match is what the receivable still owes, so a partly paid one can be booked). A gateway payment on a credit sale the cashier already paid in full through the receivable is flagged (a second payment), and so is any part of a gateway payment beyond the receivable's balance: the balance is booked, the rest is flagged "Bayar ganda — refund manual" (audit `payment.late_superseded`, `excess`). A settlement that arrives later is booked when the sale is not paid, no pending or paid tender holds
  it, nothing was restocked and the amount equals the remaining total; otherwise it is flagged "Bayar ganda — refund manual" (audit
  `payment.late_after_failed`, `booked: true|false`). A sale `transactions:expire` already cancelled and restocked is always flagged. A sale
  settled by cash after the QR expired, or with a paid cash part in a split, is flagged too, its payment unchanged. Booked after the sale's shift
  closed, it is marked "Dibayar setelah shift ditutup" and the closed recap is unchanged; a credit sale paid late through the portal is never flagged paid after close, because the closed recap already counted it by method.
  A failed sale with no gateway charge of its own (no gateway tender, no receivable, a non-gateway method such as a pay-later guest bill) stays failed.
- **Second payment on a paid sale** (POS, customer portal or dine-in, #391): a gateway settlement whose reference the sale does not store (on the
  sale or a tender), such as the same QR paid twice, is flagged "Bayar ganda — refund manual" and audited (`payment.late_superseded`), never
  booked. The same reference delivered again changes nothing. A paid sale that stores no reference cannot be compared: unless something else
  shows a second payment (settled without a gateway, or another attempt's order id), it is not flagged, only audited once per reference
  (`meta.flagged: false`) for the owner to reconcile with the gateway statement.
- Stock is not touched by a retry. A sale that `ExpirePendingTransactionsCommand` already cancelled and restocked
  cannot be retried; the cashier is told to make a new sale.
- A retried sale expires by the age of its last retry (`updated_at`), not of the sale, so a retry late in a long shift is not restocked minutes later.
- A retry moves the sale to the retrying cashier's shift (`cashier_shift_id`) but keeps `cashier_id`: that is who made the sale.
- A split sale that already has a paid part is not retried: its rest is collected instead (next paragraph).
- **Collecting the rest of a split** (#530): a pay-now split sale with a paid part whose other part failed or expired, or whose discount was denied, offers the rest on its receipt (**Bayar dengan cara lain**), and the POS **Belum Lunas** list links it with **Bayar sisa**. The rest is a new tender of the same sale, equal to `unpaidAmount()` computed on the server under the lock; the paid tenders and the sale's own shift are kept. Any open shift of the outlet may take it (the tender stores `cashier_shift_id` when it is not the sale's shift) and the recap counts each tender in the shift that took it, while the sale and its transaction count stay with its own shift; if the sale's shift is already closed the payment is marked "Dibayar setelah shift ditutup". A rest taken in another shift is marked against that taking shift when it has closed, not the sale's own open shift: the money is that shift's and its stored recap lacks it (#552). A pending transfer part is never replaced: the cashier is told to confirm it first (Jumlah diterima) and collect whatever is still owed afterwards. Every collection bumps `payment_attempt`, and the replaced tenders are kept in the audit `transaction.split_rest_collected`, so a late callback of the replaced part is booked only when the sale still owes it and nothing holds it, and is otherwise flagged "Bayar ganda — refund manual" (BR-2).
- A retry asks what the sale still owes after returns (`Transaction::remainingTotal()`), not its total, and a fully
  returned sale is refused.
- A credit sale (it has a receivable) is never retried: the receipt offers neither **Coba lagi** nor **Bayar dengan cara
  lain**, and the route refuses with "Penjualan kredit dibayar lewat piutang". Its money is collected through the
  receivable, so it is charged once and for what it still owes (#441).
- When returns put an unpaid or pending sale below its total, the amount to ask (`Transaction::amountDue()`, the rule the
  shift recap counts by) is shown as *Sisa tagihan* on the print page, Riwayat (rows and the transfer confirmation), the
  public invoice page, thermal receipts, the PDF invoice and receipts and the shipping label. The mobile API still returns
  `grand_total` only. Confirming a transfer records *Jumlah diterima* / *Amount received* (its own dialog component,
  default the amount due): the tender becomes `paid` with that amount, the sale's status follows
  `aggregateStatus`, and what is still owed is collected as the rest (#507). A pending transfer on a sale that a denied
  discount made `unpaid` is confirmed the same way (BR-5).
- **A transfer received short** (#646): on a Bayar sekarang sale paid by one bank transfer, a *Jumlah diterima* below
  what the sale owes (the dialog warns before submitting) records that amount as a paid `bank_transfer` tender, turns the
  sale into a **partly paid split** (`payment_method = split`, Belum Lunas) and leaves the rest to **Bayar selisih**, by
  any method. The money counts in the shift that holds the transfer while it is open, else in the confirming user's open
  shift at the sale's outlet (refused without one); a closed recap never changes. The sale holds its shift close like any
  partly paid split. A short receipt on a sale awaiting discount approval
  is refused and records nothing.
- **A bill received short** (#648): on a dine-in bill, or a Bayar Belakangan bill without a receivable, the amount is
  recorded the same way, but the sale stays a bill (a dine order stays in progress) that owes only what it holds no
  money for (`Transaction::owedTotal()`). **Belum Lunas** and Riwayat show that rest with **Bayar selisih**, and any
  method pays it. The money received is never deleted or asked again: paying the rest keeps its paid tender (also when
  that payment fails or its transfer is rejected), and the guest is sent to the counter. Such a bill is not split or
  paid together (`messages.bill_split.has_received`, naming its invoice) and is not retried from its receipt. A completed return that
  covers what is still owed makes it **Lunas**, with any excess flagged. That decision locks the sale's tenders after the
  sale, so a transfer confirmed while the return waited for the sale is counted (#726).
- **Split and returned sales** (#647): on a split sale only the transfer part is short and the other parts stay as they
  are; after a return the amount is measured against what the sale still owes, and a partly paid sale with a return keeps
  **Bayar selisih** and holds its close. A completed return that brings what is owed to or below the money received makes
  the sale **Lunas**, with any excess flagged "Bayar ganda - refund manual". Such sales are no longer refused.
- **Paid more than owed after a return** (#444): when a waiting gateway charge or bank transfer makes a sale paid for more
  than `Transaction::owedAfterReturns()` (total less the completed returns that refunded nothing), the sale is paid, the
  excess goes to `overpaid_amount`, "Bayar ganda — refund manual" is set, the sale page names the amount and one audit
  entry `payment.overpaid_after_return` is written. What was paid is the sum of the paid tenders; without tenders the
  gateway notification's amount (none in it: nothing is flagged), or for a transfer the *Jumlah diterima* recorded on the
  confirm (`transactions.transfer_received_amount`, #507; a sale confirmed before this change falls back to what it asked:
  the total at checkout, the amount of the last retry in `transaction.payment_retried`). A credit sale is left to its
  receivable. The refund itself is manual.
  The cash part of an excess (`Transaction::cashExcess()`: a split's excess beyond its **paid** non-cash tenders, kept
  as `meta.cash_excess`) gets its own line on the sale page, picked by `meta.shift_open`, the sale's shift when the
  excess was flagged: flagged with the shift open, hand it back from the drawer without recording a cash out (the line
  stays after that shift closes); flagged after the close, hand it back and record it as a cash out in the current shift.
- Web POS only; the mobile API does not retry.

## Add-on orders

**Tambah pesanan** on a sale's receipt (`transactions-access`) opens the POS with that order pinned (`?add_on_to=<invoice>`); the checkout then makes a new sale with its own invoice, payment, stock, shift, promotions and points, linked by `transactions.parent_transaction_id` to the root order. The original is never rewritten. Rules (`app/Services/AddOnOrderService.php`, checked again at checkout, under a lock):
- It needs an open shift in the original order's outlet; a shift closed mid-cart keeps the pinned order.
- A finished order (the original and every non-cancelled add-on paid, nothing left in the kitchen) starts a new order without a link; otherwise the add-on joins it.
- A cancelled original (expired and restocked by `transactions:expire`, dine-in order cancelled or rejected, or every line returned) is refused: "Pesanan asal sudah dibatalkan — buat pesanan baru", and its receipt has no button. A `failed` or `expired` payment that was not restocked is not a cancellation: the add-on is allowed and linked.
- Not available offline or on the mobile API; a queued offline sale carrying `add_on_to` is rejected at sync. Audit log: `transaction.add_on_created`. The add-on's receipt page shows "Tambahan untuk <original invoice>". Schema: migration `2026_12_14_100001` adds `transactions.parent_transaction_id` and `dine_orders.add_on_to_dine_order_id`, both nullable, no backfill.

## Integrasi Data

- `transactions`
- `transaction_details`
- `profits`
- `receivables`
- `bank_accounts`
- `payment_settings`

## Batasan Saat Ini

- split payment tidak tersedia saat offline; refund split pada versi ini dicatat sebagai refund tunai

- operasi cart dan checkout bergantung pada shift aktif
- payment gateway bergantung pada konfigurasi valid
- checkout masih menjadi pusat perubahan stok penjualan

## File Sentral

- `routes/web/transactions.php`
- `app/Http/Controllers/Apps/TransactionController.php`
- `resources/js/Pages/Dashboard/Transactions`
