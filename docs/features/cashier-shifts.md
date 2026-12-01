# Cashier Shifts

Kembali ke indeks dokumentasi: `docs/README.md`

## Tujuan

Mengontrol sesi kerja kasir agar transaksi kasir memiliki konteks shift yang jelas, termasuk cash opening, cash closing, dan summary operasional.

## Fitur Saat Ini

- open shift
- list shift
- detail shift
- close shift
- force close untuk user berwenang
- ringkasan expected cash, actual cash, selisih, transaksi, dan sales return

## Halaman dan Route

- `dashboard/cashier-shifts`
- `cashier-shifts.store`
- `cashier-shifts.show`
- `cashier-shifts.close`

## Permission

- `cashier-shifts-access`
- `cashier-shifts-open`
- `cashier-shifts-close`
- `cashier-shifts-force-close`

## Alur User

1. kasir membuka shift dengan opening cash
2. route transaksi tertentu mewajibkan shift aktif
3. selama shift aktif, transaksi dan sales return tercatat dalam konteks shift
4. saat penutupan, kasir mengisi actual cash
5. sistem menghitung selisih dan summary shift

## Integrasi Data

- `cashier_shifts`
- transaksi cash / non-cash
- sales returns
- middleware `active_shift`

## Efek Bisnis Penting

