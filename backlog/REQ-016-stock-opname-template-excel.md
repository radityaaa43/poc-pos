# REQ-016: Stock opname lewat template Excel

- **Status:** done
- **Owner:** @radityaaa43
- **Module:** module:inventory
- **Updated:** 2026-12-18

## User stories

| # | Story | Journey | AC |
|---|---|---|---|
| US-1 | Sebagai staf gudang atau kepala dapur (izin `stock-opnames-create`), saya ingin mengunduh daftar bahan yang harus dihitung dalam Excel, agar bisa menghitung di gudang tanpa layar. | J1 | AC-01, AC-02, AC-03, AC-04, AC-05 |
| US-2 | Sebagai staf yang menghitung, saya ingin mengunggah Excel berisi hasil hitung ke sesi draft, agar tidak mengetik ulang ratusan angka satu per satu. | J2 | AC-06, AC-07, AC-08, AC-09, AC-12 |
| US-3 | Sebagai staf yang mengunggah, saya ingin tahu persis baris mana yang salah dan kenapa, agar bisa memperbaiki file tanpa merusak draft. | J2 | AC-10, AC-11, AC-12 |
| US-4 | Sebagai penanggung jawab opname (izin `stock-opnames-finalize`), saya ingin melengkapi alasan selisih lalu menyelesaikan opname seperti biasa, agar stok gudang benar dan tercatat. | J3 | AC-08, AC-13 |
| US-5 | Sebagai pemilik, saya ingin setiap unggahan tercatat dan hanya orang berwenang yang bisa melakukannya, agar perubahan stok bisa ditelusuri. | J4 | AC-14, AC-15, AC-16, AC-17 |

## Context

Hari ini stock opname diisi di layar satu item demi satu: tambahkan produk ke draft, ketik stok fisik,
isi alasan bila ada selisih, lalu finalize. Untuk gudang dengan ratusan bahan baku ini lambat, dan
penghitungan fisik toh dilakukan di gudang, jauh dari layar. Pemilik meminta template Excel: unduh
daftar bahan yang perlu dihitung, isi kondisi stok tiap bahan di Excel, lalu unggah kembali ke sistem.

Fitur ini hanya mengubah **cara mengisi draft**. Finalize, mutasi stok, nilai selisih
(`StockOpnameVarianceService`) dan HPP tidak berubah.

**Kelayakan (tech lead, 2026-12-18):** layak tanpa dependency atau kolom DB baru. `maatwebsite/excel`
sudah terpasang dan dipakai untuk import/export produk dan pelanggan (`app/Imports`, `app/Exports`).
`stock_opname_items` sudah punya `system_stock`, `physical_stock` (nullable, integer ≥ 0),
`difference` dan `adjustment_reason`. Finalize sudah melewati item dengan `physical_stock` kosong dan
menolak item selisih tanpa alasan. Akses gudang memakai `ensureWarehouseAccess` yang sudah ada, dan audit
log memakai `AuditLogService`. Usulan potongan: **satu tiket** (unduh + unggah + ringkasan +
audit), sekitar 800–1500 baris termasuk tes.

**Decisions** (semua oleh pemilik, @radityaaa43, 2026-12-18, sesi grill Q1–Q22):

