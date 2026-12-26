# REQ-017: Banyak Bisnis dalam satu aplikasi

- **Status:** draft
- **Owner:** @radityaaa43
- **Module:** module:platform
- **Updated:** 2026-12-23

## User stories

| # | Story | Journey | AC |
|---|---|---|---|
| US-1 | Sebagai pemilik usaha (restoran, retail, jasa), saya ingin mendaftarkan Bisnis saya sendiri, agar bisa memakai aplikasi tanpa instalasi terpisah. | J1 | AC-01, AC-02, AC-03, AC-04, AC-05, AC-06, AC-07 |
| US-2 | Sebagai Pemilik, saya ingin menambah user dan role sesuai kebutuhan Bisnis saya, agar tiap staf hanya bisa mengerjakan bagiannya. | J2 | AC-08, AC-09, AC-10, AC-11, AC-12, AC-13, AC-14 |
| US-3 | Sebagai staf, saya ingin hanya melihat data Bisnis tempat saya bekerja, agar pekerjaan saya tidak tercampur dengan Bisnis lain. | J3 | AC-15, AC-16, AC-17, AC-18, AC-19, AC-23, AC-35 |
| US-4 | Sebagai tamu atau pelanggan, saya ingin menu QR, layar pesanan, invoice, dan pembayaran tetap berjalan seperti biasa, agar saya tidak perlu tahu ada banyak Bisnis. | J4 | AC-20, AC-21 |
| US-5 | Sebagai operator platform, saya ingin melihat daftar Bisnis dan menangguhkan Bisnis yang bermasalah, agar platform tetap terkendali tanpa membuka data transaksi siapa pun. | J5 | AC-24, AC-25, AC-26, AC-27, AC-28, AC-29, AC-30 |
| US-6 | Sebagai kasir di perangkat yang dipakai bersama, saya ingin penjualan offline tetap milik Bisnis saya, agar tidak terkirim ke Bisnis lain. | J6 | AC-31, AC-32 |
| US-7 | Sebagai Pemilik instalasi yang sudah berjalan, saya ingin semua data lama tetap utuh setelah rilis, agar usaha tidak terganggu. | J7 | AC-22, AC-33, AC-34 |

## Context

Aplikasi ini melayani satu Bisnis per instalasi. Wizard `/setup` hanya bisa dipakai sekali, dan semua
data, pengaturan, serta role dipakai bersama oleh semua user. Pemilik produk ingin banyak Bisnis
(restoran, retail, jasa) memakai satu aplikasi yang sama. Jenis usaha dan modul restoran sudah ada;
yang belum ada adalah pemisahan antar-Bisnis.

Outlet tetap berarti cabang di dalam satu Bisnis. Pilihan satu database beserta alasannya dicatat di
[ADR 0004](../docs/adr/0004-many-businesses-in-one-database.md).

**Kelayakan (dibaca dari kode `7cc82334`, 2026-12-23):** layak, tetapi menyentuh hampir semua modul.

- Migrasi membuat 102 tabel, dan 34 di antaranya punya `outlet_id` atau `warehouse_id`. Sisanya, seperti
  `products`, `customers`, `suppliers`, dan `categories`, dipakai bersama oleh seluruh instalasi.
- Ada 90 pemanggilan `DB::table()` di 26 file. Pemanggilan ini tidak ikut tersaring otomatis dan harus diubah satu per satu.
- `super-admin` sekarang melihat semua outlet dan gudang (`OutletAccessService`). Cakupannya harus menjadi
  satu Bisnis. Kelonggaran untuk instalasi satu outlet menghitung outlet di seluruh database dan juga harus dibatasi.
- `transactions.invoice` belum punya indeks unik, padahal webhook pembayaran mencari penjualan dari nomor itu.
- Verifikasi email pernah dimatikan, dan mail default masih `log`. Pendaftaran butuh mail server sungguhan.
- `whatsapp-service` hanya menyimpan satu sesi WhatsApp untuk seluruh instalasi (lihat Q8).

**Usulan potongan tiket** (untuk Tech Lead, urut):

1. Tabel Bisnis, `business_id`, pemindahan data lama, dan cek CI.
2. Pemisahan data per modul di web dan API, termasuk role, pengaturan, dan kode unik.
3. Halaman publik, webhook, dan perintah terjadwal.
4. POS offline.
5. Pendaftaran dan verifikasi email.
6. Operator platform dan penangguhan.

Pendaftaran baru dibuka setelah potongan 1 sampai 4 selesai.

**Decisions** (semua oleh pemilik, @radityaaa43, 2026-12-20, sesi grill ronde 1 sampai 3):

