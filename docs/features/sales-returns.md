# Sales Returns

Kembali ke indeks dokumentasi: `docs/README.md`

## Tujuan

Mengoreksi transaksi penjualan yang sudah terjadi melalui retur parsial atau penuh yang tetap menjaga stok, profit, dan piutang tetap sinkron.

## Fitur Saat Ini

- create draft sales return dari histori transaksi
- update draft retur
- complete retur
- refund tunai
- store credit
- restock ke inventory, termasuk bahan opsi modifier sesuai resep saat dijual (`docs/features/modifiers.md` → Retur)
- koreksi receivable untuk transaksi `pay_later`
- retur mengembalikan service charge dan pajak secara proporsional (pembulatan tunai tidak dikembalikan)
- retur mengembalikan harga item yang benar-benar dibayar (setelah diskon) dan memindahkan poin loyalty
- retur membalik profit sebesar pendapatan bersih item dikurangi HPP unit yang kembali ke stok
- histori retur penjualan

## Halaman dan Route

- `dashboard/transactions/history`
- `dashboard/sales-returns`
- `sales-returns.create`
- `sales-returns.store`
- `sales-returns.show`
- `sales-returns.update`
- `sales-returns.complete`
- API: `POST /api/v1/sales-returns` takes the sale as `transaction_id` in the body, with the same fields as the web form (201 with the draft; 404 for a sale the user cannot access, 422 without `transaction_id`)

## Permission

- `sales-returns-access`
- `sales-returns-create`
- `sales-returns-complete`

Di API, kemampuan token sama dengan izin web: baca `sales-returns-access`, form/buat/ubah draft `sales-returns-create`, selesaikan `sales-returns-complete`.

## Alur User

1. user membuka histori transaksi
2. jika transaksi masih punya qty yang returnable, tombol retur tampil
3. user membuat draft retur dari transaksi asal
4. user memilih qty retur, alasan, dan opsi restock
5. user menyimpan draft
6. user menyelesaikan retur
7. sistem memperbarui stok, profit, dan receivable bila relevan

## Nilai Retur

`total_return_amount` = nilai item yang diretur − `discount_deducted` + `service_refunded` + `tax_refunded`. Refund tunai, saldo toko, penurunan piutang, sisa tagihan (`remainingTotal()`), daftar open bill, dan rekap shift semuanya membaca nilai ini.