1. Dipakai oleh siapa saja yang punya izin `stock-opnames-create`. Tidak ada izin baru. Finalize tetap butuh `stock-opnames-finalize`. (Q1)
2. Template diunduh dan diunggah **dari dalam sesi draft** yang sudah dibuat (alur: buat draft → unduh → isi → unggah). (Q2)
3. Isi template: semua produk yang punya baris stok di gudang sesi itu (bahan baku dan retail), dengan filter kategori opsional. (Q3, Q15)
4. **Blind count:** template tidak memuat stok sistem. Selisih baru terlihat di layar setelah diunggah. (Q4)
5. Sel "Stok fisik" kosong berarti **tidak dihitung**: tidak mengubah apa pun, dan finalize melewatinya. Stok habis ditulis `0`. (Q5)
6. Unggahan **semua atau tidak sama sekali:** satu baris salah membuat seluruh file ditolak, draft tidak berubah, dan sistem menampilkan daftar galat per baris. (Q6)
7. Unggah ulang menimpa angka untuk baris yang terisi. Sel kosong tidak menghapus angka yang sudah masuk. (Q7)
8. Baris dicocokkan lewat kolom ID produk yang terkunci. Angka diisi dalam satuan dasar dan harus bilangan bulat. (Q8)
9. Hanya `.xlsx`, maksimal 2 MB dan 5.000 baris data. Judul kolom mengikuti bahasa UI saat diunduh. Unggahan dibaca menurut posisi kolom. (Q9)
10. Hanya di web. API V1 untuk mobile tidak ikut. (Q10)
11. Pemilik adalah pengambil keputusan dan sumber kebenaran REQ ini. (Q11)
12. Kolom "Catatan" opsional menjadi alasan selisih bila baris itu ternyata selisih. Item selisih tanpa catatan diberi alasan di layar. (Q12)
13. Hanya baris dengan "Stok fisik" terisi yang ditambahkan atau diperbarui di draft. Baris kosong tidak membuat item. (Q13)
14. `system_stock` item baru dicatat saat unggah. Item yang sudah ada tetap memakai angka saat item itu ditambahkan. Penjualan di antara unduh dan unggah tidak dikoreksi (risiko yang diketahui). (Q14)
15. Filter: satu dropdown kategori opsional, default "Semua kategori". (Q16)
16. Unduh ulang sudah terisi "Stok fisik" dan "Catatan" dari draft, tanpa stok sistem. (Q17)
17. Setelah unggah muncul ringkasan, dan item selisih yang belum punya alasan disorot. (Q18)
18. Sesi yang sudah final menolak unduh dan unggah. Unggahan bersamaan: yang terakhir menang per baris, tanpa penguncian tambahan. (Q19)
19. Unggahan yang berhasil dicatat di audit log. File Excel tidak disimpan di server. (Q20)
20. Diproses langsung, tanpa antrean, dengan target kinerja di bagian NFR. (Q21)
21. Metrik keberhasilan: durasi opname dan adopsi unggahan. (Q22)

## Process

**As-is.**
1. Staf membuat sesi draft untuk satu gudang.
2. Staf mencari dan menambahkan produk satu per satu. `system_stock` tercatat saat ditambahkan.
3. Staf menghitung di gudang (sering di kertas), lalu kembali ke layar dan mengetik stok fisik per item, plus alasan bila selisih.
4. Penanggung jawab menekan Finalize.

Masalahnya: ratusan bahan berarti ratusan pencarian dan ketikan. Angka di kertas diketik ulang
(rawan salah ketik). Stok sistem terlihat di layar sehingga petugas cenderung menyalinnya.

**To-be.**
1. Staf membuat sesi draft (tidak berubah).
2. Staf memilih kategori (opsional) dan menekan **Unduh template**. File `.xlsx` berisi semua produk gudang itu, tanpa stok sistem.
3. Staf menghitung dan mengisi "Stok fisik" (dan "Catatan" bila perlu) di Excel. Pengisian bisa bertahap per kategori atau rak.
4. Staf menekan **Unggah hasil hitung** dan memilih file. Bila ada galat, seluruh file ditolak dengan daftar baris yang salah. Staf memperbaiki lalu mengunggah ulang.
5. Bila berhasil, sistem menampilkan ringkasan dan menyorot item selisih yang belum punya alasan.
6. Penanggung jawab melengkapi alasan di layar lalu Finalize (tidak berubah).

## User journey and flow

### Journeys per role

**J1. Mengunduh template** (staf gudang / kepala dapur, saat akan mulai menghitung)

