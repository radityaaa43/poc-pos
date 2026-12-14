# Reports & Documents

Kembali ke indeks dokumentasi: `docs/README.md`

## Tujuan

Menyediakan visibilitas operasional melalui laporan dan dokumen siap cetak / share.

## Fitur Saat Ini

- laporan penjualan
- laporan profit (termasuk biaya waste dan profit setelah waste)
- laporan waste
- laporan pajak per outlet dan bulan
- Advanced Sales Insights
- daily operating expenses (see Daily Operating Expenses below)
- invoice transaksi publik dan internal
- receipt thermal 58mm / 80mm
- shipping label
- PDF receivable
- PDF payable

## Halaman dan Route

- `dashboard/reports/sales`
- `dashboard/reports/profits`
- `dashboard/reports/waste`
- `dashboard/reports/tax`
- `dashboard/reports/menu-sold-out`
- `dashboard/reports/insights`
- `dashboard/expenses`
- `dashboard/fixed-costs` (Biaya tetap)
- `pdf.transactions.invoice`
- `pdf.transactions.receipt`
- `pdf.transactions.shipping`
- `pdf.receivables.show`
- `pdf.payables.show`

## Permission

- `reports-access`
- `profits-access`
- `reports-insights-access`
- `expenses-record`, `expenses-void`
- `fixed-costs-manage` (halaman Biaya tetap)
- akses dokumen mengikuti modul asal seperti `transactions-access`, `receivables-access`, dan `payables-access`

## Alur User

1. user membuka laporan sales atau profit
2. user memfilter data
3. user membuka dokumen transaksi atau finansial terkait
4. dokumen bisa dipakai untuk print/share

## Integrasi Data

- `transactions`
- `transaction_details`
- `profits`
- `sales_returns` untuk pajak dan service charge yang dikembalikan (laporan pajak)
- `stock_wastes` untuk biaya waste (lihat bagian Waste di bawah)
- `operating_expenses` for daily operating expenses
- `receivables`
- `payables`
- `settings` untuk identitas toko

## Advanced Sales Insights

Dashboard insights menyediakan metrik operasional seperti penjualan per jam,
performa kasir, repeat customer, dan ringkasan tren yang membantu pemilik mengambil
keputusan berbasis data.

## Kitchen Speed Report

Read-only report **Laporan Kecepatan Dapur** (`reports.kitchen-speed.index`, menu Reports, permission `reports-access`).

- Filters: outlet (only the outlets the user may see), **Stasiun** and a date range; the default is the current month in the app timezone and *Semua stasiun*.
- **Stasiun**: a menu item gets one row per kitchen station, shown in the *Stasiun* column after the menu, because an item keeps the station it had at intake (a menu moved to another station mid-period shows two rows). With a station chosen (`station_id`) the per-menu figures count only that station's items; an item without a station counts as the default station (Dapur). Deleted stations keep their name on past items, are listed after the active stations as `<name> (dihapus)`, and can still be chosen; a renamed station shows its current name.
- The period counts a kitchen item on the day it was accepted (paid), in the app timezone. Only `ready` and `served` items count; cancelled, *tidak diambil* and release-carried items are left out.
- Per menu item: *Jumlah pesanan* (kitchen item rows), *Jumlah porsi* (summed quantity), median and average of *waktu buat* (preparing to ready) and of *waktu tunggu + buat* (accepted to ready), the product's `prep_target_minutes` and the share of items made within it (current target, so changing a target changes old numbers). An item without a step time counts only where both ends exist.
- One card with the average time from payment to the last item served, over orders whose live items are all served. It is order level, so the station filter does not narrow it; with a station chosen the card carries the caption *Semua pesanan dari semua stasiun*.
- A card above the table shows the data's completeness for the same filters: the kitchen items counted, how many have both a start and a ready time (cancelled and *tidak diambil* items are left out; an item still accepted or being prepared counts as incomplete), and the share of those with both, rounded to one decimal. Below the 95% target it carries the badge **Di bawah target 95%**; the target is `KitchenSpeedReportService::COMPLETENESS_TARGET`, not a setting.
- Medians are computed in PHP (`KitchenSpeedReportService`); minutes show with one decimal ("4,5 mnt"). An empty period says so instead of showing zeros.
- A **Nomor antrean** section (`QueueNumberMetricService`, REQ-012 success metrics) shows for one outlet when it has queue numbers on now or had a numbered order in the period; it is order level (the station filter does not narrow it), counts an add-on as its original order and writes nothing.
  - *Cakupan nomor*: paid or pay-later in-store and takeaway checkout sales with kitchen food that got a number. Left out: QR or table bills, offline sales sent later, sales made while the feature was off (read from the settings audit log) and sales before the outlet's first numbered sale. A sale that found no free number counts against the share.
  - *Median siap sampai diserahkan*: last handover minus last ready, over numbered orders whose items were all handed over; an order with a cancelled, returned or *tidak diambil* item is left out.
  - *Keluar karena batas waktu*: of the numbered orders that reached *Siap diambil*, those not handed over within the outlet's **current** time limit, which the section names.