1. Semua Bisnis memakai satu database. (sebelum ronde 1)
2. Istilah resminya **Business**, di UI "Bisnis". Kata "shop" di glossary diganti. (R1 Q1)
3. Siapa saja boleh mendaftarkan Bisnis sendiri, lalu memakai wizard setup yang sudah ada. (R1 Q2)
4. Satu user milik satu Bisnis. Di dalam Bisnis itu ia boleh punya banyak role. (R1 Q3)
5. Ada operator platform yang hanya melihat daftar Bisnis dan menangguhkan atau mengaktifkannya. Ia tidak bisa masuk sebagai user lain atau melihat data transaksi. (R1 Q4)
6. Langganan dan penagihan ditunda. (R1 Q5)
7. Data yang sudah ada menjadi Bisnis pertama tanpa ada yang hilang. (R1 Q6)
8. Daftar izin berlaku sama untuk semua Bisnis. Role milik tiap Bisnis, dan Bisnis baru mendapat salinan role default. (R1 Q7)
9. Bisnis dikenali dari user yang login, di web maupun API. URL dashboard tidak berubah. (R2 Q1)
10. Pada halaman publik, Bisnis dikenali dari token atau nomor di URL. Bentuk URL tidak berubah, jadi QR yang sudah dicetak tetap berlaku. (R2 Q2)
11. Webhook pembayaran tetap satu URL. Bisnis dicari dari pesanan yang dibayar, lalu tanda tangannya dicek dengan kunci Bisnis itu. (R2 Q3)
12. Unik per Bisnis: SKU, barcode, kode outlet, kode gudang, kode unit, nama role, slug price list, telepon pelanggan, kode member, dan nama stasiun dapur. Unik se-platform: email user, token, dan nomor invoice/dokumen. (R2 Q4; nomor dokumen ditinjau ulang di Q5)
13. Semua pengaturan, termasuk payment gateway dan stasiun Dapur, menjadi milik tiap Bisnis. (R2 Q5)
14. Pendaftaran terbuka untuk umum, dengan verifikasi email wajib, `bot.guard`, dan throttle. (R2 Q6)
15. `/register` lama, registrasi lewat API, dan `AUTH_PUBLIC_REGISTRATION` dihapus. (R2 Q7)
16. Operator adalah user tanpa Bisnis dan hanya bisa dibuat lewat perintah artisan. (R2 Q8)
17. Bisnis yang ditangguhkan: login ditolak dengan pesan, sesi keluar, API menjawab 403, menu QR dan layar pesanan siap menampilkan "Tidak tersedia", dan data tetap utuh. (R2 Q9)
18. Penghapusan Bisnis dan ekspor data ditunda. (R2 Q10)
19. Pemilik selalu boleh menambah user dan role, dan boleh mendelegasikannya lewat izin. Hanya Pemilik yang boleh memberi role Pemilik. Role buatan non-Pemilik tidak boleh berisi izin yang tidak dimiliki pembuatnya. (R3 Q1)
20. "Pemilik" adalah user dengan role `super-admin` di Bisnisnya. Boleh lebih dari satu, dan yang terakhir tidak bisa dihapus. (R3 Q2)
21. Email yang sudah terpakai dijawab "Email sudah terdaftar." tanpa menyebut Bisnis lain. (R3 Q3)
22. Pemilik yang belum verifikasi melihat "Cek email untuk verifikasi" dan tombol kirim ulang. Pembersihan otomatis ditunda. (R3 Q4)
23. Perintah terjadwal berjalan per Bisnis. Kegagalan satu Bisnis tidak menghentikan yang lain, dan Bisnis yang ditangguhkan dilewati. (R3 Q5)
24. Audit log milik tiap Bisnis. Aksi operator dicatat di log platform. (R3 Q6)
25. Tes pemisahan data per modul, cek CI untuk tabel tanpa `business_id`, dan indeks yang diawali `business_id` bersifat wajib. Data Bisnis lain dijawab 404. (R3 Q7)

## Process

**As-is.**

1. Pemilik memasang aplikasi sendiri, lalu mengisi wizard `/setup` satu kali.
2. Pemilik usaha kedua tidak bisa mendaftar. Ia harus memasang aplikasi dan database lain.
3. Staf dibuat dari halaman Users. Semua role, pengaturan, dan data master berlaku untuk seluruh instalasi.

**To-be.**

1. Pemilik membuka halaman daftar, mengisi wizard, lalu memverifikasi emailnya.
2. Pemilik masuk ke dashboard Bisnisnya, menambah role dan staf, lalu mulai berjualan.
3. Staf bekerja seperti sekarang dan hanya melihat data Bisnisnya.
4. Operator platform memantau daftar Bisnis dan menangguhkan yang bermasalah.

## User journey and flow

### Journeys per role

**J1. Mendaftarkan Bisnis** (calon Pemilik, satu kali)

