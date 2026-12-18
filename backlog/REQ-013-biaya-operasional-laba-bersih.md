# REQ-013: Biaya operasional dan laba bersih

- **Status:** done
- **Owner:** @radityaaa43
- **Module:** module:reports
- **Updated:** 2026-12-18

## User stories

| # | Story | Journey | AC |
|---|---|---|---|
| US-1 | Sebagai **manajer outlet**, saya ingin mencatat pengeluaran harian di luar bahan baku (listrik, gas, kebersihan, perbaikan), agar biaya yang saya bayar tidak hilang dari hitungan laba. | J1 | AC-01, AC-02, AC-03, AC-06, AC-08 |
| US-2 | Sebagai **manajer outlet**, saya ingin membatalkan catatan biaya yang salah dengan alasan, agar angka tetap benar tanpa menghapus jejaknya. | J2 | AC-04, AC-05, AC-09 |
| US-3 | Sebagai **pemilik**, saya ingin mengisi biaya tetap bulanan (sewa, cicilan, internet) sekali, agar tiap laporan laba otomatis memuat bagian harinya. | J3 | AC-10, AC-11, AC-12, AC-13, AC-14, AC-15, AC-16, AC-17 |
| US-4 | Sebagai **pemilik**, saya ingin mengatur tarif biaya per metode bayar per outlet (misalnya QRIS 0,7%), agar biaya yang dipotong penyedia pembayaran ikut terhitung. | J4 | AC-18, AC-19, AC-20, AC-21, AC-22, AC-23, AC-24, AC-25, AC-26 |
| US-5 | Sebagai **pemilik**, saya ingin melihat **Laba bersih** di laporan laba, agar tahu untung sebenarnya setelah waste dan semua biaya. | J5 | AC-07, AC-27, AC-28, AC-29, AC-30, AC-31 |
| US-6 | Sebagai **kasir**, saya tidak ingin biaya dan laba terlihat di layar saya, agar data keuangan outlet hanya dilihat orang yang berhak. | J1, J5 | AC-08, AC-16, AC-25, AC-31 |

## Context

Hari ini laporan laba (`app/Http/Controllers/Reports/ProfitReportController.php:85-94`) berhenti di **Profit setelah waste**: profit penjualan (harga jual dikurangi HPP yang terkunci) dikurangi Biaya waste. Sewa, listrik, gas, perbaikan, dan potongan penyedia pembayaran tidak tercatat di mana pun: `git grep -i expense` pada `app`, `routes`, dan halaman Inertia tidak menemukan apa-apa, dan tidak ada konsep tarif biaya pembayaran. Pemilik menghitung laba bersih di buku tulis atau spreadsheet terpisah, sehingga angka di aplikasi terlihat lebih bagus dari kenyataan dan keputusan harga atau menu memakai margin yang terlalu tinggi.

Yang sudah ada dan dipakai ulang: pengaturan per outlet (`app/Models/Setting.php:45` `getForOutlet`, pola batas waste di `app/Services/StockWasteService.php:25,104`), cakupan outlet pengguna (`app/Services/OutletAccessService.php:63,92,105`), audit log (`app/Services/AuditLogService.php:14`), pola izin per langkah (`database/seeders/PermissionSeeder.php:106-107`, `database/seeders/RoleSeeder.php:60-61`), pola halaman catat, batalkan dengan alasan, dan laporan dari REQ-011 (`routes/web/inventory.php:58-63`, `routes/web/reports.php:26`), dan laporan laba yang juga dipakai API (`app/Http/Controllers/Api/V1/ProfitReportController.php:18` memanggil `reportData`). Kas laci kasir sudah punya "kas keluar" sendiri (`app/Models/ShiftCashMovement.php`, `TYPE_OUT`), yang **tidak** disentuh di sini.

REQ ini sengaja dipecah menjadi tiga sumber biaya yang berdiri sendiri (tabel, halaman, izin, dan baris laporan masing-masing) supaya tiap tiket bisa dibangun dari `main` tanpa menunggu yang lain.

**Decisions** (each dated, with who decided):