| # | Step | Actor | What they see or do | AC | Weak point |
|---|---|---|---|---|---|
| 1 | Buka sesi draft | Staf | Halaman draft menampilkan tombol **Unduh template** dan **Unggah hasil hitung**, serta dropdown kategori | AC-01, AC-15 | Tanpa izin `stock-opnames-create`, tombol tidak tampil |
| 2 | Pilih kategori (opsional) | Staf | Dropdown default "Semua kategori" | AC-02 | — |
| 3 | Unduh | Staf | File `.xlsx` terunduh: kolom ID, SKU, Nama, Kategori, Satuan, Stok fisik, Catatan; tanpa stok sistem | AC-01, AC-04 | Gudang dengan 0 produk memberi file berisi judul saja |
| 4 | Unduh ulang setelah ada unggahan | Staf | Kolom Stok fisik dan Catatan sudah terisi angka draft | AC-03 | — |
| 5 | Sesi sudah final | Staf | Tombol tidak tampil; akses langsung ke URL ditolak dengan pesan | AC-14 | — |

**J2. Menghitung dan mengunggah** (staf yang menghitung, setelah menghitung di gudang)

| # | Step | Actor | What they see or do | AC | Weak point |
|---|---|---|---|---|---|
| 1 | Isi Excel | Staf | Mengisi Stok fisik (bilangan bulat, satuan dasar). Sel kosong = tidak dihitung; habis = `0` | AC-06 | Petugas mengosongkan sel padahal stok habis: item tidak dikoreksi |
| 2 | Unggah file valid | Staf | Ringkasan: *X item diisi, Y item baru ditambahkan, Z item selisih belum punya alasan* | AC-06, AC-07, AC-08 | Penjualan sejak `system_stock` tercatat membuat selisih meleset (R1) |
| 3 | Unggah file dengan baris salah | Staf | Seluruh file ditolak; daftar galat per baris (nomor baris + penyebab); draft tidak berubah | AC-10 | — |
| 4 | Unggah file bukan template / terlalu besar / kosong | Staf | Ditolak dengan pesan tingkat file | AC-11 | — |
| 5 | Produk diganti nama atau dihapus setelah unduh | Staf | Nama baru: tetap cocok lewat ID. Dihapus atau keluar dari gudang: baris itu galat | AC-12 | — |
| 6 | Unggah ulang (bertahap atau koreksi) | Staf | Baris terisi menimpa; sel kosong tidak menghapus; file yang sama dua kali memberi hasil yang sama | AC-09 | — |
| 7 | Koneksi putus saat unggah | Staf | Unggahan gagal; draft tidak berubah; staf mengunggah ulang | AC-10 | — |

**J3. Melengkapi alasan dan finalize** (penanggung jawab opname, setelah unggah)

| # | Step | Actor | What they see or do | AC | Weak point |
|---|---|---|---|---|---|
| 1 | Lihat draft | Penanggung jawab | Item selisih tanpa alasan disorot | AC-08 | — |
| 2 | Isi alasan di layar | Penanggung jawab | Sama seperti sekarang (edit item) | AC-13 | — |
| 3 | Finalize | Penanggung jawab | Sama seperti sekarang; item kosong dilewati; item selisih tanpa alasan menolak finalize | AC-13 | — |

**J4. Kontrol dan jejak** (pemilik, kapan saja)

| # | Step | Actor | What they see or do | AC | Weak point |
|---|---|---|---|---|---|
| 1 | User tanpa izin mencoba unduh/unggah | Sistem | Tombol tidak tampil; server menolak 403 | AC-15 | — |
| 2 | User tanpa akses gudang sesi | Sistem | Server menolak 403 | AC-15 | — |
| 3 | Dua orang mengunggah ke draft yang sama | Sistem | Yang terakhir menang per baris | AC-16 | Satu orang menimpa hitungan orang lain tanpa sadar (R3) |
| 4 | Lihat audit log | Pemilik | Entri per unggahan: siapa, sesi, nama file, jumlah baris terisi, jumlah item baru | AC-17 | — |