| # | Step | Actor | What they see or do | AC | Weak point |
|---|---|---|---|---|---|
| 1 | Buka halaman daftar | Calon Pemilik | Wizard: data toko, jenis usaha, kategori, akun Pemilik, cabang dan gudang; dalam bahasa Indonesia atau Inggris | AC-01, AC-35 | Wizard panjang; pendaftar bisa berhenti di tengah |
| 2 | Kirim wizard | Calon Pemilik | Bisnis dibuat; halaman "Cek email untuk verifikasi" tampil | AC-01, AC-04 | Email masuk folder spam |
| 3 | Isian salah atau dikirim oleh bot | Sistem | Galat per isian; tidak ada data yang tersimpan | AC-02 | n/a |
| 4 | Email sudah terpakai | Sistem | "Email sudah terdaftar." | AC-03, AC-07 | Pesan ini memberi tahu bahwa email itu punya akun |
| 5 | Klik tautan verifikasi | Pemilik | Masuk ke dashboard Bisnisnya | AC-05 | Tautan kedaluwarsa |
| 6 | Login sebelum verifikasi | Pemilik | Halaman verifikasi dan tombol kirim ulang | AC-04 | n/a |
| 7 | Buka `/register` lama | Siapa saja | 404 | AC-06 | n/a |

**J2. Menambah role dan staf** (Pemilik atau user yang diberi izin)

| # | Step | Actor | What they see or do | AC | Weak point |
|---|---|---|---|---|---|
| 1 | Buat atau ubah role | Pemilik | Halaman Role seperti sekarang, hanya berisi role Bisnisnya; `super-admin` tampil sebagai "Pemilik" | AC-08, AC-13 | n/a |
| 2 | Tambah staf dengan satu atau beberapa role | Pemilik | Halaman Users seperti sekarang | AC-08 | n/a |
| 3 | Delegasikan ke Manajer | Pemilik | Memberi izin user/role ke role Manajer | AC-09 | n/a |
| 4 | Manajer memberi role Pemilik atau izin yang tidak ia punya | Sistem | Pilihan tidak tersedia; server menolak | AC-10, AC-11 | n/a |
| 5 | Pemilik terakhir dihapus atau dicabut rolenya | Sistem | Ditolak dengan pesan | AC-12 | n/a |
| 6 | Email staf sudah terpakai di Bisnis lain | Sistem | "Email sudah terdaftar." | AC-14 | Staf yang bekerja di dua Bisnis butuh dua email |

**J3. Bekerja di dalam satu Bisnis** (semua staf, setiap hari)

| # | Step | Actor | What they see or do | AC | Weak point |
|---|---|---|---|---|---|
| 1 | Login | Staf | Dashboard Bisnisnya, dengan nama dan logo Bisnis itu | AC-15, AC-19 | n/a |
| 2 | Buka daftar, cari, laporan, ekspor | Staf | Hanya data Bisnisnya | AC-15, AC-16 | Query yang terlewat membocorkan data (R1) |
| 3 | Buka alamat data Bisnis lain | Sistem | 404 | AC-15, AC-16 | n/a |
| 4 | Simpan formulir dengan ID dari Bisnis lain | Sistem | Ditolak seperti ID yang tidak ada | AC-17 | n/a |
| 5 | Pakai SKU atau kode yang sama dengan Bisnis lain | Staf | Diterima | AC-18 | n/a |
| 6 | Baca audit log | Pemilik | Hanya kejadian di Bisnisnya | AC-23 | n/a |

**J4. Memesan, melihat, dan membayar** (tamu dan pelanggan, tanpa login)

| # | Step | Actor | What they see or do | AC | Weak point |
|---|---|---|---|---|---|
| 1 | Pindai QR meja | Tamu | Menu outlet itu, dengan nama dan pengaturan Bisnisnya | AC-20 | n/a |
| 2 | Buka layar pesanan siap, invoice, atau portal | Tamu, pelanggan | Sama seperti sekarang | AC-20 | n/a |
| 3 | Bayar lewat Midtrans atau Xendit | Tamu, pelanggan | Uang masuk ke akun gateway Bisnis itu, dan penjualan menjadi lunas | AC-21 | n/a |
| 4 | Pemberitahuan pembayaran palsu | Sistem | Ditolak; tidak ada data yang berubah | AC-21 | n/a |

**J5. Mengelola platform** (operator platform, bila diperlukan)

| # | Step | Actor | What they see or do | AC | Weak point |
|---|---|---|---|---|---|
| 1 | Buat akun operator | Pengelola server | Menjalankan perintah artisan | AC-24 | n/a |
| 2 | Lihat daftar Bisnis | Operator | Nama, jenis usaha, tanggal daftar, dan status | AC-25 | n/a |
| 3 | Coba buka data sebuah Bisnis | Sistem | 404 | AC-25 | Masalah pelanggan tidak bisa dilihat langsung oleh operator |
| 4 | Tangguhkan Bisnis | Operator | Konfirmasi, lalu status menjadi Ditangguhkan | AC-26, AC-28, AC-29 | Tamu sedang memesan saat itu (lihat Q6 dan Q7) |
| 5 | Aktifkan kembali | Operator | Status kembali seperti semula | AC-27, AC-28 | n/a |
| 6 | User biasa membuka halaman operator | Sistem | 404 | AC-30 | n/a |