## Sales per Option

Read-only report **Penjualan per Opsi** (`reports.modifiers.index`, menu Reports, permission `reports-access`): quantity sold and option revenue per modifier option. Rules: `docs/features/modifiers.md` → *Laporan penjualan per opsi*.
## Unprinted Kitchen Tickets Report

Read-only report **Tiket Dapur Tidak Tercetak** (`reports.kitchen-unprinted.index`, menu Reports, permission `reports-access`), per outlet and date range; the default is the current month in the app timezone.

- Lists every kitchen ticket that was due in the period but no print device of the outlet recorded as printed, after a 30-second grace. It is derived from `kitchen_items` and `kitchen_ticket_prints`; there is no new table and a GET writes nothing.
- One row per order and station, numbered as on the kitchen display, with the order number, the station, the outlet's print devices that existed by the due time and the time; a ticket printed later through Coba lagi leaves the list, and Cetak ulang (client-side) records nothing. Cancelled items are left out; a served ticket that never printed stays listed, and an outlet with no print device lists nothing.
- A per-day count table and the period total (target 0); 0 shows "Semua tiket pada periode ini tercetak". The ticket list is capped at the newest 500 rows (the page says so) while the counts stay exact. The service is `KitchenUnprintedReportService`.
- Above it, a card with the share of tickets **printed within 10 seconds** of reaching the kitchen (`KitchenPrintTimelinessService`): the first print on any device decides, exactly 10 s is on time, and a ticket that never printed counts against the share, so the printed and never-printed halves add up. The share is floored to one decimal (94.96 shows 94.9) and below 95% the period figure and each day row carry **Di bawah target 95%**; no tickets due shows no percentage. The time is when the server learns of the print, up to 5 s after the paper, and the page says so. Days follow the app timezone.

## Laporan Pajak

Laporan read-only **Laporan Pajak** (`reports.tax.index`, menu Reports, permission `reports-access` — sama dengan laporan penjualan) per outlet dan bulan WIB (`Asia/Jakarta`; batas bulannya dikonversi ke zona waktu aplikasi sebelum query).

- Hanya penjualan **lunas** (`payment_status = 'paid'`), dihitung pada `created_at` penjualan. Ini sengaja **berbeda dari laporan penjualan**, yang menghitung semua status: pajak baru terkumpul saat penjualan lunas. Retur dihitung pada `completed_at` dan hanya untuk penjualan lunas, jadi retur mengurangi bulan saat diselesaikan, bukan bulan penjualannya. Penjualan yang belum/tidak lunas tidak dihitung.
- Dasar pajak adalah `transactions.tax_base`, jumlah yang dipakai saat pajak dihitung (BR-2), sehingga dasar × tarif = pajak yang tampil dan laporan bisa dipakai untuk pelaporan. Penjualan sebelum rilis (tanpa `tax_base`) tampil di baris sendiri **Sebelum rilis (dasar dihitung ulang)** dengan dasar `grand_total - tax_total - service_charge` (dikurangi `shipping_cost` hanya untuk PB1). Tidak ada angka yang dihitung ulang dari produk atau pengaturan, jadi mengubah pengaturan tidak menggeser bulan lalu.
- PPN dan PB1 adalah baris terpisah plus baris total; penjualan lama dengan `tax_kind` null dihitung sebagai PPN. Kolomnya: jumlah tagihan, dasar pajak, service charge, pajak terkumpul, dasar/service/pajak yang dikembalikan, dan bersihnya (terkumpul dikurangi retur; bisa negatif bila retur sebulan lebih besar dari penjualannya). Dua query agregat, tanpa migrasi, tulis, atau lock. Tidak ada ekspor.
- Retur dari baris yang harganya termasuk PPN yang dicatat sejak #611 (kolom `sales_returns.tax_included_refunded`) sudah dikurangkan: PPN di dalam harga itu dikeluarkan dari dasar dan ditambahkan ke pajak yang dikembalikan, jadi penjualan yang diretur penuh berakhir di 0 dasar dan 0 pajak. Retur lama (sebelum #611, kolom itu NULL) belum bisa dikurangkan; halaman hanya menampilkan peringatan untuk retur seperti ini.