### Flow

```mermaid
flowchart TD
    A[Sesi draft dibuat] --> B[Pilih kategori opsional]
    B --> C[Unduh template .xlsx tanpa stok sistem]
    C --> D[Hitung di gudang, isi Stok fisik dan Catatan]
    D --> E[Unggah file]
    E --> F{File valid? tipe, ukuran, struktur, ada baris terisi}
    F -->|tidak| G[Tolak dengan pesan tingkat file, draft tidak berubah]
    G --> D
    F -->|ya| H{Semua baris valid?}
    H -->|tidak| I[Tolak seluruh file, daftar galat per baris]
    I --> D
    H -->|ya| J[Perbarui item yang ada, tambah item baru, abaikan baris kosong]
    J --> K[Catat audit log, tampilkan ringkasan]
    K --> L{Masih ada yang perlu dihitung?}
    L -->|ya| D
    L -->|tidak| M{Item selisih tanpa alasan?}
    M -->|ya| N[Isi alasan di layar]
    N --> M
    M -->|tidak| O[Finalize, alur yang sudah ada]
```

### States

Status sesi tidak berubah oleh unggahan: unggah hanya diizinkan saat `draft`.

```mermaid
stateDiagram-v2
    [*] --> draft: buat sesi
    draft --> draft: unggah Excel / edit item manual
    draft --> finalized: Finalize (izin stock-opnames-finalize)
    finalized --> [*]
```

Item dalam draft:

```mermaid
stateDiagram-v2
    [*] --> BelumDihitung: ditambah manual (physical_stock kosong)
    [*] --> Terhitung: baris terisi di unggahan (item baru)
    BelumDihitung --> Terhitung: unggahan atau edit mengisi stok fisik
    Terhitung --> Terhitung: unggah ulang / edit menimpa
    Terhitung --> SelisihTanpaAlasan: selisih != 0 dan alasan kosong
    SelisihTanpaAlasan --> Terhitung: alasan diisi (Catatan atau layar)
    BelumDihitung --> [*]: finalize melewati
    Terhitung --> [*]: finalize menyetel stok gudang
```

## Stakeholders

| Party | Role in the flow | What they care about | What they decide |
|---|---|---|---|
| Pemilik (@radityaaa43) | Pengambil keputusan REQ; membaca audit log | Stok benar, perubahan bisa ditelusuri, opname lebih cepat | Isi REQ ini dan perubahannya |
| Staf gudang / kepala dapur (`stock-opnames-create`) | Mengunduh, menghitung, mengunggah | Cepat, tidak mengetik ulang, galat jelas | — |
| Penanggung jawab opname (`stock-opnames-finalize`) | Melengkapi alasan, finalize | Selisih masuk akal sebelum stok diubah | Kapan sesi final |
| Admin toko | Memberi izin ke role | Izin bisa diatur per toko | Role mana yang memegang izin |

## Acceptance criteria

### Mengunduh template

- **AC-01:** Given sesi opname berstatus draft untuk gudang G dan user dengan izin `stock-opnames-create` serta akses ke G, when ia menekan **Unduh template** tanpa memilih kategori, then file `.xlsx` terunduh dengan satu baris per produk yang punya baris stok di G (`product_warehouse`), urut kategori lalu nama, dengan kolom berurutan: ID produk, SKU, Nama, Kategori, Satuan (satuan dasar), Stok fisik, Catatan, dan **tanpa** stok sistem maupun selisih.
- **AC-02:** Given dropdown kategori diisi kategori K, when template diunduh, then file hanya memuat produk G yang berkategori K.
- **AC-03:** Given draft sudah punya item dengan `physical_stock` dan/atau `adjustment_reason`, when template diunduh, then baris produk itu sudah terisi Stok fisik dan Catatan dari draft, dan stok sistem tetap tidak dimuat.
- **AC-04:** Given template diunduh, then kolom ID sampai Satuan terkunci (proteksi sheet, kolom Stok fisik dan Catatan bisa diisi), judul kolom memakai bahasa UI user saat itu (Indonesia/Inggris), dan nama file memuat nomor sesi dan nama gudang.
- **AC-05:** Given nama produk, SKU atau kategori diawali `=`, `+`, `-` atau `@`, when template diunduh, then nilai itu ditulis sebagai teks dan tidak dieksekusi sebagai formula saat dibuka di Excel.