**J6. Berjualan offline di perangkat bersama** (kasir)

| # | Step | Actor | What they see or do | AC | Weak point |
|---|---|---|---|---|---|
| 1 | Jual saat koneksi putus | Kasir Bisnis A | Penjualan antre di perangkat, seperti sekarang | AC-31 | n/a |
| 2 | Logout dengan penjualan yang belum tersinkron | Kasir Bisnis A | Peringatan "Ada X penjualan belum tersinkron" | AC-32 | Kasir mengabaikan peringatan |
| 3 | Login di perangkat yang sama | Kasir Bisnis B | Tidak melihat dan tidak mengirim penjualan Bisnis A | AC-31 | n/a |
| 4 | Login lagi | Kasir Bisnis A | Antreannya masih ada dan tersinkron | AC-31 | n/a |

**J7. Rilis ke instalasi yang sudah berjalan** (Pemilik lama dan sistem)

| # | Step | Actor | What they see or do | AC | Weak point |
|---|---|---|---|---|---|
| 1 | Migrasi berjalan | Sistem | Semua data menjadi milik Bisnis pertama | AC-33 | Migrasi lama pada tabel besar (R3) |
| 2 | Login setelah rilis | Pemilik dan staf lama | Semua sama seperti sebelumnya; tidak diminta verifikasi email | AC-33 | n/a |
| 3 | Perintah terjadwal malam pertama | Sistem | Berjalan untuk tiap Bisnis | AC-22 | n/a |
| 4 | Pengembang menambah tabel baru | CI | Gagal bila tabel tidak punya `business_id` dan tidak terdaftar sebagai tabel global | AC-34 | n/a |

### Flow

```mermaid
flowchart TD
    A[Buka halaman daftar] --> B[Isi wizard dan kirim]
    B --> C{Isian valid, bukan bot, email belum terpakai?}
    C -->|tidak| D[Tampilkan galat, tidak ada yang tersimpan]
    D --> B
    C -->|ya| E[Buat Bisnis, Pemilik, cabang, role dan pengaturan default]
    E --> F[Kirim email verifikasi]
    F --> G{Tautan diklik dan masih berlaku?}
    G -->|tidak| H[Halaman verifikasi, kirim ulang]
    H --> F
    G -->|ya| I[Bisnis Aktif, masuk dashboard]
    I --> J[Pemilik menambah role dan staf]
    J --> K[Permintaan staf: Bisnis diambil dari user yang login]
    K --> L{Bisnis ditangguhkan?}
    L -->|ya| M[Web: keluar dengan pesan. API: 403]
    L -->|tidak| N{Data milik Bisnis ini?}
    N -->|tidak| O[404]
    N -->|ya| P[Tampilkan atau simpan]
```

### States

```mermaid
stateDiagram-v2
    [*] --> MenungguVerifikasi: Pemilik mengirim wizard
    [*] --> Aktif: data lama saat rilis (Bisnis pertama)
    MenungguVerifikasi --> Aktif: Pemilik memverifikasi email
    MenungguVerifikasi --> Ditangguhkan: operator menangguhkan
    Aktif --> Ditangguhkan: operator menangguhkan
    Ditangguhkan --> Aktif: operator mengaktifkan, email sudah terverifikasi
    Ditangguhkan --> MenungguVerifikasi: operator mengaktifkan, email belum terverifikasi
```

## Stakeholders

| Party | Role in the flow | What they care about | What they decide |
|---|---|---|---|
| Pemilik produk (@radityaaa43) | Pengambil keputusan REQ (menunggu Q4) | Banyak Bisnis dalam satu aplikasi, tanpa data bocor | Isi REQ ini dan perubahannya |
| Pemilik Bisnis | Mendaftar, mengatur Bisnis, user, dan role | Mulai cepat, data usahanya tidak terlihat orang lain | Role, izin, dan pengaturan Bisnisnya |
| Staf (kasir, manajer, dapur, gudang) | Bekerja di satu Bisnis | Cara kerja tidak berubah | n/a |
| Tamu dan pelanggan | Memesan, melihat invoice, membayar | QR dan tautan lama tetap berfungsi | n/a |
| Operator platform | Melihat daftar Bisnis, menangguhkan | Platform tidak disalahgunakan | Bisnis mana yang ditangguhkan |

## Acceptance criteria

### Pendaftaran