- Nilai item yang diretur adalah harga baris (yang sudah bersih dari promo baris/grup) dikurangi bagian diskon bill-level penjualan: `discount`, `loyalty_discount_total`, dan `customer_voucher_discount`, dibagi proporsional terhadap nilai kotor yang diretur. `transaction_details.discount_total` hanya informasi dan tidak dikurangi lagi. Bagian tiap retur dibulatkan kumulatif: seluruh retur satu penjualan berjumlah tepat sebesar uang yang dibayar pembeli untuk item (`Σprice − diskon bill-level`) dan retur terakhir menanggung sisa pembulatan. Diskon yang dipotong dicatat di `discount_deducted`.
- Service charge dan pajak dibagi proporsional terhadap nilai kotor item yang diretur, dengan pembulatan kumulatif bilangan bulat: bagian dari seluruh retur satu penjualan berjumlah tepat sebesar yang pernah ditagih dan retur terakhir menanggung sisa pembulatan.
- Poin redeem yang dipakai pada penjualan kembali sebagai poin (bukan uang); poin yang diperoleh pada penjualan ditarik kembali, keduanya proporsional terhadap nilai retur. Saldo poin tidak pernah turun di bawah 0: poin yang sudah tidak dipegang pelanggan dicatat sebagai kekurangan di audit retur (`points_shortfall`).
- Pajak yang dikembalikan tidak termasuk PPN atas ongkos kirim (ongkir bukan baris item). PB1 tidak mengenakan pajak pada ongkir.
- Untuk baris dengan harga termasuk PPN, `tax_included_refunded` mencatat PPN yang sudah ada di dalam harga yang diretur, proporsional terhadap unit yang kembali dan memakai tarif snapshot baris (#582), terpisah dari `tax_refunded`. Nilai ini tidak menambah `total_return_amount`: pembeli membayar harga inklusif, jadi refund tetap sebesar harga itu. Baris eksklusif, PB1, dan penjualan sebelum #576 bernilai 0; retur yang selesai sebelum #611 bernilai NULL dan tidak pernah ditulis ulang.
- Penjualan sebelum rilis (`tax_kind` null) dibaca sebagai PPN tanpa service charge, jadi hanya pajaknya yang dikembalikan (BR-2). Retur yang sudah selesai sebelum rilis tidak pernah dihitung ulang dan tetap bernilai item saja.
- Pembulatan tunai (`cash_rounding`) tidak pernah dikembalikan.

## Profit Retur

Satu retur completed menulis satu baris `profits` negatif: `−(pendapatan bersih item − HPP unit yang restock)`. Pendapatan bersih item adalah dasar refund #545 (`itemValue − discount_deducted`) dikurangi PPN yang sudah termasuk di harga (`tax_included_refunded`, #611); `transaction_details.discount_total` hanya informasi dan tidak dipakai.

- HPP hanya dibalik untuk baris dengan `restock_to_inventory`. Baris yang tidak kembali ke stok (mis. menu matang, REQ-003) tetap menanggung HPP-nya, jadi retur penuh baris itu menurunkan profit sebesar HPP-nya — kerugian bahan yang nyata.
- HPP per baris dibagi berjalan dengan `TransactionDetail::costOfUnits`: seluruh unit yang sudah direstok retur completed sebelumnya plus unit retur ini, dikurangi bagian sebelumnya. Semua retur satu baris berjumlah tepat sebesar HPP baris (tidak ada rupiah yang hilang karena pembulatan tiap retur).
- Baris lama dengan `cost_total` null memakai `product.buy_price` saat retur; baris baru dengan `cost_total = 0` tidak memakai fallback itu.
- Retur yang selesai sebelum rilis tidak dihitung ulang dan barisnya tetap seperti tercatat (#545 BR-6).
- Sisi penjualan mencatat profit neto atas diskon manual, voucher dan poin yang ditukar (#570, tergabung di #573), dan atas PPN yang sudah termasuk di harga; retur memakai dasar refund yang sama (#611).
- Retur penuh penjualan ber-PPN inklusif menyisakan profit 0, sama seperti penjualan eksklusif: PPN di dalam harga ikut kembali lewat `tax_included_refunded`. Retur yang selesai sebelum #611 tetap menyisakan minus PPN itu dan tidak dihitung ulang.

## Integrasi Data

- `sales_returns`
- `sales_return_items`
- `customer_credits`
- `transactions`
- `transaction_details`
- `profits`
- `receivables`
- `stock_mutations`

## Restock

Completing a return puts every line with restock ticked back into the sale's warehouse, in `product_warehouse.stock` and `products.stock` (`SalesReturnRestockService`).

- A plain product gets the returned quantity × conversion factor back, with one stock mutation.
- A recipe (composite) menu holds no stock: each component gets recipe quantity × returned quantity × conversion factor back, rounded to whole base units per return, with one mutation per component (warehouse stock before and after). The menu's stock is untouched. The same routine restocks a cancelled unpaid sale.
- The recipe is read at completion, not as it was at the sale.
- Returns of recipe menus completed before #486 restocked the menu itself and are not corrected (no backfill).

## Kitchen items

Completing a return (`sales-returns-complete`, web and API, in the return's own transaction) takes the returned lines off the kitchen (`KitchenItemService::cancelForReturn`). A draft touches nothing.

- A partial return lowers the kitchen item's quantity; the item is *Dibatalkan* (cancelled) only when its whole quantity is returned, and keeps its last quantity.
- A served item is a normal return and the kitchen queue is not touched.
- The kitchen row is locked before any stock row, so a return and a start tap on the same item cannot deadlock: the return wins and the tap is told "Sudah dibatalkan".
- The restock default of a line follows its kitchen status when the form opens: on for *accepted* (and served or without a kitchen item), off for *preparing* or *ready* (with a hint). The person can change it; a saved draft keeps its own choice.
- Money and stock code are unchanged: a refund for a paid sale, a lower receivable for pay later.
- A dine order becomes cancelled only when every sale line is fully returned. Returning just the dishes cancels their kitchen items, but the order still owes its plain lines, so it is served and completed as usual (BR-11, Business 2026-11-26).

## Efek Bisnis Penting

- retur completed bisa menambah stok kembali
- retur pada transaksi piutang bisa mengurangi total receivable
- overpayment dari piutang dapat berubah menjadi refund atau customer credit
- completing a return locks the sale (and its receivable) before working out the refund, so it is serialised with a payment of that sale: a payment committed first is refunded, a return completed first lowers what the payment asks. Two returns of one sale are serialised the same way: the second one checks the remaining quantity with locking reads of the completed returns, so a line is never returned (or restocked) beyond what was sold. Lock order: shift, return, customer, kitchen items, dine order, receivable, sale, the sale's completed returns, stock

## Batasan Saat Ini

- fitur ini bergantung pada migration tabel retur
- flow tukar barang tidak termasuk
- shipping cost tidak menjadi bagian nominal retur

## File Sentral

- `app/Http/Controllers/Apps/SalesReturnController.php`
- `app/Services/SalesReturnProfitService.php`
- `app/Services/SalesReturnRestockService.php`
- `resources/js/Pages/Dashboard/SalesReturns`