## Profit Report: Biaya Waste dan Waste Report

Laporan profit menampilkan **Biaya waste** sebagai baris sendiri dan **Profit setelah waste** (profit penjualan dikurangi biaya waste), dihitung dari `stock_wastes` yang berstatus `recorded`/`cancelled` pada `recorded_at` di periode itu, dikurangi nilai yang dibatalkan pada `cancelled_at` di periode itu. Jadi pembatalan mengurangi periodenya sendiri; `pending` dan `rejected` tidak pernah dihitung. Nilai waste tidak masuk ke HPP penjualan: `profit_total` dan `margin` tetap penjualan saja. Kedua baris disembunyikan (dengan catatan penjelasan) saat filter faktur, kasir atau pelanggan aktif, karena waste tidak punya ketiganya. Nilainya juga ada di `GET /api/v1/reports/profits` (`summary.waste_cost_total`, `summary.profit_after_waste`).

## Profit Report: cost lines, Biaya tetap and Laba bersih

After **Profit setelah waste** the report shows one line per cost source and then **Laba bersih (sebelum pajak penghasilan)** = Profit setelah waste minus every cost line; it may be negative. Each source is a `ProfitCostLine` class in `app/Services/ProfitCost/` listed in `ProfitCostLines::PROVIDERS`. A source returns no line (`null`) while an invoice, cashier, customer or warehouse filter is set: the lines and Laba bersih are then hidden with a one-sentence note. A source that fails shows "-" and a note, and Laba bersih is not shown.

**Biaya harian** is the expense list's total for the same dates (`OperatingExpenseCostLine`, `OperatingExpenseService::netTotal`):
every expense dated in the period, whatever its status, minus the ones cancelled in it, so a period that holds only a
cancellation is negative. An open date has no bound. A user with `expenses-record` or `expenses-void` also gets the link
**Lihat biaya harian**; the totals themselves need only `profits-access`. The cost lines read the report's one active outlet
and never add outlets together.

**Biaya tetap** spreads each fixed cost's monthly amount over the days of its month (`FixedCostLines`, table `fixed_costs`). The part for the first `k` days of a month with `n` days is the amount x `k` / `n` rounded half up, and days `a` to `b` are that figure for `b` minus the figure for `a-1`, so a full month equals the amount and adjacent ranges add up to it. Only costs with status `active` or `ended` of the report's outlet(s) count, from their start month to their end month; an empty start date begins at each cost's start month, an empty end date is today in WIB, and a reversed or unreadable period gives 0. Without a fixed cost the line shows 0 and nothing is backfilled. Costs are added and listed on **Biaya tetap** (`/dashboard/fixed-costs`, menu and both routes behind `fixed-costs-manage`; there is no API write route). The form takes a name (at most 100 characters), an outlet the user can access, a monthly amount of 1 to 1,000,000,000, a start month no earlier than last month (WIB) and an optional end month not before it. The list shows the accessible outlets' costs, newest start month first, with filters by outlet and status; an `active` cost whose end month has passed shows **Berakhir**. `FixedCostService::create` records the cost and its `fixed_cost.created` audit entry. Nothing blocks the same cost being saved twice except the disabled button while saving. An outlet with any fixed cost, cancelled ones too, cannot be deleted. Each row offers only what it allows, and the server checks again on the row under a lock (`FixedCostService`). **Ubah nominal mulai bulan X** (`change-amount`): X this month or later, after the start month and not after the end month; the old row ends the month before X and a new row takes the new amount from X to the old end month. X may also be the row's own start month while that is last month or later: the old row becomes **Dibatalkan** (reason *diganti*) and the new one starts the same month. **Akhiri** (`end`) sets the last month, this month or later, and only ever moves an existing end month earlier; an extension is a new cost. **Batalkan** (`cancel`, reason required) is allowed while the start month is last month or later (WIB), also for a one-month cost that has run out; an older cost is ended instead. Past months never change after Ubah nominal or Akhiri. The three actions write `fixed_cost.amount_changed`, `fixed_cost.ended` and `fixed_cost.cancelled` audit entries with the values before and after.