- **AC-01:** Given calon Pemilik di halaman daftar, when ia mengirim wizard yang valid, then dalam satu transaksi database terbentuk: Bisnis; user dengan role Pemilik di Bisnis itu; outlet dan gudang `PUSAT`; 1 sampai 10 cabang beserta gudangnya; kategori awal; unit default; stasiun "Dapur"; salinan role default; dan pengaturan default. Email verifikasi terkirim, dan halaman "Cek email untuk verifikasi" tampil.
- **AC-02:** Given isian wizard tidak valid, terdeteksi `bot.guard`, atau melewati batas throttle, when dikirim, then pendaftar melihat penyebabnya dan tidak ada data yang tersimpan. Bila pembuatan gagal di tengah jalan, tidak ada Bisnis setengah jadi.
- **AC-03:** Given email sudah dipakai user mana pun di platform, when dipakai untuk mendaftar, then pendaftar melihat "Email sudah terdaftar." tanpa nama atau petunjuk tentang Bisnis lain.
- **AC-04:** Given Pemilik belum memverifikasi email, when ia login, then ia hanya melihat halaman "Cek email untuk verifikasi" dengan tombol kirim ulang (dibatasi throttle). Halaman dashboard mengarahkannya ke halaman itu, dan API menjawab 403.
- **AC-05:** Given tautan verifikasi yang masih berlaku, when diklik, then Bisnis menjadi Aktif dan Pemilik masuk ke dashboard. Tautan yang kedaluwarsa atau diubah ditolak dengan pesan dan tombol kirim ulang. Tautan yang diklik dua kali tidak menimbulkan galat.
- **AC-06:** Given rilis ini, then `/register` menjawab 404, registrasi lewat API tidak ada lagi, `AUTH_PUBLIC_REGISTRATION` dihapus dari konfigurasi dan dokumentasi, dan tautan daftar di halaman depan serta login menuju pendaftaran Bisnis.
- **AC-07:** Given dua orang mendaftar dengan email yang sama secara bersamaan, then hanya satu Bisnis yang terbentuk dan yang lain melihat "Email sudah terdaftar." (menunggu Q2)

### User dan role

- **AC-08:** Given Pemilik, when ia membuat, mengubah, atau menghapus role dan user, then perubahan hanya berlaku di Bisnisnya. Satu user bisa memegang beberapa role sekaligus. Dua Bisnis boleh punya role bernama sama dengan izin berbeda, dan perubahan pada yang satu tidak memengaruhi yang lain.
- **AC-09:** Given Pemilik memberi izin kelola user atau role ke role lain, when pemegang role itu membuka halaman Users atau Role, then ia bisa mengelolanya sebatas izin yang diberikan. Tanpa izin itu, menu tidak tampil dan server menjawab 403.
- **AC-10:** Given user yang bukan Pemilik, when ia membuat atau mengubah user, then role Pemilik tidak tersedia di pilihan, dan server menolak permintaan yang memuatnya, di web dan API.
- **AC-11:** Given user yang bukan Pemilik, when ia membuat atau mengubah role dengan izin yang tidak ia punya, atau memberi role yang memuat izin seperti itu, then server menolak di web dan API, dan data tidak berubah.
- **AC-12:** Given sebuah Bisnis punya satu Pemilik, when Pemilik itu dihapus dari halaman Users, dicabut role Pemiliknya, atau menghapus akunnya sendiri di halaman profil, then ditolak dengan pesan "Pemilik terakhir tidak dapat dihapus." Pemilik di Bisnis lain tidak ikut dihitung.
- **AC-13:** Given UI menampilkan role `super-admin`, then teksnya "Pemilik" (Indonesia) atau "Owner" (Inggris). Role ini tidak bisa diubah atau dihapus.
- **AC-14:** Given email sudah dipakai di Bisnis mana pun, when staf baru ditambahkan atau email staf diubah ke email itu, then muncul "Email sudah terdaftar." tanpa menyebut Bisnis lain.

### Pemisahan data