- tanpa shift aktif, operasi inti transaksi diblokir
- close shift dipakai untuk rekonsiliasi cash operasional
- rekap tidak menghitung penjualan yang dibatalkan (lihat Closing a shift); rekap non-cash hanya menghitung uang yang sudah diterima: penjualan gateway (`qris`, `midtrans`, `xendit`) yang belum `paid` (pending atau gagal) tidak ikut, dan masuk begitu lunas. Penjualan split hanya menghitung tender yang sudah `paid` (tunai masuk penjualan tunai, sisanya non tunai), masing-masing di shift yang menerimanya (`transaction_tenders.cashier_shift_id`, atau shift penjualan bila kosong; sisa split yang ditagih di shift lain masuk ke shift itu, sedangkan penjualannya dan jumlah transaksinya tetap di shift asal); bagian yang masih menunggu atau gagal tidak ikut. Tagihan terbuka (`open_bill`) dan penjualan Bayar Belakangan tanpa piutang yang belum lunas belum menghitung apa pun. Kredit (Bayar Belakangan dengan piutang) dihitung saat penjualan, sedangkan transfer tunggal mengikuti aturan gateway: selama belum `paid` ia tidak masuk rekap non-cash, dan masuk sebesar yang harus dibayar saat transfer dikonfirmasi (#529)
- a pay-later or dine-in bill, and a sale whose payment was retried, counts what it was asked for, not its total, in the bucket it is counted in (cash, or non-cash for gateway and transfer). A counter payment asks the sum of its tenders, so a return recorded after it changes nothing. A guest online payment or a payment retry writes no tenders: the returns that refunded nothing (recorded before payment) are taken off. A split, dine-in included, counts only its paid tenders (above): an unconfirmed transfer part counts 0 until confirmed, and nothing is taken off a split. Returns come only off money the recap added, so an unpaid Bayar Belakangan sale without a receivable takes off nothing (#396 BR-8). A return after payment counts under refunds as before, and credit sales are unchanged. No sale takes off more than its total (returns are priced before a bill discount), and a bill booked as a shortfall by a forced close, which the sales totals leave out, takes off nothing. A payment of more than the sale owes after its returns (a return completed while it waited) counts only what was owed, for every sale, a checkout one too: the excess is stored in `transactions.overpaid_amount`, flagged for a manual refund and never a sale (#444). It comes off the bucket the sale is counted in; the part of a split's excess beyond its paid non-cash tenders comes off the cash sales (so off expected cash).
- **Pembulatan tunai** (REQ-010): `cash_rounding_total` menjumlahkan pembulatan dari penjualan tunai dan tender tunai split dengan filter yang sama seperti `cash_sales_total`; `expected_cash` memakai uang tunai setelah pembulatan, sedangkan `cash_sales_total` tetap nilai penjualan. Retur tidak mengembalikan pembulatan (uangnya tetap di laci, jadi `expected_cash` menyimpannya). Laporan cetak shift menampilkan baris **Pembulatan Tunai** (bertanda) bila bukan nol; rekap shift yang sudah ditutup membaca nilai tersimpan dan tidak pernah menghitung ulang.
- rekap shift yang sudah ditutup adalah snapshot tersimpan dan tidak pernah berubah, juga saat aturan hitungnya berubah (halaman shift dan laporan cetak membaca total tersimpan). Uang yang belum ada di rekap itu dan masuk setelah shift ditutup (atau force close) menandai penjualan `paid_after_close_at` ("Dibayar setelah shift ditutup") dan audit `payment.paid_after_close`: pembayaran gateway, sisa penjualan split (lewat webhook atau konfirmasi transfer, saat penjualan menjadi lunas), pelunasan Bayar Belakangan tanpa piutang, dan konfirmasi transfer atas tagihan yang dibukukan sebagai kekurangan. Pelunasan di kasir memindahkan tagihan ke shift yang menerima uang, jadi dihitung di sana; pembayaran lewat webhook atau konfirmasi transfer tidak memindahkan shift dan tidak masuk rekap shift mana pun. Pelunasan Bayar Belakangan di kasir lewat transfer atau gateway baru ditandai saat transfer dikonfirmasi atau webhook masuk; shift yang tutup paksa dikenali dari audit `cashier_shift.hold_overridden` yang membukukan tagihan itu (`CashierShiftService::forcedCloseThatBooked`). Tagihan dine-in yang dibayar di kasir setelah shift pemiliknya ditutup (force close termasuk; tunai, takeover, transfer, atau gateway) juga ditandai, begitu juga penjualan Bayar Belakangan yang diulang tunai dari halaman cetak setelah shiftnya ditutup (`source` di audit menyebut jalurnya). Baris "dibayar setelah shift ditutup" di laporan penjualan menjumlahkan uang yang benar-benar masuk setelah shift ditutup (`transactions.paid_after_close_amount`: tender lunas yang `paid_at`-nya pada atau setelah `closed_at`, atau yang ditanyakan saat itu); baris lama tanpa nilai tersimpan dihitung sebesar total penjualannya dan ditandai sebagai perkiraan di laporan Sisa split yang ditagih di shift lain dan baru lunas setelah shift penerimanya ditutup ditandai atas shift penerima itu, bukan shift penjualan: rekap shift itulah yang tidak memuat uangnya (#552).
- pembayaran dine-in lewat ledger split tagihan (#427) dihitung **sekali per pembayaran, di shift yang menerimanya**: `bill_payments` milik shift itu dengan status `paid` menambah `cash_sales_total`/`expected_cash` bila tunai dan `non_cash_sales_total` bila bukan, sedangkan penjualan yang `payment_method = bill_split` dikeluarkan dari jumlah tunai dan non-tunai berbasis transaksi, jadi tidak ada rupiah yang dihitung dua kali. Rekap shift yang sudah ditutup tetap snapshot tersimpan (uang yang masuk setelahnya tidak mengubahnya), dan `CashierShiftService::countedInClosedRecap('bill_split')` selalu false karena setiap pembayaran ledger membawa shift-nya sendiri.

## Closing a shift: hold, force close, auto-cancel

Everything below counts only the orders whose transaction is on the closing shift (`transactions.cashier_shift_id`; for dine-in, the shift that accepted the order). Other shifts never hold the close and are never touched.

- **What holds a close** (`ShiftCloseBlockerService`, listed on the shift page under "Belum selesai"). A held close is refused ("Shift tidak bisa ditutup: ...") and changes nothing; the API answers 422 with the list in `errors.blockers` (`type` is `item`, `bill`, `split`, `discount` or `transfer`; `/api/v1/cashier-shifts/{id}/close` and `/api/v1/pos/shift/close`). It is held by:
  - a kitchen item not handed over (`accepted`, `preparing` or `ready`);
  - an unpaid bill from the POS "Belum Lunas" list: a dine-in bill, or a guest's Bayar Belakangan sale, including one with a waiting or failed online attempt. A credit customer's receivable never holds the close;
  - a partly paid Bayar sekarang split sale (`Transaction::scopePartlyPaidSplit`): at least one tender is paid and the sale is not, so the transfer or gateway part is still waiting or has failed. It is listed with the amount still owed. A sale with a completed sales return does not hold. Sisa pembayarannya ditagih dari struk di shift mana pun yang terbuka di outlet itu, dan tender sisa tercatat di shift yang menerimanya;; a sale whose manual discount was denied is the exception: it never holds the close (#509 BR-3), its received money stays in the recap and the rest is collected later with Bayar selisih
  - a sale whose manual discount still waits for approval (`discount_approval_status = pending`, `payment_status = pending_approval`), listed last as `type` `discount` with its id, invoice, customer name or note as the label, and the discount amount (not the grand total). A holder of `discounts-approve` approves or denies it from this list; without that permission the row is read-only. An approved, denied or cancelled (restocked) sale does not hold (#542).
  - a split-bill part's bank transfer this shift recorded that nobody confirmed or cancelled yet (#429): `type` `transfer`, the table as the order, the part (`1/2`) as the label, the part's amount. A force close books nothing for it (audit `pending_transfers`); confirming it later counts the money in the confirming shift. A pay-together transfer for several tables (#663) holds the same way: the table names (`Meja 7, Meja 8`) as the order, no label, the whole amount.
- **Force close** (permission `cashier-shifts-force-close`, the owner of the shift included; password step-up as before). A held shift closes only when the request itself says `force: true`, a manager closing someone else's shift too: a page loaded before the hold appeared is refused with the list. When something holds the shift, a note of at least 3 characters is required, and:
  - the held items become `not_collected` (Tidak diambil);
  - the unpaid bills are booked in `cashier_shifts.unpaid_bills_total` as a shortfall: `cash_difference = actual_cash - expected_cash - unpaid_bills_total`. They are left out of non-cash sales, so the recap counts them once. A partly paid bill books only what is still owed;
  - the bills stay payable; a later payment counts in the shift that takes it, and the closed recap does not change;
  - partly paid split sales are neither cancelled, restocked nor booked as a shortfall (their unpaid part is not cash), so `cash_difference` is unaffected; they stay open for the rest of the payment;
  - sales whose discount still waits for approval are neither cancelled nor restocked and not booked as a shortfall: the sale stays `pending_approval` and its request stays `pending`, decided later from the approvals page or the shift page. The cash taken at checkout is already in `cash_sales_total`/`expected_cash`, so the force-closed shift shows no false surplus, and a later approve or deny never changes the stored recap (#542);
  - audit: `cashier_shift.hold_overridden` (note, items, bills, total, `partly_paid_splits` with invoice and amount owed, `pending_discounts` with invoice and discount, cancelled sales) beside `cashier_shift.force_closed`.
- **Auto-cancel of unpaid Bayar sekarang sales.** Every close that goes through cancels the shift's sales with no money received (pending, failed or expired): stock goes back to `product_warehouse` and `products`, the sale is marked failed, and `transaction.cancelled_on_shift_close` is audited. It uses the same routine as `transactions:expire` (`UnpaidSaleCancellationService`). Not cancelled: bills, dine-in orders, a split with a paid part (it holds the close instead), and a sale with a completed sales return. An unconfirmed bank transfer is unpaid and is cancelled too: confirm it before closing. A cancelled sale leaves every recap total and the transaction count.
- **Offline queue.** The shift page disables the close button while this device still holds unsynced sales ("Sinkronkan transaksi offline dulu").

## Selisih kas sebelum dan sesudah pembulatan (#691)

Di daftar shift, untuk outlet aktif (metrik sukses REQ-010, hanya baca; `CashRoundingMetricService`):

- Awal pembulatan = tanggal (zona waktu aplikasi) audit `outlet.bill_settings_updated` terbaru yang mengubah `cash_rounding_unit` dari 0 ke 100 atau 500. Pembulatan sedang mati: hanya "Pembulatan tunai tidak aktif di outlet ini."; menyala tanpa audit itu: hanya "Tanggal mulai pembulatan tidak diketahui."
- **Sebelum** = 30 hari sebelum tanggal itu; **Sesudah** = tanggal itu dan 29 hari berikutnya, sampai hari ini. Dihitung per `closed_at`: shift `closed` atau `force_closed` dengan kas dihitung (`actual_cash`), semua gudang outlet, dan hanya shift yang terlihat oleh pengguna di daftar.
- Per periode: jumlah shift, rata-rata selisih kas mutlak (Rupiah bulat), dan jumlah shift dengan selisih.
- Pengguna dengan `outlets-update` juga melihat "Outlet dengan service charge atau PB1 aktif: n dari m" atas outlet aktif yang bisa ia akses.

## Batasan Saat Ini

- shift tidak dimaksudkan sebagai workflow approval
- force close dibatasi untuk user tertentu

## File Sentral

- `app/Http/Controllers/Apps/CashierShiftController.php`
- `app/Services/CashierShiftService.php`
- `app/Http/Middleware/EnsureActiveCashierShift.php`