The figures are also in `GET /api/v1/reports/profits` (`summary.cost_lines`, `summary.operating_expense_total`, `summary.fixed_cost_total`, `summary.net_profit`; `null` when hidden).

## Profit Report: how a sale's profit is worked out

One `profits` row per sale line, written at checkout by `ProfitLedgerService`: the line's price, less its share of every bill-level discount (manual, redeemed points, voucher) and less the PPN its price includes, less its frozen HPP. A promotion is already inside the line price, so it is never taken off twice; service charge, tax on top (PB1, exclusive PPN) and shipping are added to the bill but are not revenue, so they never enter profit. The shares use cumulative rounding, so the rows add up to the sale's net revenue less HPP to the rupiah. Denying a manual discount restores the bill and rebuilds the rows; approving keeps them.

This is forward only: sales recorded before this rule keep their stored profit, so a voucher or points sale from before it still shows the overstatement it recorded. The report has no before/after marker.

## Profit Report: how a return counts

A return reduces `profit_total` through the same `profits` ledger: one row per completed return, equal to the
item's net revenue (the #545 refund base) minus the cost of the units that went back to stock. A line with no
restock keeps its cost, so the profit shows the ingredient loss; returns completed before this rule keep their
stored rows.

**Laporan Waste** (`reports.waste.index`, menu Reports, permission `profits-access`) menampilkan satu outlet dan satu periode (default bulan berjalan di zona waktu aplikasi): total biaya waste, jumlah dan nilai per item (menu tampil sebagai menu, nilainya dari harga pokok bahan resep) dan jumlah catatan serta nilai per alasan. Pembatalan mengurangi nilainya; sebuah item yang bersih nol pada periode itu tidak ditampilkan.

Laporan yang sama juga menampilkan **waste per pencatat dan per hari** (jumlah catatan, nilai, dan berapa catatan yang nilainya di batas persetujuan outlet atau sampai 10% di bawahnya; batas yang dipakai adalah batas outlet saat ini, ditulis di tabel) supaya deretan catatan kecil di bawah batas terlihat, dan **persentase waste**: biaya waste bersih periode itu dibagi HPP penjualan periode itu (harga pokok `cost_total` penjualan, dikurangi retur yang barangnya dikembalikan ke stok; penjualan yang dibatalkan permanen tidak dihitung). Tanpa penjualan, persentase tidak ditampilkan.

## Profit Report: Biaya transaksi pembayaran

The cost line **Biaya transaksi pembayaran** is what the payment providers take from the money received in the period.
Rates are set per outlet and method (Settings → Biaya pembayaran, ADR 0002) and applied when the report is read, so a
new rate never rewrites an earlier day.