- **AC-15:** Given user Bisnis B, when ia membuka daftar, pencarian, pilihan di formulir, dashboard, notifikasi, laporan, ekspor, atau PDF di modul mana pun, then hanya data Bisnis B yang ikut tampil dan terhitung. Alamat langsung ke data Bisnis A menjawab 404, termasuk untuk Pemilik Bisnis B.
- **AC-16:** Given token API milik user Bisnis B, when dipakai di endpoint mana pun, then aturannya sama dengan AC-15.
- **AC-17:** Given user Bisnis B mengirim formulir, impor, atau sinkronisasi yang memuat ID milik Bisnis A (produk, gudang, pelanggan, role, dan lainnya), then server menolaknya dengan pesan yang sama seperti ID yang tidak ada, dan data kedua Bisnis tidak berubah.
- **AC-18:** Given Bisnis A punya SKU `KOPI-01`, when Bisnis B menyimpan SKU `KOPI-01`, then diterima. Duplikat di dalam satu Bisnis tetap ditolak. Aturan yang sama berlaku untuk semua kode di decision 12 yang unik per Bisnis.
- **AC-19:** Given Bisnis B mengubah pengaturan apa pun (nama, logo, pajak, struk, payment gateway, loyalty, stasiun dapur), then Bisnis A tidak berubah. Pengaturan yang belum diisi memakai nilai default, dan tidak pernah memakai nilai milik Bisnis lain.
- **AC-20:** Given tautan publik yang sah (menu QR, status pesanan, layar pesanan siap, invoice yang dibagikan, portal), when dibuka tanpa login, atau oleh user yang login di Bisnis lain, then tampil data dan pengaturan Bisnis pemilik tautan itu saja. Bentuk URL tidak berubah.
- **AC-21:** Given pemberitahuan dari Midtrans atau Xendit di URL yang ada sekarang, then sistem mencari pesanannya, memakai kunci Bisnis pemilik pesanan untuk memeriksa keasliannya, dan hanya mengubah penjualan itu. Pemberitahuan yang ditandatangani dengan kunci Bisnis lain ditolak 403 tanpa perubahan data. Pemberitahuan yang datang dua kali tidak mencatat pembayaran dua kali. Nomor invoice penjualan dijamin unik se-platform oleh database.
- **AC-22:** Given beberapa Bisnis, when perintah terjadwal berjalan (kedaluwarsa transaksi, reorder, segmen dan pengingat CRM, pemulihan dapur), then tiap Bisnis diproses dengan data, pengaturan, dan Pemiliknya sendiri. Kegagalan di satu Bisnis dicatat dan Bisnis berikutnya tetap diproses. Bisnis yang ditangguhkan dilewati dan diproses lagi setelah diaktifkan.
- **AC-23:** Given audit log, then Pemilik hanya melihat kejadian di Bisnisnya. Login gagal dengan email yang tidak dikenal tidak tampil di Bisnis mana pun.

### Operator platform

- **AC-24:** Given pengelola server, when ia menjalankan perintah artisan pembuat operator, then terbentuk user tanpa Bisnis dengan akses operator. Tidak ada cara membuat operator lewat halaman web atau API.
- **AC-25:** Given operator login, then ia melihat daftar Bisnis (nama, jenis usaha, tanggal daftar, status) dengan pencarian. Ia tidak punya menu lain, dan setiap alamat dashboard atau API milik Bisnis menjawab 404.
- **AC-26:** Given operator menangguhkan sebuah Bisnis dan mengonfirmasinya, then: sesi web semua user Bisnis itu keluar pada permintaan berikutnya; login ditolak dengan pesan "Bisnis ini sedang ditangguhkan. Hubungi pengelola platform."; API menjawab 403; menu QR dan layar pesanan siap menampilkan "Tidak tersedia". Data tidak berubah.
- **AC-27:** Given operator mengaktifkan kembali Bisnis, then statusnya kembali seperti sebelum ditangguhkan, user bisa login, tautan publik berfungsi, dan data sama seperti saat ditangguhkan.
- **AC-28:** Given operator menangguhkan atau mengaktifkan Bisnis, then log platform mencatat siapa, Bisnis mana, aksi apa, dan kapan. Log ini hanya terlihat oleh operator.
- **AC-29:** Given kasir sedang checkout saat Bisnisnya ditangguhkan, then checkout yang sudah diterima server selesai utuh dan permintaan berikutnya ditolak. (menunggu Q2)
- **AC-30:** Given user sebuah Bisnis, termasuk Pemilik, when ia membuka halaman operator, then server menjawab 404 dan menunya tidak tampil.

### POS offline

- **AC-31:** Given penjualan Bisnis A masih antre di perangkat, when user Bisnis B login di perangkat itu, then ia tidak melihat, tidak mengirim, dan tidak menghapus penjualan itu, dan tidak melihat produk atau pelanggan Bisnis A yang tersimpan di perangkat. Saat user Bisnis A login lagi, antreannya masih ada dan tersinkron ke Bisnis A. (menunggu Q1)
- **AC-32:** Given kasir logout dengan penjualan yang belum tersinkron, then muncul peringatan "Ada X penjualan belum tersinkron" sebelum logout dilanjutkan. (menunggu Q1)

### Rilis, bahasa, aksesibilitas

- **AC-33:** Given instalasi yang sudah berisi data, when rilis dijalankan, then semua data menjadi milik satu Bisnis yang berstatus Aktif, dan jumlah baris tiap tabel sama sebelum dan sesudahnya. User lama tetap bisa login dengan role, izin, dan outlet yang sama tanpa verifikasi email. Token API, QR yang sudah dicetak, tautan invoice, dan URL webhook tetap berfungsi.
- **AC-34:** Given pull request menambah tabel tanpa `business_id`, when CI berjalan, then CI gagal dan menyebut nama tabelnya, kecuali tabel itu ada di daftar tabel global.
- **AC-35:** Given semua teks baru (pendaftaran, verifikasi, galat, halaman operator, penangguhan), then tersedia dalam bahasa Indonesia dan Inggris. Isian formulir punya label, galat terbaca screen reader, dan status Bisnis tidak hanya dibedakan dengan warna. (bahasa menunggu Q4)