### Mengunggah hasil hitung

- **AC-06:** Given file template valid dengan sebagian baris berisi Stok fisik, when diunggah ke draft, then dalam satu transaksi: item yang sudah ada mendapat `physical_stock` baru dan `difference` dihitung ulang terhadap `system_stock`-nya yang lama; produk yang belum ada menjadi item baru dengan `system_stock` = stok gudang saat unggah; baris dengan Stok fisik kosong tidak membuat atau mengubah item; status sesi tetap draft.
- **AC-07:** Given baris berisi Catatan, when diunggah, then Catatan disimpan sebagai `adjustment_reason` bila `difference` ≠ 0, dan diabaikan bila `difference` = 0 (alasan dikosongkan, sama seperti edit manual). Catatan kosong tidak menghapus alasan yang sudah ada pada item yang masih selisih.
- **AC-08:** Given unggahan berhasil, then user melihat ringkasan *"X item diisi, Y item baru ditambahkan, Z item selisih belum punya alasan"*, dan daftar item di draft menyorot item selisih tanpa alasan.
- **AC-09:** Given draft sudah terisi dari unggahan sebelumnya, when file lain diunggah, then baris yang terisi menimpa `physical_stock` (dan alasan sesuai AC-07), sedangkan sel kosong tidak menghapus angka yang sudah ada. Given file yang sama diunggah dua kali, then hasil draft sama dengan setelah unggahan pertama dan unggahan kedua melaporkan 0 item baru.
- **AC-10:** Given file berisi satu atau lebih baris salah, when diunggah, then seluruh file ditolak, draft tidak berubah sedikit pun, dan user melihat daftar galat dengan nomor baris Excel dan penyebabnya: ID produk tidak dikenal; produk tidak ada di gudang sesi; ID ganda dalam file; Stok fisik bukan bilangan bulat ≥ 0 (desimal, negatif, teks); Catatan lebih dari 255 karakter. Bila koneksi atau server gagal di tengah proses, draft juga tidak berubah.
- **AC-11:** Given file bukan `.xlsx`, lebih dari 2 MB, lebih dari 5.000 baris data, susunan kolomnya tidak sesuai template, atau tidak ada satu pun baris dengan Stok fisik terisi, when diunggah, then file ditolak dengan pesan tingkat file yang menyebut penyebabnya, dan draft tidak berubah.
- **AC-12:** Given produk diganti nama setelah template diunduh, when file diunggah, then baris tetap dicocokkan lewat ID (kolom Nama diabaikan). Given produk dihapus atau dikeluarkan dari gudang setelah template diunduh, then baris itu menjadi galat sesuai AC-10.

### Finalize

- **AC-13:** Given draft diisi lewat unggahan, when Finalize ditekan, then perilakunya sama dengan draft yang diisi manual: item dengan `physical_stock` kosong dilewati, item selisih tanpa alasan menolak finalize dengan pesan yang sudah ada, dan stok gudang serta `products.stock` disetel ke stok fisik dengan mutasi opname.

### Status, izin, bersamaan, audit