- Counted: every paid sale by its own method and every paid part of a split by the part's method, on the day the money
  arrived (`paid_at`, else the sale's `created_at`). A transfer counts the amount received. A completed return keeps
  its fee. Pending, expired, unpaid and cancelled payments carry none.
- Also counted: a table-bill payment taken at the counter (one payment over several bills is one payment, by its
  method, on the day it was paid, in the outlet of the shift that took it) and a receivable payment (by the method and
  the date typed on it, so a backdated one lands on its own day and a future one waits for it; whole rupiah, rounded
  per payment). The sales these pay carry a method that is not money (`bill_split`, `pay_later`), so nothing counts twice.
- A payment of nothing pays no fixed fee. The cost lines follow the report's one active outlet and are hidden when
  there is none; they are never a total across outlets.
- A method without a rate shows **Belum diatur** and adds nothing; only a saved 0 % rate shows Rp 0. An outlet with no
  rate at all shows **Belum diatur** instead of a figure. A gateway's own method names (for example `gopay`) are summed
  under **Metode lain** without a fee.
- **Rincian biaya transaksi** lists payments, money received and fee per method.
- Under an invoice, cashier, customer or warehouse filter the line, its breakdown and Laba bersih are hidden.
- Also in `GET /api/v1/reports/profits` (`summary.cost_lines`, `summary.payment_fee_total`, `summary.net_profit`).

## Daily Operating Expenses (REQ-013)

**Biaya Harian** (`dashboard/expenses`, route names `expenses.index`, `expenses.store` and `expenses.void`) records an outlet's daily
spending other than raw materials and lists one outlet's month, with category and status filters.

- **Permissions**: `expenses-record` records and reads the list; `expenses-void` reads the list and cancels records. `manager` and
  `super-admin` get both from the seeders, `cashier` gets neither. A user lists and records only for the active outlets
  they can access.
- **Date window**: from the 1st of last month to today, both in the application time zone (`APP_TIMEZONE`).
- **Categories**: `utilities` (Listrik dan air), `fuel` (Gas dan bahan bakar), `cleaning` (Kebersihan), `maintenance`
  (Perawatan dan perbaikan), `transport` (Transport), `supplies` (Kemasan dan perlengkapan), `marketing` (Pemasaran),
  `other` (Lainnya).
- **Amount** is whole rupiah from 1 to 1,000,000,000; the note is optional, up to 255 characters. A record cannot be
  edited or deleted, and one form sent twice stores one record (`client_key`; the key of another user or outlet is
  refused).
- **Batalkan** (`expenses-void`, an outlet the user can access): needs a reason of up to 500 characters. The record
  shows **Dibatalkan** with who, when and why; the cost reverses on the day it is cancelled. Only the first of two
  cancellations counts, and the second user is told who cancelled it. Audit event `operating_expense.voided` adds the
  reason and the cancellation date.
- **Total bulan** is every record dated in the month, whatever its status, minus the records cancelled in the month: a
  record cancelled in a later month stays in its own month and reverses in the cancellation month, so a total can be
  negative. The list shows the records dated or cancelled in the month; the filters narrow the rows, not the total.
- Recording changes no stock, cashier shift or drawer cash. The audit event `operating_expense.recorded` holds outlet,
  category, date, amount and actor, never the note.
- An outlet with an expense record, whatever its status, cannot be deleted; deactivate it instead.
- **Rollout**: `php artisan migrate`, `php artisan db:seed --class=PermissionSeeder`, then
  `php artisan db:seed --class=RoleSeeder`. The seeders do not grant them to a shop's own roles: the owner does that
  under Settings → Roles.
- The profit report shows these records as its **Biaya harian** line (see *Profit Report: cost lines* above).

## QR Payment Report (REQ-005 success metrics)

**Pembayaran Online QR** (`reports.qr-payment.index`, menu Reports → Pembayaran Online QR, permission `reports-access`) menunjukkan satu outlet dan satu bulan (zona waktu aplikasi): jumlah tagihan QR yang lunas, berapa yang dibayar online oleh tamu (metode gateway, tanpa baris tender — bayaran kasir selalu punya tender, jadi tidak terhitung online), porsi online, median waktu dari pesanan diterima sampai masukan dapur pertama untuk tagihan bayar-sekarang yang dibayar online dan punya baris dapur (satu desimal; "-" bila tidak ada), dan jumlah tagihan bertanda *Bayar ganda — refund manual* di bulan itu. Sumbernya penjualan yang punya pesanan dine-in, dihitung pada bulan `dine_orders.accepted_at`; `QrPaymentReportService::monthSummary()` mengembalikan `month, paid, paid_online, online_percent, median_minutes, timed, double_paid`. Bulan tanpa tagihan lunas menampilkan catatan kosong.

## Efek Bisnis Penting

- laporan sales dan profit bergantung pada kualitas data transaksi
- sales return dan inventory correction dapat memengaruhi pembacaan operasional pada laporan terkait
- laporan sales punya baris sendiri "Dibayar setelah shift ditutup" (`summary.paid_after_close_count` dan `summary.paid_after_close_total`, juga di `GET /api/v1/reports/sales`): jumlah dan total uang yang masuk setelah shift pemilik penjualan ditutup dengan uang yang belum ada di rekap shift itu (daftar jalurnya di `cashier-shifts.md`, tagihan dine-in di kasir dan retry tunai termasuk; penjualan split hanya menghitung bagian yang masuk setelahnya), dihitung pada tanggal penjualannya dan sudah termasuk dalam total periode. Baris lama tanpa nilai tersimpan dihitung sebesar total penjualannya; `summary.paid_after_close_estimated_count` menghitung baris lama itu dan halaman menampilkan catatan kaki perkiraan. Baris tersembunyi bila 0, dan barisnya diberi lencana yang sama. Rekap shift yang sudah ditutup tidak berubah (lihat `cashier-shifts.md`)

## Batasan Saat Ini

- cakupan metrik mengikuti data transaksi, customer, dan shift yang tersedia
- analitik tidak menggantikan laporan akuntansi atau forecasting penuh

## File Sentral

- `app/Http/Controllers/Reports/SalesReportController.php`
- `app/Http/Controllers/Reports/ProfitReportController.php`
- `app/Http/Controllers/Reports/WasteReportController.php`
- `app/Services/StockWasteReportService.php`
- `app/Http/Controllers/Reports/MenuSoldOutReportController.php`
- `app/Services/MenuSoldOutMetricService.php`
- `app/Http/Controllers/Apps/OperatingExpenseController.php`
- `app/Services/OperatingExpenseService.php`
- `app/Http/Controllers/DocumentController.php`

## Split Bill Report

**Reports → Laporan Split Bill** (`/dashboard/reports/split-bill`, `reports-access`): per outlet and month (WIB), the
table bills fully paid, how many were paid with a split (Bagi rata, per item) and the split share, as
`split bills / paid table bills` with one decimal; no paid bill shows "-". Read-only, no migration, two count queries.

- A table bill is a paid sale with a dine order, scoped to the outlet's warehouses (deactivated ones included).
- A bill counts once, in the month of its **last paid payment**: a tenders' `paid_at` (a cash or EDC tender has none
  by design, so its `updated_at` is the moment it was taken), or #427's paid `bill_payments.paid_at`, whichever is
  later; a bill paid by two parts in two months counts in the later one.