**Edge cases:**

- Offline (POS): AC-31, AC-32.
- Split payment, stok kurang, pembatalan sebelum bayar, refund setelah bayar, tutup shift dengan pekerjaan terbuka: alurnya tidak berubah, hanya dibatasi ke satu Bisnis (AC-15 sampai AC-17).
- Pembayaran gagal atau kedaluwarsa: AC-21, AC-22. Pembayaran yang masuk saat Bisnis ditangguhkan: Q6.
- Izin ditolak (UI dan server): AC-09, AC-10, AC-11, AC-30.
- Dua user bersamaan: AC-07, AC-29.
- Data lama saat rilis: AC-33.
- Kejadian terlambat atau dua kali: AC-05 (tautan verifikasi), AC-21 (webhook).
- Master data dihapus atau diganti nama saat dipakai: tidak berubah; hanya terlihat di Bisnisnya (AC-15).
- Aksi yang sama dari kanal lain (web, API, QR, portal): AC-10, AC-11, AC-16, AC-20.
- Yang dilihat outlet lain: aturan antar-outlet di dalam satu Bisnis tidak berubah. Pelanggan tetap dipakai bersama oleh outlet satu Bisnis, dan tidak antar-Bisnis (AC-15).
- Teks baru id/en: AC-35.
- Tempat field baru tampil: tidak ada field baru di struk, invoice, atau laporan. Nama Bisnis memakai nama toko yang sudah ada. Status Bisnis hanya tampil di halaman operator.
- Uang di layar: n/a — tidak ada instruksi uang baru.

## Business rules

- **Money:** pembayaran masuk ke akun gateway atau rekening Bisnis pemilik penjualan. Aturan lunas, piutang, selisih kas, dan pembulatan tidak berubah.
- **Stock:** aturan stok tidak berubah. Transfer hanya bisa antar-gudang dalam satu Bisnis.
- **Permissions:** daftar izin sama untuk semua Bisnis, sedangkan role dan isinya diatur tiap Bisnis. Pemilik punya semua izin di Bisnisnya. Izin tidak bisa diberikan oleh orang yang tidak memilikinya (AC-10, AC-11).
- **Settings:** per Bisnis, dan per outlet untuk pengaturan yang sekarang sudah per outlet. Diubah oleh pemegang izin pengaturan di Bisnis itu.

## Non-functional requirements

- **Speed:** halaman POS dan checkout tidak melambat secara terasa dibanding sebelum rilis. Indeks data Bisnis diawali `business_id`. Angka pembandingnya diukur di tiket pertama sebelum perubahan.
- **Reliability:** pembuatan Bisnis berlaku seluruhnya atau tidak sama sekali. Bila mail server mati, Bisnis tetap tersimpan dan Pemilik bisa meminta kirim ulang.
- **Security:** Bisnis tidak pernah diambil dari isian pengguna. Kode yang berjalan tanpa Bisnis yang jelas gagal dan tidak mengembalikan data semua Bisnis. Setiap modul punya tes yang membuktikan Bisnis B mendapat 404 untuk data Bisnis A di web, API, dan halaman publik.
- **Audit:** perubahan user, role, dan pengaturan tetap tercatat per Bisnis. Pendaftaran dan aksi operator tercatat di log platform. Kata sandi, token, dan kunci gateway tidak pernah masuk log.
- **Language and accessibility:** AC-35.

## Data and integrations

- **Data:** tabel baru untuk Bisnis (nama, jenis usaha, waktu ditangguhkan) dan log platform. Kolom `business_id` ditambahkan ke setiap tabel yang menyimpan data Bisnis; pada `users` nilainya kosong untuk operator. Data lama diisi dengan Bisnis pertama. Indeks unik di decision 12 diawali `business_id`, dan `transactions.invoice` mendapat indeks unik.
- **Status Bisnis** dihitung dari dua hal: waktu verifikasi email Pemilik yang mendaftar dan waktu ditangguhkan.
- **Integrations:** Midtrans dan Xendit tetap memakai URL webhook yang ada, dengan kunci per Bisnis. Mail server menjadi wajib di produksi dan demo. WhatsApp: lihat Q8.

## Success metrics

Ketiganya menunggu Q3.