- **AC-14:** Given sesi berstatus finalized, then tombol Unduh template dan Unggah hasil hitung tidak tampil, dan permintaan langsung ke server ditolak dengan pesan *"Sesi stock opname sudah final."* tanpa mengubah data. Given sesi di-finalize oleh orang lain saat unggahan berjalan, then hanya satu yang berhasil: unggahan yang datang setelah finalize ditolak dengan pesan yang sama.
- **AC-15:** Given user tanpa izin `stock-opnames-create`, then kedua tombol tidak tampil dan server menolak unduh dan unggah dengan 403. Given user tanpa akses ke gudang sesi, then server menolak dengan 403.
- **AC-16:** Given dua user mengunggah ke draft yang sama, then setiap unggahan diterapkan utuh dalam transaksinya sendiri dan unggahan yang terakhir selesai menang untuk baris yang sama-sama terisi, tanpa penguncian sesi tambahan.
- **AC-17:** Given unggahan berhasil, then audit log mencatat satu entri: user, sesi, gudang, nama file, jumlah baris terisi, dan jumlah item baru. Unggahan yang ditolak tidak dicatat. File Excel tidak disimpan di server.

### Rilis, bahasa, aksesibilitas

- **AC-18:** Given sesi draft yang sudah ada sebelum rilis, then unduh dan unggah langsung bisa dipakai pada sesi itu, dan sesi finalized lama tidak berubah. Tidak ada migrasi data.
- **AC-19:** Semua teks baru (tombol, label dropdown, judul kolom template, ringkasan, pesan galat) tersedia dalam bahasa Indonesia dan Inggris. Input file punya label yang terbaca screen reader, dan daftar galat diumumkan sebagai pesan galat (bukan hanya warna).

**Edge cases:**

- Offline (POS): n/a — opname bukan transaksi POS. Penghitungan di Excel memang offline; unggahan yang putus tidak mengubah draft (AC-10).
- Split payment; gagal atau kedaluwarsa bayar; pembatalan sebelum bayar; refund setelah bayar; uang di layar: n/a — tidak ada uang yang berpindah.
- Stok kurang: n/a — opname menyetel stok absolut, tidak mengurangi.
- Tutup shift dengan pekerjaan terbuka: n/a — draft opname tidak terikat shift kasir.
- Izin ditolak (UI dan server): AC-15.
- Dua user bersamaan: AC-14, AC-16.
- Data lama saat rilis: AC-18.
- Kejadian datang terlambat atau dua kali (klik dobel, unggah ulang): AC-09.
- Master data dihapus atau diganti nama saat dipakai: AC-12.
- Aksi yang sama dari kanal lain: edit manual di web berjalan berdampingan, terakhir menang (AC-16). API V1 di luar cakupan.
- Yang dilihat outlet lain: template hanya memuat produk gudang sesi, dan akses gudang dicek (AC-01, AC-10, AC-15).
- Teks baru id/en: AC-19.
- Tempat field baru tampil: tidak ada field baru di struk, invoice, dapur atau laporan. Yang baru hanya file template, ringkasan unggah, dan entri audit log (AC-17), tanpa data pribadi.

## Business rules

- **Money:** n/a — tidak ada uang. Nilai selisih opname tetap dihitung oleh alur yang sudah ada saat finalize.
- **Stock:** unggahan **tidak** mengubah stok gudang; hanya mengisi draft. Stok berubah saat Finalize, di gudang sesi, dengan `lockForUpdate` dan mutasi opname (alur yang sudah ada). Sel kosong berarti tidak dihitung, bukan nol.
- **Permissions:** unduh dan unggah butuh `stock-opnames-create` dan akses ke gudang sesi; finalize butuh `stock-opnames-finalize`. Izin diberikan per role dan bisa diatur per toko.
- **Settings:** n/a — tidak ada pengaturan baru.

## Non-functional requirements