1. **Laba bersih = Profit setelah waste − Biaya harian − Biaya tetap − Biaya transaksi pembayaran.** Profit setelah waste tetap angka yang ada hari ini; REQ ini hanya menambah baris di bawahnya. Label di layar: "Laba bersih (sebelum pajak penghasilan)". (Business/PM, didelegasikan pemilik, 2026-12-01)
2. **Tiga sumber biaya, bukan satu daftar.** Biaya harian (dicatat saat dibayar), Biaya tetap (nominal bulanan, dibagi per hari di laporan), Biaya transaksi pembayaran (dihitung otomatis dari tarif dan pembayaran yang lunas). Alasan: cara mencatat, siapa yang boleh, dan kapan terhitung berbeda. Ditolak: satu tabel "biaya" dengan jenis, karena izin dan aturan periode jadi bercampur. (Business/PM, 2026-12-01)
3. **Kategori biaya harian adalah daftar tetap delapan:** Listrik dan air, Gas dan bahan bakar, Kebersihan, Perawatan dan perbaikan, Transport, Kemasan dan perlengkapan, Pemasaran, Lainnya. Nama di layar mengikuti bahasa (Indonesia atau English). Kategori buatan pemilik di luar cakupan. (Business/PM, 2026-12-01; usulan default Q1)
4. **Biaya dicatat per outlet** dan tidak pernah memotong stok, kas laci, atau shift kasir. Layar pencatatan menulis: "Biaya ini tidak mengubah kas laci kasir." (Business/PM, 2026-12-01)
5. **Catatan biaya harian tidak bisa diedit atau dihapus.** Koreksi = **Batalkan** dengan alasan wajib, lalu catat ulang. Pembatalan membalik biaya di **periode pembatalan** (tanggal WIB saat dibatalkan), bukan di tanggal biaya aslinya, sehingga bulan yang sudah dibaca pemilik tidak berubah. Alasan: sama dengan waste (REQ-011 keputusan 9). (Business/PM, 2026-12-01)
6. **Tanggal biaya harian tidak boleh di masa depan dan tidak boleh lebih tua dari tanggal 1 bulan lalu (WIB).** Alasan: membatasi cerita ulang laba yang sudah ditutup. (Business/PM, 2026-12-01; usulan default Q4)
7. **Biaya tetap dihitung per hari di laporan:** bulan penuh memuat nominal bulanan utuh; periode sebagian memuat selisih dua angka kumulatif per biaya per bulan: pembulatan setengah ke atas (nominal × hari sampai akhir rentang ÷ hari dalam bulan) dikurangi pembulatan setengah ke atas (nominal × hari sebelum awal rentang ÷ hari dalam bulan), sehingga hari-hari satu bulan selalu berjumlah tepat nominal bulanan. (Business/PM, 2026-12-01; kumulatif disatukan 2026-12-01, cek plan #675 Q1)
8. **Biaya tetap berubah ke depan saja:** "Ubah nominal mulai bulan X" mengakhiri baris lama dan membuat baris baru dalam satu transaksi; bulan yang sudah lewat tidak berubah. "Akhiri" hanya untuk bulan berjalan atau setelahnya dan hanya memajukan bulan akhir, tidak pernah memundurkannya ke bulan yang lebih lambat (sewa yang diperpanjang dicatat sebagai biaya tetap baru dari bulan mulainya; cek plan #675 Q7); "Batalkan" (alasan wajib) hanya selama bulan awalnya belum lewat. (Business/PM, 2026-12-01)
9. **Tarif biaya pembayaran berlaku ke depan saja.** Satu baris tarif per outlet dan metode bayar: persen (0-100, dua desimal) dan biaya tetap per pembayaran (rupiah, default 0), dengan tanggal **berlaku mulai** (hari ini atau lebih). Baris lama tidak diubah; tarif yang dipakai untuk sebuah pembayaran adalah baris terbaru yang berlaku pada **tanggal uang diterima**, dan biayanya masuk periode laporan tanggal itu juga (pada penjualan yang lunas di kasir, tanggal itu sama dengan tanggal penjualan). Pembayaran sebelum tarif pertama tidak kena biaya. Beberapa baris dengan tanggal berlaku sama: yang tersimpan paling akhir berlaku. Tarif yang berlaku hari ini juga dipakai untuk pembayaran hari ini yang sudah masuk; layar tarif menulis "Tarif yang berlaku hari ini juga dipakai untuk pembayaran hari ini yang sudah masuk" / "A rate effective today also applies to today's earlier payments" (cek plan #676 Q9, Q10). (Disatukan 2026-12-01, peer review #672.) (Business/PM, 2026-12-01)
10. **Biaya transaksi dihitung per uang yang diterima lewat sebuah metode, di semua jalur bayar:** penjualan satu metode (yang hari ini tidak punya baris tender, hanya `payment_method` dan status lunas), setiap tender lunas pada penjualan split, setiap bagian tagihan meja yang lunas (`bill_payments`), dan pelunasan piutang atau tagihan Bayar Belakangan. Transfer yang diterima kurang (#646) kena biaya atas jumlah yang diterima. Biaya per pembayaran: pembulatan (jumlah × persen) setengah ke atas ke rupiah penuh, ditambah biaya tetap. Pelunasan piutang dihitung pada tanggal bayar yang diketik pengguna; tanggal di masa depan baru terhitung pada harinya (cek plan #676 Q11). Pembayaran gateway ganda yang ditandai untuk dikembalikan manual tidak dihitung (cek plan #676 Q3). Metode bayar yang tidak bisa diberi tarif (mis. jenis pembayaran gateway seperti `gopay`, atau metode piutang yang diketik bebas) tidak kena biaya dan tampil sebagai satu baris "Metode lain" / "Other methods" (cek plan #676 Q4). Pembayaran sebagian, gagal, kedaluwarsa, atau menunggu tidak kena biaya. **Retur atau pembatalan setelah bayar tidak mengembalikan biaya**, karena penyedia pembayaran biasanya tidak mengembalikannya. (Business/PM, 2026-12-01; usulan default Q2)
11. **Kas keluar kasir tidak otomatis menjadi biaya harian.** Pengeluaran tunai dari laci tetap tercatat di shift; manajer yang ingin memasukkannya ke laba mencatat biaya harian sendiri. Risiko hitung ganda dicatat di Risks. (Business/PM, 2026-12-01; usulan default Q3)
12. **Izin baru per langkah, bukan per peran tetap:** `expenses-record` (mencatat dan melihat daftar biaya harian), `expenses-void` (membatalkan; daftar biaya harian terbuka untuk pemegang `expenses-record` atau `expenses-void`, cek plan #674 Q-H), `fixed-costs-manage` (melihat dan mengelola biaya tetap), `payment-fees-manage` (melihat dan mengubah tarif). Saat rilis `fixed-costs-manage` dan `payment-fees-manage` hanya diberikan ke super-admin, karena sewa, gaji, dan tarif sensitif; toko memberikannya ke peran lain lewat editor peran (cek plan #675 Q2, #676 Q8). Melihat baris biaya dan Laba bersih di laporan laba tetap lewat `profits-access` yang ada. Setiap toko mengatur siapa memegang izin lewat peran. (Business/PM, 2026-12-01)
13. **Laba bersih disembunyikan bila angkanya akan salah:** filter faktur, kasir, pelanggan, atau gudang yang terisi menyembunyikan baris Biaya harian, Biaya tetap, Biaya transaksi pembayaran, dan Laba bersih (biaya itu milik outlet, bukan milik penjualan yang tersaring), sehingga setiap baris biaya selalu berarti seluruh periode outlet. Ditolak: Biaya transaksi tetap tampil untuk penjualan yang tersaring (keputusan awal; diganti saat cek plan #676). (Business/PM, 2026-12-01)

## Process

**As-is.** Pemilik atau manajer membayar listrik, gas, sewa, dan perbaikan di luar aplikasi. Biaya penyedia pembayaran terpotong diam-diam dari pencairan QRIS atau transfer. Laporan laba menunjukkan Profit setelah waste, jadi pemilik membandingkannya dengan catatan sendiri, sering terlambat, dan angka laba di aplikasi lebih besar dari uang yang benar-benar tersisa.

**To-be.** Manajer mencatat biaya harian dalam beberapa ketukan. Pemilik mengisi biaya tetap dan tarif biaya pembayaran sekali per outlet. Laporan laba menampilkan tiga baris biaya terpisah dan **Laba bersih** untuk outlet dan periode yang dipilih, dengan penjelasan baris mana yang kosong karena belum diisi.

## User journey and flow

### Journeys per role

**J1. Mencatat biaya harian** (manajer atau staf dengan `expenses-record`, kapan saja)

| # | Step | Actor | What they see or do | AC | Weak point |
|---|---|---|---|---|---|
| 1 | Buka **Biaya harian**, pilih outlet | Manajer | Daftar bulan ini dengan total; pilihan outlet hanya yang bisa diakses | AC-06 | Pengguna tanpa izin: menu tidak tampil, server 403 (AC-08) |
| 2 | Isi tanggal, kategori, jumlah, catatan opsional | Manajer | Teks "Biaya ini tidak mengubah kas laci kasir." | AC-01 | Tanggal masa depan atau terlalu lama, jumlah 0: ditolak dengan pesan (AC-02) |
| 3 | Simpan | Manajer | Baris baru status **Tercatat**, total bulan naik | AC-01 | Ketuk dua kali: satu catatan (AC-03) |
| 4 | Lihat total | Manajer | Total bulan = semua catatan bertanggal di bulan itu (apa pun statusnya) dikurangi catatan yang dibatalkan di bulan itu | AC-06 | — |

**J2. Membatalkan biaya harian** (pemegang `expenses-void`)

| # | Step | Actor | What they see or do | AC | Weak point |
|---|---|---|---|---|---|
| 1 | Buka catatan, pilih **Batalkan** | Manajer | Kolom alasan wajib | AC-04 | Alasan kosong: ditolak |
| 2 | Konfirmasi | Manajer | Status **Dibatalkan**, siapa dan kapan; biaya terbalik di periode pembatalan | AC-04 | Catatan sudah dibatalkan orang lain: melihat status terbaru, tidak ada pembalikan kedua (AC-05) |
| 3 | Catat ulang yang benar | Manajer | Kembali ke J1 langkah 2 | AC-01 | Catatan tidak bisa diedit atau dihapus |

**J3. Mengelola biaya tetap** (pemegang `fixed-costs-manage`, saat awal dan saat nominal berubah)

| # | Step | Actor | What they see or do | AC | Weak point |
|---|---|---|---|---|---|
| 1 | Buka **Biaya tetap**, tambah | Pemilik | Nama, outlet, nominal per bulan, bulan mulai, bulan akhir opsional | AC-10 | Bulan mulai lebih tua dari bulan lalu, akhir sebelum mulai, nominal 0: ditolak (AC-11) |
| 2 | Lihat dampak di laporan | Pemilik | Laporan laba memuat bagian per hari | AC-12 | Periode terbuka: lihat aturan di AC-27/AC-30 |
| 3 | **Ubah nominal mulai bulan X** | Pemilik | Baris lama berakhir bulan sebelumnya, baris baru mulai bulan X | AC-13 | Gagal di tengah: tidak ada baris setengah jadi (satu transaksi) |
| 4 | **Akhiri** atau **Batalkan** | Pemilik | Akhiri: sampai bulan yang dipilih. Batalkan: hanya bila bulan awalnya belum lewat | AC-14, AC-15 | Batalkan baris yang sudah berjalan: ditolak dengan petunjuk memakai Akhiri |
| 5 | Tanpa izin | Manajer | Menu tidak tampil, server 403 | AC-16 | — |

**J4. Mengatur tarif biaya pembayaran** (pemegang `payment-fees-manage`)

| # | Step | Actor | What they see or do | AC | Weak point |
|---|---|---|---|---|---|
| 1 | Buka **Biaya pembayaran**, pilih outlet | Pemilik | Satu kartu per metode bayar (tunai, transfer, QRIS, Midtrans, Xendit) dengan tarif berlaku dan riwayat | AC-18 | Tarif belum ada: kartu bertuliskan "Belum diatur", tidak ada biaya |
| 2 | Isi persen, biaya tetap, berlaku mulai | Pemilik | Contoh hitung langsung: "Rp 100.000 → biaya Rp 700" | AC-18 | Persen di luar 0-100, tanggal sudah lewat, metode tidak dikenal: ditolak (AC-19) |
| 3 | Simpan | Pemilik | Baris baru; baris lama tetap di riwayat | AC-18 | Penjualan lama tidak berubah |
| 4 | Tanpa izin | Manajer | Menu tidak tampil, server 403 | AC-25 | — |

**J5. Membaca laba bersih** (pemilik dengan `profits-access`)

| # | Step | Actor | What they see or do | AC | Weak point |
|---|---|---|---|---|---|
| 1 | Buka Laporan Laba, pilih outlet dan periode | Pemilik | Kartu: Profit setelah waste, Biaya harian, Biaya tetap, Biaya transaksi pembayaran, **Laba bersih** | AC-07, AC-12, AC-24, AC-27 | Filter faktur, kasir, pelanggan, atau gudang: tiga baris dan Laba bersih disembunyikan dengan penjelasan (AC-28) |
| 2 | Rincian biaya transaksi | Pemilik | Per metode bayar: jumlah pembayaran, biaya | AC-24 | Tarif belum diatur: "Belum diatur" |
| 3 | Periode terbuka atau banyak outlet | Pemilik | Baris biaya untuk satu outlet aktif laporan; tidak ada total lintas outlet | AC-30 | — |
| 4 | Kasir atau peran tanpa `profits-access` | Kasir | Menu dan halaman tidak tersedia | AC-31 | — |
| 5 | Ambil lewat API | Integrasi | `GET /api/v1/reports/profits` memuat bidang yang sama | AC-29 | Token tanpa kemampuan profit: ditolak seperti sekarang |

### Flow

```mermaid
flowchart TD
    A[Pemilik buka Laporan Laba] --> B{Filter faktur, kasir, pelanggan, gudang?}
    B -->|ya| C[Biaya transaksi tampil; Biaya harian, Biaya tetap, Laba bersih disembunyikan]
    B -->|tidak| D[Profit setelah waste]
    D --> E[Biaya harian: semua catatan bertanggal di periode dikurangi yang dibatalkan di periode]
    D --> F[Biaya tetap: nominal bulanan dibagi per hari]
    D --> G[Biaya transaksi: pembayaran lunas x tarif yang berlaku]
    E --> H[Laba bersih = Profit setelah waste dikurangi tiga biaya]
    F --> H
    G --> H
    I[Manajer catat biaya] --> J{Valid?}
    J -->|tidak| K[Ditolak dengan pesan]
    J -->|ya| L[Tercatat]
    L --> M{Salah?}
    M -->|Batalkan + alasan| N[Dibatalkan, dibalik di periode pembatalan]
```

### States

```mermaid
stateDiagram-v2
    [*] --> Tercatat: manajer mencatat biaya harian
    Tercatat --> Dibatalkan: pemegang expenses-void membatalkan dengan alasan
    Dibatalkan --> [*]
```

```mermaid
stateDiagram-v2
    [*] --> Aktif: pemilik menambah biaya tetap
    Aktif --> Berakhir: Akhiri pada bulan X, atau Ubah nominal (baris lama)
    Aktif --> Dibatalkan: Batalkan, selama bulan awalnya belum lewat
    Berakhir --> [*]
    Dibatalkan --> [*]
```

Tarif biaya pembayaran tidak punya status: baris tidak pernah diubah, hanya ditambah dengan tanggal berlaku baru.

## Stakeholders

| Party | Role in the flow | What they care about | What they decide |
|---|---|---|---|
| Pemilik | Mengisi biaya tetap dan tarif, membaca Laba bersih | Untung sebenarnya per outlet | Siapa memegang keempat izin, kategori, tarif |
| Manajer outlet | Mencatat dan membatalkan biaya harian | Cepat, tanpa urusan kas laci | Isi catatan biaya, pembatalan |
| Kasir | Tidak terlibat | Tidak melihat data keuangan | — |
| Business/PM | Pemilik aturan bisnis REQ ini | Angka sederhana dan bisa dipercaya | Q1-Q4, Q8-Q9 |
| Tech-lead | Memilih bentuk teknis (seam laporan, indeks) | Tidak mengganggu pembayaran dan checkout | Q5-Q7 |

## Acceptance criteria

### Biaya harian

- **AC-01:** Given pengguna dengan `expenses-record` di outlet yang bisa diaksesnya, when mencatat biaya dengan tanggal, kategori dari daftar, jumlah (rupiah penuh, 1 sampai 1.000.000.000) dan catatan opsional (sampai 255 karakter), then catatan tersimpan berstatus **Tercatat** untuk outlet itu dengan pencatat dan waktu, tanpa mengubah stok, kas laci, atau shift.
- **AC-02:** Given pengguna dengan `expenses-record`, when mengirim tanggal di masa depan, tanggal lebih tua dari tanggal 1 bulan lalu (WIB), jumlah 0 atau negatif atau di atas batas, kategori di luar daftar, atau outlet yang tidak bisa diakses, then server menolak dengan pesan yang menyebut bidangnya dan tidak ada catatan baru.
- **AC-03:** Given formulir yang sama terkirim dua kali (ketuk ganda atau ulang), when keduanya sampai ke server, then hanya satu catatan tersimpan.
- **AC-04:** Given catatan **Tercatat** dan pengguna dengan `expenses-void`, when memilih **Batalkan** dengan alasan, then status menjadi **Dibatalkan** dengan siapa, kapan, dan alasan, biaya terbalik di periode tanggal pembatalan (WIB), dan catatan tidak bisa diedit atau dihapus.
- **AC-05:** Given dua pengguna membatalkan catatan yang sama bersamaan atau satu pengguna membatalkan dua kali, when keduanya diproses, then hanya yang pertama berlaku dan yang kedua melihat status sudah **Dibatalkan** tanpa pembalikan kedua.
- **AC-06:** Given daftar Biaya harian untuk satu outlet dan satu bulan, when dibuka, then tampil catatan yang bertanggal di bulan itu **atau** dibatalkan di bulan itu, dengan saringan kategori dan status, dan **Total bulan** = jumlah **semua** catatan bertanggal di bulan itu, apa pun statusnya, dikurangi jumlah catatan yang dibatalkan di bulan itu (catatan yang dicatat dan dibatalkan di bulan yang sama bernilai 0; yang dibatalkan bulan berikutnya tetap terhitung di bulannya sendiri dan membalik di bulan pembatalan); hanya outlet yang bisa diakses pengguna yang bisa dipilih.
- **AC-07:** Given catatan biaya harian pada sebuah outlet dan periode, when Laporan Laba dibuka untuk outlet dan periode yang sama, then baris **Biaya harian** sama dengan Total bulan daftar untuk rentang itu.
- **AC-08:** Given pengguna tanpa `expenses-record` dan `expenses-void`, when membuka halaman, mengirim catatan, atau membatalkan, then menu dan tombol tidak tampil dan server menolak (403).
- **AC-09:** Given catatan dibuat atau dibatalkan, when diperiksa di audit log, then tercatat siapa, kapan, outlet, kategori, tanggal biaya, jumlah, dan alasan pembatalan; isi catatan bebas tidak pernah masuk audit log.

### Biaya tetap

- **AC-10:** Given pengguna dengan `fixed-costs-manage`, when menambah biaya tetap dengan nama (sampai 100 karakter), outlet, nominal per bulan (1 sampai 1.000.000.000), bulan mulai, dan bulan akhir opsional, then tersimpan berstatus **Aktif**.
- **AC-11:** Given pengguna dengan `fixed-costs-manage`, when bulan mulai lebih tua dari bulan lalu (WIB), bulan akhir sebelum bulan mulai, nominal 0, nama kosong, atau outlet tidak bisa diakses, then server menolak dengan pesan.
- **AC-12:** Given biaya tetap Aktif untuk sebuah outlet, when Laporan Laba dibuka untuk satu bulan penuh, then baris **Biaya tetap** memuat nominal bulanan utuh; untuk rentang sebagian bulan memuat selisih kumulatif per keputusan 7 (pembulatan setengah ke atas nominal × hari sampai akhir rentang ÷ hari dalam bulan, dikurangi yang sama untuk hari sebelum awal rentang), sehingga rentang-rentang yang menutup satu bulan berjumlah tepat nominal bulanan; bulan di luar bulan mulai dan bulan akhir memuat 0.
- **AC-13:** Given biaya tetap Aktif, when **Ubah nominal mulai bulan X** (X bulan berjalan atau setelahnya, atau X = bulan mulai baris itu sendiri), then baris lama berakhir pada bulan sebelum X dan baris baru dengan nominal baru mulai bulan X dalam satu transaksi, dan laporan bulan sebelum X tidak berubah. Bila X = bulan mulai baris itu, baris lama **diganti** (berstatus Dibatalkan dengan alasan "diganti") dan baris baru mulai di bulan yang sama, tanpa celah.
- **AC-14:** Given biaya tetap Aktif, when **Akhiri** pada bulan akhir yang dipilih (bulan berjalan atau setelahnya), then status **Berakhir** dan bulan sesudahnya tidak memuat biaya itu; bulan akhir yang sudah lewat, atau yang lebih lambat dari bulan akhir yang sudah ada, ditolak.
- **AC-15:** Given biaya tetap yang bulan mulainya bulan berjalan, bulan lalu, atau sesudahnya (WIB), when **Batalkan** dengan alasan, then status **Dibatalkan** dan tidak pernah masuk laporan (termasuk bulan lalu, sehingga biaya yang salah ketik saat dicatat mundur bisa dikoreksi); bila bulan mulainya lebih tua dari bulan lalu, then ditolak dengan pesan memakai **Akhiri**.
- **AC-16:** Given pengguna tanpa `fixed-costs-manage`, when membuka atau mengirim aksinya, then menu dan tombol tidak tampil dan server menolak (403).
- **AC-17:** Given biaya tetap dibuat, diubah nominal, diakhiri, atau dibatalkan, when diperiksa di audit log, then tercatat siapa, kapan, outlet, nama, nominal sebelum dan sesudah, dan alasan pembatalan.

### Biaya transaksi pembayaran

- **AC-18:** Given pengguna dengan `payment-fees-manage`, when menyimpan tarif untuk satu outlet dan satu metode bayar (persen 0-100 dua desimal, biaya tetap per pembayaran 0 sampai 1.000.000, berlaku mulai hari ini atau setelahnya), then tersimpan sebagai baris baru, baris lama tidak berubah, layar menampilkan contoh hitung dan kalimat "Tarif yang berlaku hari ini juga dipakai untuk pembayaran hari ini yang sudah masuk" / "A rate effective today also applies to today's earlier payments"; untuk tanggal berlaku yang sama, baris yang tersimpan paling akhir berlaku.
- **AC-19:** Given pengguna dengan `payment-fees-manage`, when mengirim persen di luar 0-100 atau lebih dari dua desimal, biaya tetap di luar batas, tanggal berlaku sudah lewat, metode di luar daftar, atau outlet tidak bisa diakses, then server menolak dengan pesan.
- **AC-20:** Given penjualan dengan pembayaran lunas (satu metode atau split, termasuk bagian tagihan meja dan pelunasan piutang) dan tarif berlaku pada tanggal uang diterima (penjualan satu metode: saat statusnya pertama kali menjadi lunas, atau tanggal penjualan untuk data lama; tender dan bagian tagihan: saat lunas; pelunasan piutang: tanggal bayar yang diketik), when Laporan Laba dihitung untuk periode yang memuat tanggal itu, then biaya penjualan itu = pembulatan setengah ke atas (jumlah pembayaran × persen ÷ 100) + biaya tetap, dan baris **Biaya transaksi pembayaran** menjumlahkannya.
- **AC-21:** Given penjualan dengan pembayaran terpisah (split payment) beberapa metode, when dihitung, then setiap pembayaran memakai tarif metodenya sendiri.
- **AC-22:** Given pembayaran berstatus menunggu, gagal, atau kedaluwarsa, pembayaran gateway ganda yang ditandai untuk dikembalikan, penjualan yang dibatalkan sebelum dibayar, atau penjualan Belum Lunas yang belum dibayar, when dihitung, then tidak ada biaya; biaya muncul saat pembayarannya lunas.
- **AC-23:** Given penjualan yang sudah lunas lalu diretur atau dibatalkan, when Laporan Laba dihitung, then biaya pembayaran penjualan itu tetap dihitung (tidak dikembalikan).
- **AC-24:** Given laporan laba untuk periode, when dibuka, then ada rincian per metode bayar (jumlah pembayaran lunas, biaya) dan, bila outlet belum punya tarif sama sekali, tulisan "Belum diatur" tanpa angka biaya; bila outlet punya tarif lain, metode dari daftar yang belum diberi tarif menampilkan "Belum diatur" / "Not set" di sel biayanya dan tidak menambah biaya (tarif 0 % yang disimpan menampilkan Rp 0); metode yang tidak bisa diberi tarif dijumlahkan dalam satu baris "Metode lain" / "Other methods" dengan biaya `-` (keputusan #690 BR-1).
- **AC-25:** Given pengguna tanpa `payment-fees-manage`, when membuka atau mengirim aksinya, then menu dan tombol tidak tampil dan server menolak (403).
- **AC-26:** Given tarif disimpan, when diperiksa di audit log, then tercatat siapa, kapan, outlet, metode, persen dan biaya tetap baru, dan tanggal berlaku.

### Laporan laba bersih

- **AC-27:** Given laporan laba tanpa filter faktur, kasir, pelanggan, atau gudang, when dibuka untuk outlet dan periode, then **Laba bersih** = Profit setelah waste − Biaya harian − Biaya tetap − Biaya transaksi pembayaran, ketiga baris biaya tampil terpisah, dan angkanya boleh negatif; baris yang sumbernya belum diisi bernilai 0.
- **AC-28:** Given filter faktur, kasir, pelanggan, atau gudang terisi, when laporan dibuka, then Biaya harian, Biaya tetap, Biaya transaksi pembayaran beserta rinciannya, dan Laba bersih disembunyikan dengan penjelasan satu kalimat: "Biaya harian, biaya tetap, biaya transaksi pembayaran, dan laba bersih tidak ditampilkan saat filter faktur, kasir, pelanggan, atau gudang aktif." / "Daily expenses, fixed costs, payment transaction fees and net profit are not shown while an invoice, cashier, customer or warehouse filter is active." (keputusan #690).
- **AC-29:** Given token API dengan kemampuan profit, when memanggil `GET /api/v1/reports/profits`, then ringkasannya memuat bidang yang sama dengan halaman (biaya harian, biaya tetap, biaya transaksi, laba bersih) dengan aturan sembunyi yang sama (null).
- **AC-30:** Given periode tanpa tanggal mulai atau akhir, atau pengguna dengan banyak outlet, when laporan dibuka, then periode terbuka berarti dari penjualan, catatan biaya, biaya tetap, atau tarif yang paling awal sampai hari ini (WIB) dan baris biaya memakai satu outlet aktif laporan; tidak ada total lintas outlet.
- **AC-31:** Given pengguna dengan `profits-access` tanpa izin biaya apa pun, when membuka laporan laba, then ia melihat total tiap baris tetapi bukan daftar catatan; given pengguna tanpa `profits-access`, then halaman tidak tersedia seperti sekarang.

### Teks, data lama, outlet

- **AC-32:** Given setiap teks baru (menu, halaman, kategori, status, pesan tolak, contoh hitung, keterangan laporan), when bahasa diubah, then tersedia dalam bahasa Indonesia dan English.
- **AC-33:** Given outlet yang punya catatan biaya harian, biaya tetap, atau tarif, when dihapus permanen, then ditolak dengan pesan untuk menonaktifkan outlet (sama dengan outlet yang sudah punya riwayat, `app/Http/Controllers/Apps/OutletController.php:169-176,200`).
- **AC-34:** Given rilis pertama, when laporan laba lama dibuka, then tidak ada backfill: tanpa catatan biaya, tarif, atau biaya tetap, ketiga baris bernilai 0 dan Laba bersih sama dengan Profit setelah waste; tarif dan biaya tetap tidak berlaku mundur ke periode sebelum bulan mulai atau tanggal berlakunya.

<!-- Edge cases:
     - offline (POS queued sale): n/a untuk pencatatan biaya, halaman back-office butuh server. Untuk biaya transaksi: penjualan antrean offline yang masuk kemudian ikut dihitung pada tanggal uang diterima, yaitu tanggal penjualan offline itu, setelah sinkron sebagai lunas (AC-20, AC-22)
     - split payment: AC-21
     - insufficient stock: n/a — biaya tidak menyentuh stok (keputusan 4, AC-01)
     - cancellation before payment: AC-22
     - cancellation or refund after payment: AC-23 (biaya pembayaran tetap), AC-04 (batalkan biaya harian)
     - shift close with open work: n/a — biaya tidak terikat shift dan tidak mengubah kas laci (keputusan 4, 11); kas keluar kasir tetap di shift
     - failed or expired payment: AC-22
     - permission denied (UI and server): AC-08, AC-16, AC-25, AC-31
     - two users acting at the same time: AC-05 (pembatalan ganda), AC-13 (ubah nominal dalam satu transaksi)
     - existing data on release: AC-34
     - an event that comes late or twice: AC-03 (kirim ganda); webhook pembayaran yang terlambat hanya mengubah status tender, biaya mengikuti status lunas saat laporan dihitung (AC-22)
     - master data deleted or renamed while in use: AC-33 (outlet); kategori tetap dalam kode; nama biaya tetap tidak bisa dihapus setelah berjalan, hanya Akhiri (AC-14, AC-15); metode bayar tidak bisa dihapus
     - the same action from another channel: n/a — hanya web back-office; POS, QR meja, portal, API tidak mencatat biaya (API hanya membaca laporan, AC-29)
     - what another outlet sees: catatan, biaya tetap, dan tarif per outlet; pengguna hanya melihat outlet yang bisa diakses (AC-06, AC-30)
     - every new UI text, in Indonesian and English: AC-32
     - where each new field shows: layar staf (daftar, formulir), laporan laba dan API (AC-07, AC-24, AC-27, AC-29), audit log (AC-09, AC-17, AC-26, tanpa isi catatan bebas); n/a untuk struk, dokumen pelanggan (faktur A4, faktur publik, portal), dapur, ekspor laporan laba (jika laporan laba punya ekspor, tech-lead konfirmasi, Q7)
     - money instructions on screen: n/a — tidak ada refund, kembalian, atau kas keluar; satu-satunya instruksi adalah "Biaya ini tidak mengubah kas laci kasir." (keputusan 4), tidak berubah setelah pengguna bertindak -->

## Business rules

- **Money:** semua jumlah rupiah penuh (bilangan bulat). Biaya harian: semua catatan bertanggal di periode (daftar bulan menampilkan catatan yang bertanggal atau dibatalkan di bulan itu), apa pun statusnya, dikurangi catatan yang dibatalkan di periode (tanggal pembatalan, WIB). Biaya tetap: selisih kumulatif per biaya per bulan (keputusan 7), sehingga hari-hari satu bulan berjumlah tepat nominal bulanan. Biaya transaksi: per pembayaran lunas, pada tanggal uang diterima (tarif dan periode laporan sama-sama memakai tanggal itu), pembulatan setengah ke atas (jumlah × persen ÷ 100) + biaya tetap; tidak dikembalikan saat retur. Laba bersih = Profit setelah waste − tiga baris biaya; boleh negatif. Tidak ada piutang atau hutang: biaya dianggap sudah dibayar (dasar kas), bukan hutang usaha. Pajak penghasilan tidak dihitung.
- **Stock:** n/a — biaya tidak mengambil atau mengembalikan stok dan tidak memilih gudang.
- **Permissions:** `expenses-record`, `expenses-void`, `fixed-costs-manage`, `payment-fees-manage`, masing-masing per langkah dan dapat diberikan lewat peran per toko; baris di laporan lewat `profits-access`; server memeriksa setiap aksi dan membatasi data ke outlet pengguna (`OutletAccessService::accessibleOutlets`).
- **Settings:** biaya dan tarif disimpan per outlet; tidak ada pengaturan baru per toko di versi ini. Batas tanggal mundur (bulan lalu) adalah konstanta, bukan pengaturan.

## Non-functional requirements

- **Speed:** daftar biaya harian satu outlet satu bulan dan Laporan Laba satu outlet satu bulan terbuka dalam 3 detik pada 10.000 penjualan per bulan; biaya transaksi dihitung dengan satu kueri yang dikelompokkan per metode, bukan per penjualan.
- **Reliability:** tulis catatan, ubah nominal, dan pembatalan atomik (satu transaksi, kunci baris pada pembatalan); bila penghitungan biaya gagal, laporan tetap menampilkan baris lain dan pesan galat tanpa angka palsu.
- **Security:** izin diperiksa di server; data dibatasi ke outlet yang bisa diakses; angka biaya hanya untuk pemegang izin atau `profits-access`; tidak ada data pribadi di catatan wajib.
- **Audit:** catat, batalkan, tambah biaya tetap, ubah nominal, akhiri, batalkan biaya tetap, dan simpan tarif; isi catatan bebas tidak masuk log.
- **Language and accessibility:** Indonesia dan English; target sentuh minimal 44 px di formulir; status tidak hanya dengan warna (teks "Tercatat" dan "Dibatalkan"); kontras angka negatif Laba bersih memenuhi WCAG AA.

## Data and integrations

- **Data:** tabel baru `operating_expenses` (outlet, kategori, tanggal biaya, jumlah, catatan, status, pencatat, waktu, token kirim, pembatal, waktu batal, alasan); `fixed_costs` (outlet, nama, nominal bulanan, bulan mulai, bulan akhir, status, pembuat, alasan batal); `payment_fee_rates` (outlet, metode, persen, biaya tetap, berlaku mulai, pembuat). Sumber hitung biaya transaksi (dibaca saja, keputusan 10): kolom penjualan satu metode (`transactions.payment_method` dan status lunas; tanpa baris tender, `CheckoutService.php:177`), `transaction_tenders` lunas pada penjualan split, `bill_payments` lunas (bagian tagihan meja), dan pelunasan piutang. Data lama: tidak ada, tanpa backfill (AC-34). Baris laporan baru ditambahkan di `ProfitReportController::reportData` (`app/Http/Controllers/Reports/ProfitReportController.php:26,85-94`) dan tampil di `resources/js/Pages/Dashboard/Reports/Profit.jsx:120-180`.
- **Integrations:** none new. Tidak ada pembacaan data dari Midtrans, Xendit, atau bank; tarif diisi manual.

## Success metrics

- **Cakupan biaya:** jumlah outlet dengan minimal satu sumber biaya aktif di bulan itu (satu catatan Tercatat tanpa dibatalkan, satu biaya tetap Aktif, atau satu tarif berlaku) ÷ jumlah outlet dengan minimal satu penjualan lunas di bulan itu. Sumber: `operating_expenses`, `fixed_costs`, `payment_fee_rates`, `transactions`. Per bulan kalender WIB. Baseline 0% saat rilis; usulan target 60% pada bulan ketiga setelah rilis (pemilik mengonfirmasi).
- **Biaya operasional % penjualan:** (Biaya harian + Biaya tetap + Biaya transaksi) ÷ omzet (`revenue_total` laporan laba) per outlet per bulan, satu desimal. Sumber: laporan laba. Hanya informasi, baseline dari bulan penuh pertama.
- **Pembatalan biaya harian:** catatan Dibatalkan ÷ semua catatan per outlet per bulan. Sumber: `operating_expenses`. Sinyal mutu pencatatan, baseline dari bulan pertama.

## Out of scope

- Kategori biaya buatan pemilik, anggaran per kategori, dan peringatan melebihi anggaran.
- Upah atau absensi karyawan, penyusutan aset, pajak penghasilan, dan hutang usaha untuk biaya.
- Lampiran foto atau bukti biaya, biaya berulang otomatis di luar biaya tetap bulanan, impor dari bank.
- Membaca biaya sebenarnya dari penyedia pembayaran (rekonsiliasi pencairan).
- Menjadikan kas keluar kasir sebagai biaya otomatis (keputusan 11) dan mengubah `ShiftCashMovement`.
- Ekspor atau cetak khusus biaya; pelaporan antar-outlet selain total yang sudah bisa diakses.

## Risks and assumptions

| Risk | Impact | Mitigation |
|---|---|---|
| Manajer mencatat kas keluar kasir sebagai biaya harian, padahal kas keluar sudah tercatat di shift | Biaya terhitung dua kali di Laba bersih (tidak di kas laci) | Teks di formulir; Q3; laporan Pembatalan biaya harian membantu menangkap koreksi |
| Tarif biaya pembayaran salah atau tidak diperbarui saat penyedia mengubah tarif | Laba bersih meleset sedikit | Tarif punya riwayat dan contoh hitung; pemilik memperbarui berlaku mulai tanggal baru |
| Hitung ulang biaya transaksi lambat pada banyak penjualan | Laporan laba melambat | Satu kueri grup per metode dan tanggal; tech-lead memeriksa indeks (Q7) |
| Uang masuk tersebar di empat sumber, dan kode pembayaran sedang berubah (split, transfer kurang, tagihan meja) | Biaya transaksi kurang hitung bila satu sumber terlewat | Satu kelas kueri membaca keempat sumber (keputusan 10); PHPUnit per sumber; plan T3 memetakan kolom tiap sumber pada `main` saat itu |
| Tiga tiket menyentuh `ProfitReportController` dan `Profit.jsx` bersamaan | Konflik gabung | Seam kecil di tiket yang merge pertama; tiket lain hanya menambah satu entri (lihat Usulan pemecahan tiket) |
| Batas tanggal WIB berbeda dari tanggal laporan laba lama (`whereDate` pada `created_at`) | Satu hari bergeser antara omzet dan biaya | Q5 |

- [assumption] Satu outlet mencatat paling banyak puluhan biaya harian per bulan dan paling banyak 30 biaya tetap.
- [assumption] Semua metode bayar yang ada (`cash`, `bank_transfer`, `midtrans`, `xendit`, `qris`; `app/Models/TransactionTender.php`) cukup untuk tarif. Uang masuk tersebar di beberapa sumber (kolom penjualan satu metode, `transaction_tenders`, `bill_payments`, pelunasan piutang); Tech Lead memetakan semua sumber saat plan T3 (keputusan 10, Q9).
- [assumption] Pemilik membaca laba dalam rupiah per bulan; laporan harian tidak perlu proporsi di bawah satu hari.

## Open questions

Semua tetap terbuka sampai dijawab; kolom "Usulan" dipakai bila tidak ada keberatan.

- **Q1:** **Dijawab business, 2026-12-01: usulan diterima.** Apakah kategori biaya harian cukup daftar tetap delapan? — decides: business. Usulan: ya (keputusan 3); kategori buatan pemilik menjadi REQ terpisah bila diminta. 
- **Q2:** **Dijawab business, 2026-12-01: usulan diterima.** Apakah biaya pembayaran tidak dikembalikan saat retur atau pembatalan setelah bayar? — decides: business. Usulan: tidak dikembalikan (keputusan 10, AC-23). 
- **Q3:** **Dijawab business, 2026-12-01: usulan diterima.** Apakah kas keluar kasir dibiarkan terpisah dari biaya harian? — decides: business. Usulan: terpisah, manajer mencatat biaya sendiri (keputusan 11); tautan otomatis ditunda karena menyentuh `CashierShiftService`. 
- **Q4:** **Dijawab business, 2026-12-01: usulan diterima.** Batas tanggal mundur biaya harian dan bulan mulai biaya tetap: bulan ini dan bulan lalu? — decides: business. Usulan: ya (keputusan 6). 
- **Q5:** **Default dipakai sampai Tech Lead memutuskan saat plan.** Penanggalan WIB: tabel biaya baru memakai `Asia/Jakarta` eksplisit (seperti `app/Http/Controllers/Reports/TaxReportController.php:37`) sementara `ProfitReportController` memakai `whereDate` pada `created_at` zona waktu aplikasi (`config/app.php:70`, default UTC). Apakah produksi sudah `APP_TIMEZONE=Asia/Jakarta`, dan perlukah penjualan dikelompokkan dengan WIB juga? — decides: tech-lead. Usulan: biaya memakai WIB eksplisit; filter penjualan tidak diubah di tiket ini; selisih dicatat bila `APP_TIMEZONE` bukan WIB. 
- **Q6:** **Default dipakai sampai Tech Lead memutuskan saat plan.** Bentuk seam laporan: satu metode kecil di `ProfitReportController` yang menyusun daftar baris biaya dan menjumlahkannya, ditulis oleh tiket yang merge pertama? — decides: tech-lead. Usulan: ya; rencana tiket menyebut siapa yang menulisnya dan bahwa dua lainnya cukup menambah satu entri. 
- **Q7:** **Default dipakai sampai Tech Lead memutuskan saat plan.** Apakah `transaction_tenders` perlu indeks (transaction_id, status) untuk jumlah per metode, dan apakah laporan laba punya ekspor yang harus memuat baris baru? — decides: tech-lead. Usulan: periksa `EXPLAIN` pada 10.000 penjualan; tambah indeks hanya bila perlu; ekspor ikut bila ada. 
- **Q8:** **Dijawab business, 2026-12-01: usulan diterima.** Label akhir: "Laba bersih (sebelum pajak penghasilan)"? — decides: business. Usulan: ya (keputusan 1). 
- **Q9:** Apakah pelunasan piutang di kemudian hari kena biaya transaksi? — decides: business. **Dijawab business, 2026-12-01: ya**, bila dibayar lewat metode yang punya tarif (misalnya QRIS atau gateway), pada tanggal uang diterima; begitu juga penjualan satu metode dan bagian tagihan meja (keputusan 10). Alasan: penyedia memotong biaya di setiap pembayaran, apa pun jalurnya.

## Usulan pemecahan tiket

Penghitungan: baris tercacah = (kode + PHPUnit 25 baris per kasus + e2e 50 baris per AC yang dites e2e + vitest) × 1,4. Setiap tiket punya tabel, halaman, izin, dan baris laporan sendiri, sehingga bisa mulai dari `main` tanpa menunggu tiket lain. Satu-satunya titik temu adalah seam laporan (±50 baris kode, keputusan Q6): tiket yang merge pertama menulisnya, dua lainnya menambah satu entri pada daftar baris biaya (konflik terbatas ke satu fungsi dan `Profit.jsx`). Karena itu seam dihitung dalam T1; bila T2 atau T3 merge pertama, tambah ±140 baris tercacah di tiketnya. File titik panas yang ditambah (append): `routes/web/finance.php` atau berkas rute baru, `resources/js/Utils/Menu.jsx`, `database/seeders/PermissionSeeder.php`, `database/seeders/RoleSeeder.php`, `resources/js/i18n/locales/en.json` dan `id.json`, `tests/e2e/role-matrix.expected.json`, dan daftar tabel di `OutletController.php:200`.

| Tiket | Isi | AC | Perkiraan | Mulai dari |
|---|---|---|---|---|
| **T1. Biaya harian + seam Laba bersih** | Tabel `operating_expenses`; halaman catat, daftar, batalkan; izin `expenses-record` dan `expenses-void`; seam `ProfitReportController` (daftar baris biaya, Laba bersih, aturan sembunyi, paritas API) dan kartu di `Profit.jsx` | AC-01 sampai AC-09, AC-27 sampai AC-31, AC-32, AC-33, AC-34 (bagian biaya harian dan seam) | Kode ±560, PHPUnit 10 kasus (250), e2e 4 AC (200: AC-01, AC-04, AC-08, AC-27), vitest ±30 = ±1.040; ×1,4 = **±1.460** | `main` |
| **T2. Biaya tetap bulanan** | Tabel `fixed_costs`; halaman tambah, ubah nominal, akhiri, batalkan; layanan hitung per hari; izin `fixed-costs-manage`; baris Biaya tetap di laporan | AC-10 sampai AC-17; menumpang AC-27, AC-28, AC-32 sampai AC-34 | Kode ±545, PHPUnit 9 kasus (225), e2e 4 AC (200: AC-10, AC-12, AC-13, AC-16), vitest ±30 = ±1.000; ×1,4 = **±1.400** (±1.540 bila merge pertama) | `main` |
| **T3. Tarif biaya pembayaran** | Tabel `payment_fee_rates`; halaman tarif per outlet per metode dengan riwayat dan contoh hitung; layanan hitung dari keempat sumber uang masuk (keputusan 10); izin `payment-fees-manage`; baris Biaya transaksi dan rincian per metode | AC-18 sampai AC-26; menumpang AC-27, AC-28, AC-32 sampai AC-34 | Kode ±650 (empat sumber), PHPUnit 12 kasus (300), e2e 4 AC (200: AC-18, AC-21, AC-22, AC-25), vitest ±30 = ±1.180; ×1,4 = **±1.650** (±1.790 bila merge pertama; Tech Lead boleh memecah jadi dua PR: sumber penjualan, lalu tagihan meja dan piutang) | `main` |

Ketergantungan: tidak ada rantai. T1, T2, T3 saling independen dan bisa dibangun paralel oleh tiga pengembang; yang kedua dan ketiga yang merge cukup rebase pada seam T1. AC yang tidak punya e2e (misalnya AC-02, AC-03, AC-05, AC-09, AC-17, AC-19, AC-26, AC-33) membawa `E2E: AC-nn none — <alasan>` (diuji PHPUnit di sisi server). Tiap tiket menambah entri GLOSSARY (Biaya harian, Biaya tetap, Biaya transaksi pembayaran, Laba bersih) dan folder e2e fitur sendiri. Total ±4.240 baris tercacah.

## Delivered by

<!-- Issues and PRs, filled in as work ships. -->

- **Done 2026-12-18:** every issue naming this item is closed as completed, none is open. Issues: #671, #673, #674, #675, #676, #685, #686, #687, #689, #690, #692. Merged PRs whose body names it: #672, #693, #697, #698, #699, #701, #704, #706, #707, #750.