- **Bisnis baru terverifikasi:** jumlah Bisnis yang email Pemiliknya terverifikasi pada minggu itu; sumber `users.email_verified_at`; per minggu, WIB. Baseline 0.
- **Tingkat verifikasi:** Bisnis yang terverifikasi dalam 7 hari sejak daftar ÷ semua Bisnis yang mendaftar pada minggu itu; sumber tabel Bisnis dan `users`; per minggu, WIB. Baseline diukur setelah rilis.
- **Kebocoran data antar-Bisnis:** jumlah laporan bug yang terbukti; sumber issue GitHub; per bulan. Target 0.

## Out of scope

- Langganan, penagihan, dan batas pemakaian per Bisnis.
- Penghapusan Bisnis dan ekspor data Bisnis.
- Satu user di beberapa Bisnis.
- Subdomain atau domain sendiri per Bisnis.
- Operator masuk sebagai user Bisnis.
- Pembersihan otomatis pendaftar yang tidak pernah verifikasi.
- Laporan gabungan beberapa Bisnis.

## Risks and assumptions

| Risk | Impact | Mitigation |
|---|---|---|
| R1. Satu query, aturan validasi, atau cache lupa dibatasi ke satu Bisnis | Data Bisnis lain terlihat atau berubah | Penyaringan otomatis di model, gagal bila tanpa Bisnis, tes per modul, cek CI (AC-15, AC-17, AC-34) |
| R2. Pendaftaran dibuka sebelum semua modul terpisah | Bisnis baru melihat data Bisnis pertama | Pendaftaran menjadi potongan setelah pemisahan data selesai |
| R3. Migrasi mengubah hampir semua tabel sekaligus | Rilis lama, atau gagal di tengah | Coba di salinan data demo, cadangkan database sebelum rilis, bandingkan jumlah baris (AC-33) |
| R4. Email verifikasi tidak sampai | Pemilik tidak bisa masuk | Tombol kirim ulang; metrik tingkat verifikasi |
| R5. Pendaftaran terbuka dipakai untuk spam | Banyak Bisnis palsu | `bot.guard`, throttle, verifikasi email, penangguhan oleh operator |
| R6. Satu Bisnis dengan data besar memperlambat yang lain | POS lambat untuk semua | Indeks diawali `business_id`; pantau query lambat |

- [assumption] Instalasi baru yang masih kosong juga memakai halaman daftar. Wizard `/setup` satu kali tidak dipakai lagi dan alamatnya mengarah ke halaman daftar.
- [assumption] Staf yang dibuat Pemilik tidak perlu memverifikasi email.
- [assumption] Kode voucher dan slug segmen pelanggan juga unik per Bisnis, mengikuti decision 12.
- [assumption] User yang bukan Pemilik tidak bisa mengubah atau menghapus akun Pemilik, karena mengganti kata sandinya sama dengan mengambil alih role Pemilik (mengikuti decision 19).

## Open questions

Semua diputuskan oleh @radityaaa43. Saran ditulis di tiap pertanyaan. REQ ini tetap `draft` sampai semuanya dijawab.

- **Q1:** Data POS offline di perangkat ditandai per Bisnis, dan logout dengan penjualan yang belum tersinkron memunculkan peringatan? Saran: ya (AC-31, AC-32). `?`
- **Q2:** Aksi bersamaan: pendaftaran dengan email yang sama hanya berhasil satu, dan checkout yang sudah diterima server diselesaikan saat Bisnis ditangguhkan? Saran: ya (AC-07, AC-29). `?`
- **Q3:** Ketiga metrik di Success metrics dipakai? Saran: ya. `?`
- **Q4:** @radityaaa43 menjadi pengambil keputusan REQ ini, dan semua teks baru tersedia dalam bahasa Indonesia dan Inggris? Saran: ya. `?`
- **Q5:** Nomor PO, penerimaan barang, retur supplier, dan transfer sekarang berurutan per hari (`PO-20261223-0001`). Bila unik se-platform seperti decision 12, nomor milik satu Bisnis akan melompat dan memperlihatkan volume Bisnis lain. Nomor dokumen dibuat unik per Bisnis, dan hanya nomor invoice penjualan yang unik se-platform? Saran: ya. `?`
- **Q6:** Tamu membayar tepat sebelum Bisnis ditangguhkan, lalu pemberitahuan dari gateway datang sesudahnya. Pembayaran itu tetap dicatat? Saran: ya, karena uangnya sudah diterima Bisnis. `?`
- **Q7:** Saat Bisnis ditangguhkan, invoice yang sudah dibagikan tetap bisa dilihat, sedangkan pembayaran baru lewat portal dan QR ditolak? Saran: ya. `?`
- **Q8:** Layanan WhatsApp hanya punya satu nomor untuk seluruh instalasi, jadi pesan Bisnis B akan terkirim dari nomor Bisnis A. Di versi ini WhatsApp hanya tersedia untuk Bisnis pertama, dan dukungan satu nomor per Bisnis menjadi REQ terpisah? Saran: ya. `?`

## Delivered by

- #805: REQ ini, ADR 0004, dan istilah glossary.