- A bill counts as split when **any split part was paid**, whatever the split's status is now: a split cancelled
  after a paid part still counts; a split cancelled before any payment does not (BR-4).
- Each split bill is classified once: **per item** when any paid part was an item part (#428), otherwise **Bagi
  rata** — so the two figures always add up to the split bills (#639).
- Month boundaries use `APP_TIMEZONE` (WIB only when it is `Asia/Jakarta`); outlets have no timezone of their own.

## Menu habis (REQ-014 metrics)

**Reports → Menu habis** / "Sold-out menus" (`/dashboard/reports/menu-sold-out`, `reports-access`): the active outlet and
one WIB month, no outlet picker. Read-only: `audit_logs` and `dine_orders`; no migration, write or lock (#709).

- **Usage:** the outlet's `menu.sold_out_marked` audit rows in the month, and the five menus marked most often (ties by
  name). The name is the newest row's, so a deleted menu keeps it. The outlet is `meta.outlet_id`, filtered in PHP.
- **Rejections:** the 30 days before the outlet's first mark ever against that day and the 29 after it, up to today.
  Counted: QR orders of the outlet's tables with status `rejected` whose reason, the text after the last
  `[Penolakan: ` in `notes`, contains "habis" (any case), by the order's `updated_at`. A guest's own note is never read.
  The automatic sold-out refusals at submit and accept (REQ-014 AC-12, AC-13) leave no rejected order, so they are not
  counted.
