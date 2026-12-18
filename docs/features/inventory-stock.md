# Inventory & Stock

Kembali ke indeks dokumentasi: `docs/README.md`

## Tujuan

Menjaga akurasi stok melalui master produk, stock opname, dan histori mutasi stok.

## Fitur Saat Ini

- CRUD produk
- initial stock saat create product
- stock tidak bisa diubah langsung dari edit product
- stock opname draft → finalized
- stock mutation list
- low stock notification
- multi-warehouse stock melalui `product_warehouse`
- batch/expiry tracking dan alokasi FEFO
- composite products / kits
- reorder point dan rekomendasi purchase order
- waste bahan baku dan menu resep (REQ-011)

## Halaman dan Route

- `dashboard/products`
- `dashboard/stock-opnames`
- `dashboard/stock-mutations`
- `dashboard/stock-waste`, `dashboard/stock-waste/create`

## Permission

- `products-access`, `products-create`, `products-edit`, `products-delete`
- `stock-opnames-access`, `stock-opnames-create`, `stock-opnames-finalize`
- `stock-mutations-access`
- `stock-waste-create`, `stock-waste-approve` (diberikan ke `manager` dan `super-admin` oleh seeder)

## Alur User

1. produk dibuat dengan initial stock
2. initial stock menghasilkan stock mutation awal
3. stock opname dibuat sebagai draft
4. produk ditambahkan ke sesi opname
5. stok fisik diisi per item
6. finalize mengubah stok produk dan membuat stock mutation adjustment

### Hitung lewat Excel (REQ-016)

- Pada sesi draft, pemilik izin `stock-opnames-create` mengunduh template `.xlsx` (semua produk gudang sesi, atau satu kategori): `ID`, `SKU`, `Nama`, `Kategori`, `Satuan`, `Stok fisik`, `Catatan`. Stok sistem tidak ada di template (hitung buta); kolom identitas terkunci, dua kolom terakhir bisa diisi. Judul Stok fisik membawa catatan sel: kosong = tidak dihitung, stok habis tulis 0.
- Unggahan membaca baris menurut `ID` produk. Sel `Stok fisik` kosong = belum dihitung dan diabaikan; `0` = stok habis. `Catatan` kosong menjaga alasan yang sudah ada.
- Satu baris salah menolak seluruh file dengan nomor baris dan penyebab; draft tidak berubah. File bukan `.xlsx`, di atas 2 MB, di atas 5.000 baris data, atau susunan kolom lain juga ditolak.
- Unggahan hanya mengisi draft (selisih dan alasan memakai aturan yang sama dengan isian manual); finalize tidak berubah dan tetap menolak selisih tanpa alasan. File tidak disimpan; satu entri audit `stock.opname.template_uploaded` dicatat.
- Rute: `GET|POST dashboard/stock-opnames/{stockOpname}/template`; kelas `StockOpnameTemplateExport`, `StockOpnameTemplateImport`.

## Waste

- Hanya bahan baku dan menu resep. Menu memotong bahan resepnya: jumlah resep x jumlah menu, dibulatkan ke satuan stok (sama seperti penjualan); bahan yang jadi 0 dilewati.
- Nilai = HPP rata-rata saat stok dipotong x jumlah. Stok yang tidak cukup ditolak.
- Sampai batas outlet (`settings.waste_approval_limit`, default Rp 100.000) status *Tercatat* dan `product_warehouse.stock` serta `products.stock` dipotong dalam satu transaksi (mutasi `stock_waste`). Di atas batas status *Menunggu persetujuan* dan stok tidak berubah. Approver lain (bukan pencatat, `stock-waste-approve`) menyetujui (stok dipotong dengan HPP saat itu, status *Tercatat*), menolak dengan alasan (*Ditolak*, stok tetap), atau membatalkan catatan *Tercatat* dengan alasan (*Dibatalkan*, stok dan HPP-nya kembali).
- Produk, gudang, atau outlet yang punya catatan waste tidak bisa dihapus.
- Setelah deploy: `php artisan migrate`, lalu `db:seed --class=PermissionSeeder` dan `--class=RoleSeeder`.

## Integrasi Data

- `products`
- `stock_opnames`
- `stock_opname_items`
- `stock_mutations`
- `product_notification_reads`
- `stock_wastes`, `stock_waste_lines`, `stock_waste_moves`

## Efek Bisnis Penting

- edit product tidak lagi menjadi jalur mutasi stok
- sales return dan stock opname dapat menambah stok kembali
- histori mutasi adalah audit trail inventory utama

## Batasan Saat Ini

- `products.stock` tetap dipelihara sebagai aggregate compatibility; stok operasional per gudang berada di `product_warehouse`
- data historis tertentu dapat memiliki `warehouse_id` nullable
- tidak semua sumber mutasi lama direpresentasikan dengan struktur pivot yang sama

## File Sentral

- `app/Http/Controllers/Apps/ProductController.php`
- `app/Http/Controllers/Apps/StockOpnameController.php`
- `app/Http/Controllers/Apps/StockMutationController.php`
- `app/Services/StockMutationService.php`
- `app/Services/StockWasteService.php`

## Selisih Opname per Bulan

`StockOpnameVarianceService` menampilkan, untuk outlet aktif, 12 bulan terakhir rata-rata nilai selisih absolut dan rata-rata item selisih dari stock opname final, dengan penanda bulan mulai pencatatan waste. Nilai memakai biaya per unit yang disimpan saat opname difinalisasi; opname lama tanpa biaya tersimpan memakai HPP rata-rata hari ini dan ditandai estimasi.