- **Speed:** unggah 5.000 baris selesai di bawah 10 detik; unduh template 5.000 produk di bawah 5 detik; halaman draft tetap bisa dipakai dengan 1.000 item. Diproses langsung, tanpa antrean.
- **Reliability:** unggahan diterapkan dalam satu transaksi DB; gagal di mana pun berarti draft tidak berubah.
- **Security:** izin dan akses gudang dicek di server untuk unduh dan unggah. Tipe file, ukuran dan jumlah baris divalidasi di server. Proteksi sheet hanya bantuan, bukan keamanan: server memvalidasi setiap baris. Nilai teks di template di-escape dari formula (AC-05). File unggahan tidak disimpan.
- **Audit:** satu entri audit log per unggahan berhasil (AC-17). Finalize tetap tercatat seperti sekarang.
- **Language and accessibility:** Indonesia dan Inggris; input file berlabel; galat terbaca screen reader (AC-19).

## Data and integrations

- **Data:** tidak ada tabel atau kolom baru. Template dibaca dari `product_warehouse` (gudang sesi), `products` (ID, SKU, nama), `categories`, dan satuan dasar (`product_units.is_base`). Unggahan menulis `stock_opname_items.physical_stock`, `difference`, `adjustment_reason`, dan untuk item baru `system_stock` dari `product_warehouse.stock` saat unggah. Audit log: aksi baru untuk unggah template opname.
- **Integrations:** none new. Memakai `maatwebsite/excel` yang sudah terpasang.

## Success metrics

- **Durasi opname:** median `finalized_at − created_at` sesi opname final per outlet; 3 bulan sebelum rilis vs 3 bulan sesudah; sumber `stock_opnames`; zona waktu WIB. Target: turun (baseline diukur saat rilis).
- **Adopsi unggahan:** persentase sesi opname final yang punya minimal satu entri audit log unggah template; per bulan per outlet; sumber `stock_opnames` + `audit_logs`; WIB. Baseline 0%.

## Out of scope

- Unduh dan unggah lewat API V1 / aplikasi mobile.
- Opname dalam satuan beli dan angka desimal (tetap satuan dasar, bilangan bulat; lihat REQ-002 Out of scope).
- Membekukan penjualan atau mengoreksi selisih karena penjualan selama penghitungan.
- Membuat sesi baru langsung dari unggahan (sesi tetap dibuat di layar dulu).
- Format selain `.xlsx` (CSV, `.xls`, Google Sheets langsung).
- Menyimpan file unggahan atau riwayat versi file.
- Memecah template per rak atau lokasi (filter hanya kategori).
- Penguncian draft per orang saat menghitung.

## Risks and assumptions

| Risk | Impact | Mitigation |
|---|---|---|
| R1. Penjualan terjadi di antara pencatatan `system_stock` dan finalize | Selisih dan stok akhir meleset sebesar penjualan itu | Saran operasional: opname di luar jam jual. Membekukan penjualan di luar cakupan |
| R2. Petugas mengosongkan sel padahal stok habis | Item tidak dikoreksi ke 0 | Teks bantuan di template dan layar: "kosong = tidak dihitung, habis tulis 0" |
| R3. Dua petugas mengunggah baris yang sama | Hitungan satu orang tertimpa tanpa sadar | Ringkasan per unggahan dan audit log memperlihatkan siapa mengunggah apa. Saran: bagi per kategori |
| R4. Petugas menyunting kolom terkunci (membuka proteksi sheet) | ID salah mengarah ke produk lain | Server memvalidasi ID terhadap gudang sesi; ID ganda atau tak dikenal menolak file |

- [assumption, dikonfirmasi pemilik 2026-12-18] Nilai bilangan bulat yang disimpan Excel sebagai teks (`"12"`) atau sebagai `12.0` diterima sebagai 12; `12.5` atau `12,5` ditolak.
- [assumption, dikonfirmasi pemilik 2026-12-18] Baris yang seluruh selnya kosong (termasuk ID) di akhir file diabaikan dan tidak dihitung dalam batas 5.000 baris.

## Open questions

Tidak ada. Q1–Q22 dijawab pemilik pada 2026-12-18.

## Delivered by

- #782, PR #783 — REQ ini.
- #784, PR #785 — template unduh dan unggah (AC-01 sampai AC-19, BR-1 sampai BR-4), merged 2026-12-18.
