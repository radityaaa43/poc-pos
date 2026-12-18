# REQ-012: Layar Pesanan Siap dan nomor antrean untuk pesanan di kasir

- **Status:** done
- **Owner:** @radityaaa43
- **Module:** module:sales
- **Updated:** 2026-12-18

## User stories

| # | Story | Journey | AC |
|---|---|---|---|
| US-1 | Sebagai **pelanggan** yang memesan di kasir lalu menunggu, saya ingin tahu kapan pesanan saya siap tanpa bertanya ke kasir, agar saya tidak berdiri di depan dapur atau salah ambil pesanan orang lain. | J2, J4 | AC-04, AC-13, AC-15, AC-22, AC-24 |
| US-2 | Sebagai **kasir**, saya ingin setiap pesanan di kasir langsung mendapat nomor antrean di struk, agar pelanggan punya pegangan dan saya tidak perlu memanggil nama atau mengingat pesanan. | J2 | AC-04, AC-05, AC-08, AC-11 |
| US-3 | Sebagai **staf dapur**, saya ingin nomor antrean tampil besar di kartu dan tiket dapur, agar saya menandai *Siap* pesanan yang benar dan pelanggan langsung terpanggil di layar. | J3 | AC-12, AC-15, AC-22 |
| US-4 | Sebagai **kasir atau pelayan**, saya ingin nomor hilang dari layar begitu saya menekan *Serahkan*, agar layar tidak memanggil pesanan yang sudah diambil. | J3, J4 | AC-17, AC-18 |
| US-5 | Sebagai **pemilik atau manajer outlet**, saya ingin menyalakan fitur ini per outlet, mengatur format nomor, reset harian dan batas waktu, serta memasang layar di TV atau tablet tanpa membuka login kasir di tempat umum, agar saya mengontrol siapa yang bisa melihat dan mengubahnya. | J1 | AC-01, AC-02, AC-03, AC-26 |
| US-6 | Sebagai **pemilik**, saya ingin layar hanya menampilkan nomor, tanpa nama, menu, atau harga, agar data pelanggan tidak terlihat orang lain di ruangan. | J4, J5 | AC-13, AC-26 |
| US-7 | Sebagai **staf kasir atau dapur**, saya ingin layar tetap benar setelah koneksi putus atau dua layar menyala sekaligus, agar pelanggan tidak mendapat informasi yang salah. | J5 | AC-22, AC-28, AC-29 |

## Context

Pelanggan yang memesan di kasir (di tempat atau bawa pulang) menunggu tanpa tahu kapan pesanannya siap.
Kasir atau dapur memanggil **Nama pesanan** (field bebas, maksimal 20 karakter) atau menyebut nomor
invoice yang panjang. Dine-in lewat QR meja sudah punya halaman status di ponsel tamu
(`/dine-order/{accessToken}`, `Public/DineOrderStatus`, REQ-005), jadi tidak butuh fitur ini.

Yang sudah ada dan dipakai ulang (dibaca dari kode `origin/main` a38fa3ee, 2026-12-01):

- **Status item dapur** per item di `kitchen_items`: accepted → preparing → ready → served, plus
  cancelled dan not_collected (`app/Models/KitchenItem.php`). Tombol *Mulai buat*, *Siap*, *Serahkan*
  dan *Semua siap* / *Serahkan semua* memakai izin `dine-orders-prepare` dan `dine-orders-handover`
  (`routes/web/kitchen.php`, `KitchenController`, `KitchenItemService`). Izin ini diatur per toko.
- **Item masuk dapur** lewat `KitchenIntakeService`: *Bayar sekarang* setelah lunas, *Bayar Belakangan*
  langsung (REQ-003). Penjualan tanpa item yang perlu dibuat langsung dianggap diserahkan.
- **Layar Dapur** (`/dashboard/kitchen`, `Kitchen/Index.jsx`) memperbarui diri tiap 5 detik. Pesanan
  tambahan memakai nomor pesanan asalnya (`KitchenOrders`, `parent_transaction_id`). Stasiun dapur
  (REQ-006): satu pesanan bisa punya item di beberapa stasiun.
- **Jenis pesanan** `transactions.order_type`: `in_store`, `takeaway`, `delivery`. Pesanan meja
  (QR atau POS) punya `dine_orders`. Pesanan kasir tidak punya.
- **Pengaturan per outlet** lewat `Setting::getBoolForOutlet` / `setForOutlet`, diubah di
  `OutletController` dengan jejak audit (contoh `pay_later_enabled`, izin `outlets-update`).
- **Struk thermal** (`Receipt/ThermalReceipt.jsx`, `OrderName.jsx`) dan **POS offline** (antrean lokal
  yang disinkronkan oleh `PosApiController`; invoice dibuat server saat sinkron, kirim ulang mengembalikan
  penjualan yang sama). REQ-003 AC-14: penjualan offline tidak sampai ke dapur sampai sinkron.
- Belum ada: nomor antrean, layar publik untuk pelanggan, cara memasang layar tanpa login kasir,
  dan pengaturan "dapur nyala atau mati" per outlet (alur dapur selalu aktif; outlet hanya menentukan
  produk mana yang *Perlu dibuat di dapur*).

**Decisions** (each dated, with who decided):

1. Fitur ini untuk **pesanan kasir saja**: penjualan POS dengan jenis *di tempat* atau *bawa pulang*
   yang tidak punya pesanan meja. Pesanan meja, QR meja, dan *diantar* tidak mendapat nomor
   (business, 2026-12-01).
2. **Layar menampilkan dua kolom, "Sedang dibuat" dan "Siap diambil", hanya berisi nomor antrean.**
   Tanpa nama, menu, jumlah, harga, nomor invoice, atau *Nama pesanan* (business, 2026-12-01).
   Alasan: *Nama pesanan* bisa berisi nama pelanggan, dan layar dilihat semua orang di ruangan.
3. **Nomor antrean terpisah dari invoice dan Nama pesanan.** Pendek (misalnya A012), urut per outlet
   per hari, dan dicetak besar di struk. *Nama pesanan* tetap ada dan tidak tampil di layar
   (business, 2026-12-01).
4. **Pesanan "siap" bila semua item dapurnya siap, di semua stasiun** (REQ-006). Aturan: tidak ada
   item berstatus accepted atau preparing, dan masih ada minimal satu item ready yang belum
   diserahkan. Item yang sudah diserahkan atau dibatalkan tidak menahan (business, 2026-12-01).
5. **Layar membaca keadaan terkini dari server, bukan kejadian.** Setiap pembaruan menampilkan
   keadaan saat itu, jadi kejadian yang terlambat, ganda, atau terlewat saat koneksi putus tidak
   merusak layar. Pembaruan berkala (polling) seperti Layar Dapur, paling lambat 10 detik dari
   *Siap* (business, 2026-12-01; caranya diputuskan Tech Lead, lihat Q4).
6. **Nomor keluar dari layar** saat semua item diserahkan (*Serahkan* atau *Serahkan semua*), atau
   setelah batas waktu yang diatur per outlet (default 15 menit sejak siap). Batas waktu hanya
   menyembunyikan di layar pelanggan; pesanan tetap terbuka di Layar Dapur (business, 2026-12-01).
7. **Layar dipasang lewat tautan layar per outlet, bukan login kasir.** Pemilik atau manajer membuat
   "Layar" (nama, misalnya "TV depan"), mendapat tautan berisi token acak yang hanya sekali ditampilkan,
   membukanya di TV atau tablet, dan bisa mencabutnya kapan saja. Layar hanya bisa membaca nomor
   antrean outlet-nya (business, 2026-12-01; mekanisme token diputuskan Tech Lead, Q3).
8. **Pengaturan per outlet, default nonaktif:** nyalakan fitur, format nomor (awalan huruf 0 sampai 2
   karakter dan jumlah digit 2 sampai 4), jam reset harian (default 00:00 waktu lokal outlet),
   batas waktu "Siap diambil" (default 15 menit), dan bunyi saat nomor siap (default aktif).
   Mengubahnya memakai izin `outlets-update` (tidak ada izin baru) (business, 2026-12-01).
9. **Penjualan offline tidak mendapat nomor antrean** dan tidak tampil di layar. Kasir sudah diberi
   tahu bahwa dapur belum menerima pesanan (REQ-003 AC-14), jadi menyampaikannya langsung ke dapur dan
   pelanggan (business, 2026-12-01; lihat Q1).
10. **Nomor unik di antara pesanan yang masih terbuka** di outlet itu. Nomor **terpakai** selama
    pesanannya masih menunggu masuk dapur (menunggu bayar atau persetujuan) atau masih punya item dapur
    yang diterima, sedang dibuat, atau siap tapi belum diserahkan, paling lama 48 jam sejak penjualan
    dibuat. Tagihan yang tinggal piutang setelah semua item diserahkan, dan pembayaran gagal atau
    kedaluwarsa, tidak memegang nomor (business, 2026-12-01, #655 Q2). Bila nomor berikutnya masih terpakai (misalnya setelah putaran nomor), nomor itu
    dilewati. Bila tidak ada nomor yang bebas, checkout tetap berhasil, penjualan tidak mendapat nomor,
    dan kasir melihat pesan **Nomor antrean habis, pilih format dengan lebih banyak digit** (business,
    2026-12-01, peer review #653 dan #655 Q4).
11. **Kasir dan dapur melihat nomor yang sama**: Layar Dapur dan tiket dapur menampilkan nomor antrean
    besar di atas (REQ-004), agar staf menekan *Siap* pada pesanan yang tepat (business, 2026-12-01).
12. Tidak ada layanan berbayar, notifikasi WA atau SMS, dan pemanggilan nama. Bunyi hanya satu
    dentang bawaan, bukan suara yang menyebut nomor (business, 2026-12-01).

## Process

**Sekarang (as-is).**
1. Kasir menerima pesanan dan pembayaran di kasir, lalu transaksi selesai. Pesanan masuk Layar Dapur
   (REQ-003).
2. Kasir mengetik *Nama pesanan* (bisa kosong) atau pelanggan hanya menerima struk dengan nomor invoice.
3. Dapur menekan *Siap*. Tidak ada tampilan untuk pelanggan: kasir atau pelayan harus meneriakkan nama
   atau menyebut invoice, atau pelanggan datang bertanya.
4. Pesanan salah ambil atau menumpuk di jendela dapur karena pelanggan tidak tahu pesanannya sudah siap.

**Tujuan (to-be).**
1. Pemilik menyalakan fitur di outlet, memilih format nomor, dan membuat satu atau lebih Layar. Staf
   membuka tautan Layar di TV atau tablet (sekali per perangkat).
2. Kasir menyelesaikan pesanan. Struk mencetak **nomor antrean besar** (A012).
3. Begitu item masuk dapur (lunas, atau langsung untuk Bayar Belakangan), A012 muncul di kolom
   **Sedang dibuat**.
4. Dapur menekan *Siap* sampai semua item pesanan siap. A012 pindah ke **Siap diambil** dalam 10 detik,
   berbunyi, dan berkedip sebentar.
5. Pelanggan melihat nomornya dan mengambil di jendela. Kasir atau pelayan menekan *Serahkan semua*,
   dan A012 hilang dari layar. Kalau tidak ada yang menekan, A012 hilang sendiri setelah batas waktu.

## User journey and flow

### Journeys per role

**J1. Menyiapkan fitur dan layar** (pemilik atau manajer outlet, sekali per outlet, lalu bila perangkat diganti)

| # | Step | Actor | What they see or do | AC | Weak point |
|---|---|---|---|---|---|
| 1 | Buka pengaturan outlet, bagian **Layar Pesanan Siap** | Pemilik, manajer | Pengaturan fitur (nonaktif), format, jam reset, batas waktu, bunyi | AC-01, AC-02 | Peran tanpa `outlets-update` hanya melihat atau tidak melihat; server menolak |
| 2 | Nyalakan fitur dan atur format | Pemilik | Contoh nomor ("A001") berubah saat format diubah | AC-01 | Awalan dan digit diubah di tengah hari: nomor lama tetap tersimpan apa adanya (AC-31) |
| 3 | **Tambah layar**, beri nama | Pemilik | Tautan layar tampil sekali dengan tombol **Salin tautan** | AC-03 | Tautan hilang bila tidak disalin: buat ulang tautan |
| 4 | Buka tautan di browser TV atau tablet | Staf | Layar penuh dengan dua kolom kosong | AC-13, AC-24 | Bunyi baru aktif setelah satu sentuhan (batas browser): tombol **Nyalakan suara** |
| 5 | Layar hilang atau dicuri | Pemilik | Pemilik menekan **Cabut**; layar berhenti menampilkan data | AC-03, AC-26 | Tautan yang tersebar sebelum dicabut hanya membuka nomor antrean, bukan data pelanggan |

**J2. Pesanan di kasir** (kasir, pelanggan)

| # | Step | Actor | What they see or do | AC | Weak point |
|---|---|---|---|---|---|
| 1 | Kasir memasukkan pesanan di kasir (di tempat atau bawa pulang) dan menyelesaikan checkout | Kasir | Penjualan dibuat | AC-04 | Jenis *diantar*, pesanan meja, atau tanpa item dapur: tanpa nomor (AC-05) |
| 2 | Sistem memberi nomor antrean berikutnya | Sistem | Nomor tampil di layar kasir dan dicetak besar di struk | AC-04, AC-06, AC-07 | Dua kasir checkout bersamaan: tidak boleh ada nomor kembar |
| 3 | Pelanggan menerima struk | Pelanggan | Struk memuat "Nomor antrean A012" | AC-04 | Struk hilang: cetak ulang struk memuat nomor yang sama (AC-08) |
| 4 | Pembayaran belum lunas (QRIS menunggu, transfer, split sebagian) | Kasir, pelanggan | Nomor sudah di struk atau layar kasir, tapi belum tampil di layar pelanggan | AC-10 | Pelanggan menganggap nomornya sudah antre: kasir menunggu lunas dulu |
| 5 | Pembayaran gagal atau kedaluwarsa | Kasir | Status *Pembayaran gagal* (REQ-003 AC-19); nomor tidak pernah tampil | AC-10 | Nomor terlewat di urutan: diterima |
| 6 | Kasir menjual saat offline | Kasir | Pesan dapur belum menerima pesanan (REQ-003 AC-14), struk tanpa nomor antrean | AC-11 | Pelanggan menunggu tanpa nomor: kasir menyampaikan langsung |
| 7 | Pelanggan menambah item sebelum selesai | Kasir | Pesanan tambahan memakai nomor yang sama | AC-09 | Nomor yang sudah *Siap* kembali ke *Sedang dibuat* (AC-16) |

**J3. Dapur dan serah terima** (staf dapur, kasir atau pelayan)

| # | Step | Actor | What they see or do | AC | Weak point |
|---|---|---|---|---|---|
| 1 | Pesanan masuk Layar Dapur | Staf dapur | Kartu pesanan dengan nomor antrean besar, tiket mencetak nomor yang sama | AC-12 | Nomor tidak ada (offline, QR): kartu memakai Nama pesanan atau invoice seperti sekarang |
| 2 | Tekan *Mulai buat* dan *Siap* per item, atau *Semua siap* | Staf dapur | Item berstatus ready; kartu berubah | AC-15 | Stasiun lain belum siap: nomor belum pindah |
| 3 | Semua item di semua stasiun siap | Sistem | Nomor pindah ke **Siap diambil** dalam 10 detik | AC-15, AC-22 | Satu stasiun tak dijaga: nomor tertahan di *Sedang dibuat* sampai batas tampil |
| 4 | Kasir atau pelayan menekan *Serahkan* atau *Serahkan semua* | Kasir, pelayan | Pesanan *completed* bila lunas; nomor hilang dari layar | AC-17 | Dua orang menekan bersamaan: yang kedua ditolak dengan pesan (REQ-003 AC-23) |
| 5 | Tidak ada yang menekan *Serahkan* | Sistem | Setelah batas waktu nomor hilang dari layar pelanggan, kartu tetap di Layar Dapur | AC-18 | Pelanggan datang sesudah nomor hilang: kasir mencari lewat Layar Dapur |

**J4. Pelanggan menunggu dan mengambil** (pelanggan)

| # | Step | Actor | What they see or do | AC | Weak point |
|---|---|---|---|---|---|
| 1 | Pelanggan melihat layar | Pelanggan | Nomornya di **Sedang dibuat** | AC-13, AC-14 | Pelanggan tanpa struk: kasir mencarikan nomor |
| 2 | Nomor pindah ke **Siap diambil** | Pelanggan | Nomor besar, berkedip dan berdentang sebentar | AC-15, AC-23 | Tidak melihat layar: dentang membantu, bukan satu-satunya sinyal |
| 3 | Pelanggan mengambil di jendela | Pelanggan | Nomor hilang setelah *Serahkan* | AC-17 | Mengambil sebelum *Serahkan*: tetap tampil sampai staf menekan atau batas waktu |
| 4 | Pelanggan tidak mengambil | Pelanggan | Nomor hilang setelah batas waktu | AC-18 | Pesanan tetap ada di Layar Dapur |

**J5. Layar bermasalah** (staf, pemilik)

| # | Step | Actor | What they see or do | AC | Weak point |
|---|---|---|---|---|---|
| 1 | Koneksi internet putus | Staf | Layar menampilkan **Koneksi terputus**, data terakhir diredupkan | AC-28 | Data lama bisa menyesatkan: peringatan terlihat jelas |
| 2 | Koneksi pulih | Sistem | Layar memuat keadaan terkini sendiri, tanpa muat ulang | AC-28 | Banyak nomor siap sekaligus: satu dentang saja |
| 3 | Layar dicabut atau token salah | Staf | **Layar ini sudah tidak aktif**, tanpa data | AC-26 | Tampil salah di TV: buat tautan baru |
| 4 | Fitur dimatikan atau outlet nonaktif | Staf | **Layar pesanan siap dimatikan untuk outlet ini** | AC-27 | Kasir dan dapur tidak terpengaruh |
| 5 | Dua layar menyala | Staf | Keduanya menampilkan isi yang sama | AC-29 | Perbedaan sampai 10 detik antar layar diterima |

**J6. Pembatalan dan shift** (kasir, manajer)

| # | Step | Actor | What they see or do | AC | Weak point |
|---|---|---|---|---|---|
| 1 | Item diretur (sebagian atau penuh) setelah dibayar | Kasir | Item dibatalkan keluar dari hitungan; nomor pindah atau hilang | AC-19 | Nomor tidak menampilkan "dibatalkan" (privasi) |
| 2 | Pesanan *Bayar sekarang* belum lunas saat shift ditutup | Kasir | Pesanan dibatalkan otomatis (REQ-003 AC-20); nomor tidak pernah tampil | AC-10 | — |
| 3 | Shift ditutup paksa dengan item belum diserahkan | Manajer | Item *Tidak diambil*; nomor hilang dari layar | AC-20 | Nomor lama hilang tiba-tiba: diterima |

### Flow

```mermaid
flowchart TD
    A[Kasir menyelesaikan checkout] --> B{Fitur menyala dan sale kasir di tempat atau bawa pulang?}
    B -->|Tidak: meja, QR, diantar, atau mati| Z[Tanpa nomor, perilaku lama]
    B -->|Ya| C{Online dan ada item Perlu dibuat di dapur?}
    C -->|Offline| O[Tanpa nomor, kasir sampaikan ke dapur]
    C -->|Tanpa item dapur| Z
    C -->|Ya| D[Ambil nomor berikutnya, lewati nomor yang masih terbuka]
    D --> E[Nomor di struk, layar kasir, dan kartu dapur]
    E --> F{Item masuk dapur?}
    F -->|Belum lunas, gagal, atau kedaluwarsa| G[Tidak tampil di layar pelanggan]
    G -->|Lunas| H
    F -->|Lunas atau Bayar Belakangan| H[Sedang dibuat]
    H --> I{Semua item di semua stasiun siap?}
    I -->|Belum| H
    I -->|Ya| J[Siap diambil: berbunyi dan berkedip]
    J -->|Item tambahan masuk| H
    J -->|Serahkan semua, atau batas waktu| K[Hilang dari layar]
    H -->|Semua item dibatalkan, retur penuh, atau Tidak diambil| K
```

### States

Status nomor antrean di layar. Status item dapur tidak berubah dari REQ-003 (accepted, preparing,
ready, served, cancelled, not_collected). Status di bawah **diturunkan** dari status item, tidak
disimpan.

```mermaid
stateDiagram-v2
    [*] --> Diberikan: checkout kasir online
    Diberikan --> Tersembunyi: belum ada item di dapur (belum lunas atau gagal)
    Tersembunyi --> SedangDibuat: item masuk dapur
    Diberikan --> SedangDibuat: Bayar Belakangan, langsung
    SedangDibuat --> SiapDiambil: semua item siap di semua stasiun
    SiapDiambil --> SedangDibuat: item tambahan masuk dapur
    SiapDiambil --> Selesai: Serahkan semua (semua item served)
    SiapDiambil --> Selesai: batas waktu lewat
    SedangDibuat --> Selesai: semua item dibatalkan, Tidak diambil, atau lewat batas tampil 2 jam
    Tersembunyi --> Selesai: pesanan dibatalkan (gagal, kedaluwarsa, tutup shift)
    Selesai --> [*]
```

Status Layar (perangkat): *Aktif* → *Dicabut* (oleh pemilik; final). **Buat ulang tautan** mencabut
tautan lama dan menerbitkan tautan baru untuk Layar yang sama.

## Stakeholders

| Party | Role in the flow | What they care about | What they decide |
|---|---|---|---|
| Pemilik usaha | Menyalakan fitur, mengatur format, batas waktu, dan Layar | Pelanggan tidak bingung; data pelanggan tidak terbuka | Semua aturan bisnis REQ ini; siapa boleh memasang layar |
| Manajer outlet | Memasang dan mencabut Layar, bila diberi izin | Layar jalan sepanjang jam buka | Per kejadian, dalam izinnya |
| Kasir | Menyelesaikan pesanan, menyerahkan | Cepat, tidak berteriak memanggil | — |
| Staf dapur | Menandai *Siap* | Nomor jelas di kartu dan tiket | — |
| Pelayan | Menyerahkan di jendela | Tahu nomor mana yang siap | — |
| Pelanggan | Menunggu dan mengambil | Tahu kapan pesanan siap, privasi | — |
| Tech Lead | Mekanisme token, pembaruan layar, penomoran bebas tabrakan | Beban server kecil, tanpa infrastruktur baru | Semua keputusan teknis |

## Acceptance criteria

### Pengaturan dan Layar

- **AC-01:** Given pemilik atau manajer dengan izin `outlets-update` membuka pengaturan outlet, when
  ia menyalakan fitur dan mengatur awalan (0 sampai 2 huruf), jumlah digit (2 sampai 4), jam reset
  harian, batas waktu *Siap diambil* (1 sampai 120 menit), dan bunyi, then pengaturan tersimpan per
  outlet, pratinjau nomor memakai format itu, dan audit log mencatat siapa, kapan, nilai lama, dan
  nilai baru. Default semua outlet: fitur nonaktif, tanpa awalan, 3 digit, reset 00:00, 15 menit,
  bunyi aktif.
- **AC-02:** Given pengguna tanpa izin `outlets-update`, when ia membuka pengaturan Layar Pesanan Siap
  atau mengirim perubahannya, then tombol tidak tampil dan server menolak permintaan (403).
- **AC-03:** Given fitur menyala, when pengguna berizin menambah Layar dengan nama (unik per outlet)
  dan bahasa (Indonesia atau Inggris), maksimal 10 Layar per outlet, then tautan Layar tampil **sekali** dengan **Salin tautan**, daftar Layar
  menampilkan nama, status, dan waktu terakhir terhubung, serta tombol **Cabut** dan **Buat ulang
  tautan**. Mencabut atau membuat ulang tautan memutus Layar lama paling lambat 10 detik, dan audit log
  mencatat siapa, kapan, dan Layar mana, tanpa nilai token.

### Nomor antrean

- **AC-04:** Given fitur menyala di outlet, when kasir menyelesaikan penjualan online dengan jenis
  *di tempat* atau *bawa pulang*, tanpa pesanan meja, dan minimal satu item *Perlu dibuat di dapur*,
  then penjualan mendapat nomor antrean berikutnya dengan format outlet, tampil di layar kasir,
  daftar dan detail penjualan, dan tercetak besar di struk thermal ("Nomor antrean A012"). Struk A4, invoice
  publik, dan portal pelanggan tidak memuat nomor.
- **AC-05:** Given pesanan meja (QR atau POS), jenis *diantar*, penjualan API tanpa jenis pesanan, penjualan tanpa item yang perlu
  dibuat di dapur, atau outlet yang fiturnya nonaktif, when penjualan dibuat, then tidak ada nomor
  antrean dan perilaku struk, Layar Dapur, dan layar pelanggan tidak berubah.
- **AC-06:** Given outlet dengan fitur menyala, when beberapa penjualan dibuat dalam satu hari, then
  nomor naik satu per penjualan mulai dari 1 (diisi nol sesuai jumlah digit), per outlet, dan kembali ke 1
  saat jam reset berikutnya (waktu lokal outlet). Setelah nomor tertinggi (misalnya 999), urutan
  kembali ke 1 dan nomor yang masih terpakai dilewati (keputusan 10).
- **AC-07:** Given dua kasir mengakhiri checkout di outlet yang sama hampir bersamaan, atau nomor
  berikutnya masih dipakai pesanan yang belum selesai, when nomor diberikan, then tidak ada dua pesanan
  terbuka dengan nomor sama di outlet itu, dan nomor yang masih terpakai (keputusan 10) dilewati. Bila
  tidak ada nomor yang bebas, checkout tetap berhasil tanpa nomor dan kasir melihat pesan **Nomor
  antrean habis, pilih format dengan lebih banyak digit**.
- **AC-08:** Given checkout yang diulang (ketuk ganda atau kirim ulang), penjualan yang disinkronkan
  dua kali, atau struk yang dicetak ulang, when sistem memprosesnya, then penjualan tetap satu dan
  nomornya tetap sama, tidak ada nomor baru.
- **AC-09:** Given pesanan bernomor yang belum selesai, when kasir menambah item lewat **Tambah
  pesanan** (REQ-003 AC-21), then pesanan tambahan memakai nomor pesanan asal dan tidak mengambil
  nomor baru.
- **AC-10:** Given pesanan *Bayar sekarang* yang belum lunas (transfer belum dikonfirmasi, gateway
  menunggu, split sebagian), gagal, kedaluwarsa, atau dibatalkan otomatis saat tutup shift, when layar
  pelanggan memuat, then nomornya tidak tampil di kolom mana pun. Nomor tampil di **Sedang dibuat**
  hanya setelah item masuk dapur, dan nomor penjualan yang batal tidak dipakai ulang sebelum urutan kembali ke 1 (AC-06).
- **AC-11:** Given POS offline, when kasir menjual dan penjualan masuk antrean lokal, then struk
  tidak memuat nomor antrean, kasir melihat pesan REQ-003 AC-14 ditambah bahwa pesanan ini tidak
  memiliki nomor antrean, dan setelah sinkron penjualan itu tetap tanpa nomor serta tidak tampil di layar.
- **AC-12:** Given penjualan bernomor di Layar Dapur dan di tiket dapur (REQ-004), when kartu atau tiket
  tampil, then nomor antrean tampil paling besar di bagian atas, sebelum nama meja, *Nama pesanan*, atau
  invoice. Penjualan tanpa nomor tampil seperti sekarang.

### Layar Pesanan Siap

- **AC-13:** Given Layar terbuka dan aktif, when pelanggan melihatnya, then terlihat dua kolom
  berjudul **Sedang dibuat** dan **Siap diambil**, nama outlet, dan jam pembaruan terakhir. Kolom hanya
  memuat nomor antrean. Layar tidak pernah menampilkan nama pelanggan, *Nama pesanan*, menu, jumlah,
  harga, invoice, atau status bayar, dan respons server ke Layar pun tidak memuat data itu.
- **AC-14:** Given penjualan bernomor, when item dapurnya masuk dapur (lunas, atau langsung untuk Bayar
  Belakangan, termasuk yang belum lunas), then nomornya tampil di **Sedang dibuat** paling lambat 10
  detik kemudian, diurutkan dari yang paling lama.
- **AC-15:** Given pesanan bernomor dengan item di satu atau beberapa stasiun, when semua item yang
  belum diserahkan, dibatalkan, atau *Tidak diambil* berstatus ready di semua stasiun (tampilan **Semua stasiun**
  REQ-006 tidak mempengaruhi), then nomor pindah ke **Siap diambil** paling lambat 10 detik setelah
  *Siap* terakhir ditekan, dan selama masih ada item accepted atau preparing, nomor tetap di
  **Sedang dibuat**.
- **AC-16:** Given nomor di **Siap diambil**, when item tambahan masuk dapur (pesanan tambahan atau
  item baru yang accepted), then nomor kembali ke **Sedang dibuat** sampai semua item siap lagi.
- **AC-17:** Given nomor di **Siap diambil**, when pengguna dengan izin serah terima menekan
  *Serahkan semua* atau *Serahkan* pada item terakhir, then nomor hilang dari layar paling lambat 10
  detik kemudian. Bila sebagian item sudah diserahkan dan sisanya masih ready, nomor tetap di
  **Siap diambil**.
- **AC-18:** Given nomor di **Siap diambil** yang belum diserahkan, when batas waktu outlet lewat
  sejak *Siap* terakhir, then nomor hilang dari layar pelanggan, kartunya tetap terbuka di Layar Dapur,
  dan *Serahkan* tetap bisa ditekan. Nomor di **Sedang dibuat** yang lebih dari 2 jam sejak masuk dapur
  juga disembunyikan dari layar.
- **AC-19:** Given pesanan bernomor yang diretur (sebagian atau penuh) lewat retur penjualan, when
  retur selesai, then item yang dibatalkan tidak dihitung: nomor pindah ke **Siap diambil** bila sisa
  item sudah siap, dan nomor hilang dari layar bila semua item dibatalkan. Layar tidak menampilkan
  kata "dibatalkan".
- **AC-20:** Given shift ditutup paksa dengan item belum diserahkan (REQ-003 AC-13), when item ditandai
  *Tidak diambil*, then nomornya hilang dari layar.
- **AC-21:** Given pesanan Bayar Belakangan yang belum lunas, when item siap, then nomornya tampil
  seperti pesanan lain (layar tidak menampilkan status bayar). Kasir tetap melihat tanda belum lunas
  saat menekan *Serahkan* (REQ-003).
- **AC-22:** Given layar terbuka, when status item berubah, then layar mencerminkannya paling lambat
  10 detik kemudian dan satu layar bisa dibuka bersamaan di sampai 10 perangkat per outlet tanpa
  memperlambat checkout atau Layar Dapur.
- **AC-23:** Given bunyi menyala di pengaturan outlet dan staf sudah menekan **Nyalakan suara** di
  perangkat, when satu atau lebih nomor baru pindah ke **Siap diambil**, then layar berdentang satu kali
  dan nomor baru berkedip atau menyala terang sekitar 5 detik. Tanpa sentuhan awal, hanya kedip yang
  muncul. Layar yang baru tersambung kembali setelah lebih dari 1 menit memuat tanpa dentang.
- **AC-24:** Given layar di TV atau tablet, when pelanggan membaca dari jauh, then nomor ditampilkan
  dengan huruf sangat besar dan kontras tinggi, kolom dibedakan oleh judul dan ikon (bukan hanya
  warna), nomor yang baru siap diberi tanda tambahan selain warna, kedipan menghormati pengaturan
  *reduce motion*, dan bila nomor melebihi muatan layar, tampil maksimal 30 nomor per kolom dengan
  "+N lagi". Kolom **Siap diambil** menampilkan nomor yang paling baru siap lebih dulu.
- **AC-25:** Given Layar dibuka dengan bahasa Indonesia atau Inggris (dipilih saat Layar dibuat), when
  teks tampil, then judul kolom, pesan status, dan tombol memakai bahasa itu ("Sedang dibuat / Preparing",
  "Siap diambil / Ready for pickup"), dan semua teks baru ada di kedua bahasa.

### Akses dan ketahanan

- **AC-26:** Given permintaan ke Layar dengan token salah (tidak dikenal), dicabut, atau diganti, atau
  tanpa login, when server menerimanya, then tidak ada data nomor yang dikembalikan, halaman menampilkan
  **Layar ini sudah tidak aktif**, dan percobaan berulang dibatasi per token. Tautan Layar lain yang masih berlaku selalu membuka Layar pemiliknya di outletnya sendiri (AC-30); Layar yang menampilkan papan yang salah diperbaiki dengan membuat tautan baru (keputusan #667 BR-1, 2026-12-01). Halaman dan respons tidak
  boleh disimpan cache dan tidak boleh diindeks mesin pencari. Token Layar hanya membaca satu outlet dan
  tidak memberi akses ke bagian aplikasi lain.
- **AC-27:** Given fitur dimatikan atau outlet dinonaktifkan atau tidak lagi menjual, when Layar
  dibuka atau memuat ulang, then tampil **Layar pesanan siap dimatikan untuk outlet ini** tanpa data nomor,
  sedangkan kasir, Layar Dapur, dan struk bekerja seperti biasa.
- **AC-28:** Given koneksi layar putus, when pembaruan gagal selama 20 detik, then layar menampilkan
  **Koneksi terputus, data mungkin tidak terbaru**, meredupkan daftar, dan mencoba lagi otomatis; ketika
  koneksi pulih, layar memuat keadaan terkini sendiri tanpa muat ulang halaman.
- **AC-29:** Given dua layar atau dua pengguna aktif sekaligus, when keduanya menekan *Serahkan* atau
  membuka layar yang sama, then isi layar sama untuk semua perangkat (paling lambat 10 detik berbeda), dan
  aksi ganda ditangani REQ-003 AC-23 (hanya yang pertama tercatat).
- **AC-30:** Given Layar milik outlet A, when pesanan outlet B berubah atau kasir bekerja di beberapa
  outlet, then Layar A tidak pernah menampilkan nomor outlet B, dan penomoran satu outlet tidak
  mempengaruhi outlet lain.

### Data lama dan perubahan pengaturan

- **AC-31:** Given fitur pertama kali dirilis, when sistem berjalan, then semua outlet berstatus
  nonaktif, penjualan lama tidak mendapat nomor (tanpa backfill), dan pesanan yang sudah terbuka saat
  fitur dinyalakan tetap tanpa nomor dan tidak tampil di layar. Mengubah format, jam reset, atau
  mematikan fitur di tengah hari tidak mengubah nomor yang sudah dicetak; pesanan bernomor yang masih
  terbuka tetap muncul sampai selesai, selama fitur menyala.

<!-- Edge cases, each answered:
     offline: AC-11, decision 9                  split payment: AC-10, AC-14
     insufficient stock: tanpa penjualan, tanpa nomor (rule Stok)
     cancellation before payment: AC-10          cancellation or refund after payment: AC-19
     shift close with open work: AC-20, AC-10    failed or expired payment: AC-10
     permission denied: AC-02, AC-17, AC-26      two users at once: AC-07, AC-29
     existing data on release: AC-31             late or twice: AC-08, decision 5
     same action from another channel: AC-05 (API dan POS bernomor; QR dan meja tidak), AC-08
     another outlet: AC-30                       master data deleted or renamed: AC-26, AC-27
     number collision and daily reset: AC-06, AC-07
     outlet with kitchen off: n/a, lihat rule Pengaturan   pay-later: AC-21
     only items that skip kitchen: AC-05
     new UI text id and en: AC-25; fields where shown: Business rules, Tampilan field
     money instructions on screen: n/a, fitur tidak menyentuh uang -->

## Business rules

- **Uang:** n/a — fitur tidak menyentuh pembayaran, piutang, atau selisih kas. Layar tidak menampilkan
  status bayar. Pesanan *Belum lunas* mengikuti aturan REQ-003 untuk *Serahkan* dan tutup shift.
- **Stok:** tidak berubah. Penjualan yang ditolak karena stok kurang tidak membuat penjualan dan tidak
  mengambil nomor (nomor diambil di transaksi checkout yang sama, jadi dibatalkan bersama). Retur
  mengembalikan stok seperti REQ-003 (AC-11).
- **Siapa mendapat nomor:** penjualan POS online yang jenisnya *di tempat* atau *bawa pulang*, tanpa
  pesanan meja, dengan minimal satu item *Perlu dibuat di dapur*, di outlet yang fiturnya menyala.
  Pesanan tambahan memakai nomor asal. Penjualan offline, pesanan meja atau QR, *diantar*, atau tanpa
  item dapur tidak mendapat nomor.
- **Nomor:** berurutan per outlet per hari kerja (reset pada jam reset, waktu lokal outlet), diisi nol
  sesuai jumlah digit, dengan awalan opsional. Nomor disimpan sebagai teks yang dicetak, sehingga
  perubahan format sesudahnya tidak mengubah nomor lama, dan urutan berlanjut (A012 lalu B013 setelah
  awalan diganti; #655 Q7). Nomor unik di antara pesanan terbuka di
  outlet itu. Nomor penjualan yang batal tidak dipakai ulang sebelum urutan
  kembali ke 1. Setelah nomor tertinggi, urutan kembali ke 1 dan nomor yang masih terpakai dilewati.
  Tidak ada nomor bebas: checkout berhasil tanpa nomor (keputusan 10).
- **Pesanan siap:** tidak ada item accepted atau preparing, dan minimal satu item ready yang belum
  diserahkan. Berlaku untuk semua stasiun, pesanan asal, dan pesanan tambahan yang belum dibatalkan.
  Status ini diturunkan dari status item, tidak disimpan.
- **Keluar dari layar:** semua item diserahkan atau dibatalkan atau *Tidak diambil*, atau batas waktu
  *Siap diambil* lewat (default 15 menit sejak siap terakhir), atau 2 jam sejak masuk dapur untuk
  *Sedang dibuat* (tetap, tidak diatur).
- **Izin:** mengatur fitur dan Layar memakai `outlets-update`. Menekan *Siap* dan *Serahkan* tetap
  `dine-orders-prepare` dan `dine-orders-handover`, diatur per toko. Layar sendiri tidak memakai
  izin pengguna: aksesnya lewat token Layar (AC-26). Tidak ada izin baru.
- **Pengaturan:** per outlet, diubah pemilik atau peran berizin, default nonaktif (AC-01). Alur dapur
  tidak punya pengaturan nyala atau mati per outlet: outlet yang tidak menandai produk *Perlu dibuat di
  dapur* tidak pernah mendapat nomor.
- **Tampilan field baru:** nomor antrean tampil di layar kasir, struk thermal, detail penjualan,
  daftar penjualan (kolom atau pencarian), Layar Dapur, dan tiket dapur. Tidak tampil di struk A4, invoice
  publik, portal, dan ekspor penjualan (default, lihat Q5). Audit log hanya mencatat perubahan
  pengaturan dan Layar, bukan nomor, dan tidak pernah menyimpan token Layar atau data pelanggan.

## Non-functional requirements

- **Speed:** nomor pindah ke **Siap diambil** paling lambat 10 detik setelah *Siap* terakhir
  (polling 5 detik, sama dengan Layar Dapur). Memberi nomor tidak menambah waktu checkout yang
  terasa (kunci nomor hanya selama pengambilan nomor, bukan selama checkout). Sampai 10 Layar per outlet
  membaca bersamaan tanpa memperlambat Layar Dapur, dengan respons kecil (hanya nomor dan status).
- **Reliability:** layar membaca keadaan, bukan kejadian: kehilangan atau pengulangan pembaruan tidak
  menyebabkan nomor yang salah. Setelah koneksi putus, layar mencoba lagi otomatis dengan jeda
  bertahap sampai 30 detik, menampilkan peringatan setelah 20 detik, dan memuat keadaan terkini saat
  pulih. Tab yang berjalan lama (satu hari kerja) tidak membesar memorinya. Nomor tidak pernah kembar atau
  hilang karena dua kasir bersamaan.
- **Security:** Layar memakai token acak panjang per Layar yang disimpan sebagai hash dan hanya tampil
  sekali; bisa dicabut dan dibuat ulang; terbatas pada satu outlet; hanya memuat nomor, status
  tampil, nama outlet, dan jam; dibatasi laju per token; tanpa cache dan tanpa indeks mesin pencari. Tidak
  ada login kasir di TV. Pengaturan dan Layar dikelola dengan izin dan dicek di server.
- **Audit:** perubahan pengaturan fitur (nilai lama dan baru), pembuatan, pencabutan, dan
  pembuatan ulang tautan Layar (siapa, kapan, outlet, Layar). Tanpa token, tanpa data pelanggan.
  Pemberian nomor dan pindah kolom tidak diaudit (turunan dari penjualan dan status item yang
  sudah punya jejak).
- **Language and accessibility:** Indonesia dan Inggris untuk semua teks baru (layar, pengaturan,
  struk memakai label "Nomor antrean" / "Queue number"). Nomor sangat besar dan kontras tinggi
  (minimal 7:1), kolom dibedakan oleh judul dan ikon, bukan hanya warna, nomor baru ditandai selain
  warna, kedip menghormati *reduce motion*, dan perubahan dibacakan ke pembaca layar lewat wilayah
  `aria-live` yang sopan. Tombol pengaturan cukup besar untuk layar sentuh.

## Data and integrations

- **Data:** penjualan (`transactions`) mendapat nomor antrean tersimpan (nilai urut, teks cetak, dan
  tanggal kerja outlet), kosong untuk data lama. Penghitung nomor per outlet per hari (baru). Tabel Layar
  per outlet (baru): nama, hash token, bahasa, status, waktu terakhir terhubung (diperbarui paling sering
  sekali per menit), pembuat. Pengaturan per outlet memakai `Setting::setForOutlet` seperti
  `pay_later_enabled`: fitur, awalan, digit, jam reset, batas waktu, bunyi. Kolom **Sedang dibuat**
  dan **Siap diambil** diturunkan dari `kitchen_items` (status, stasiun) dan penjualan induk
  (`parent_transaction_id`). Tidak ada data baru dari pelanggan.
- **Nilai awal data lama:** fitur nonaktif untuk semua outlet; tanpa backfill nomor; Layar kosong
  sampai pemilik membuat.
- **Integrations:** tidak ada integrasi baru dan tidak ada layanan berbayar. Bunyi memakai satu berkas
  audio bawaan aplikasi, bukan suara sintetis. Struk memakai jalur cetak thermal yang sudah ada
  (`ThermalReceipt.jsx`).

## Success metrics

- **Cakupan nomor:** penjualan eligible (online, kasir, di tempat atau bawa pulang, ada item dapur)
  yang punya nomor ÷ semua penjualan eligible, per outlet yang menyalakan fitur, per minggu (waktu
  lokal outlet). Target 100%. Sumber: `transactions` dan `kitchen_items`.
- **Waktu siap sampai diserahkan:** median `served_at` terakhir dikurangi `ready_at` terakhir per
  pesanan bernomor, per outlet per bulan. Baseline bulan pertama setelah rilis; turun berarti
  pelanggan lebih cepat mengambil. Sumber: `kitchen_items`.
- **Pesanan keluar karena batas waktu:** pesanan bernomor yang tidak diserahkan dalam batas waktu
  ÷ semua pesanan bernomor yang siap, per outlet per minggu. Sinyal staf lupa menekan *Serahkan*
  (jangan ditekan di atas 10% bulan kedua). Sumber: `kitchen_items`.
- **Layar terhubung:** persentase jam buka outlet dengan minimal satu Layar terhubung (terakhir
  terhubung kurang dari 2 menit), per outlet per minggu. Sumber: waktu terakhir terhubung Layar.
  Latency 10 detik diuji sebagai e2e per rilis, bukan metrik berjalan.

## Out of scope

- Memanggil nama pelanggan, menampilkan nama, menu, atau harga di layar.
- Notifikasi WA, SMS, atau push ke ponsel pelanggan.
- Suara yang menyebut nomor (text-to-speech) atau rekaman suara selain satu dentang.
- Nomor antrean untuk pesanan meja, QR meja, atau *diantar*; halaman status pelanggan (REQ-005) tidak berubah.
- Nomor untuk penjualan offline (ditinjau bila terlalu sering terjadi, Q1).
- Layar per stasiun dapur atau layar berbeda isi per Layar (semua Layar satu outlet menampilkan isi sama).
- Pemesanan ulang atau pembayaran lewat layar, iklan atau promosi di layar, tema atau logo kustom.
- Aplikasi TV khusus, pemasangan kios, atau perangkat keras tambahan.

## Risks and assumptions

| Risk | Impact | Mitigation |
|---|---|---|
| Staf dapur lupa menekan *Siap* atau *Serahkan* | Nomor tertahan di *Sedang dibuat* atau menumpuk di *Siap diambil* | Batas waktu *Siap diambil*, batas tampil 2 jam, metrik pesanan keluar karena batas waktu, *Semua siap* dan *Serahkan semua* |
| Satu stasiun tidak dijaga | Pesanan campuran tidak pernah siap | Aturan pesanan siap = semua stasiun (keputusan 4); batas tampil 2 jam; Layar Dapur **Semua stasiun** menunjukkan item yang tertinggal |
| Tautan Layar tersebar | Orang luar melihat nomor antrean | Hanya nomor yang terlihat (tanpa data pelanggan); pemilik mencabut atau membuat ulang tautan |
| Browser TV tidur atau memblokir bunyi | Pelanggan tidak mendengar dentang | Tombol **Nyalakan suara**; kedip tetap muncul; layar menjaga perangkat tetap menyala (Wake Lock) bila didukung |
| Penjualan offline tanpa nomor | Pelanggan menunggu tanpa nomor | Pesan kasir REQ-003 AC-14 dan penyampaian langsung; ditinjau bila sering (Q1) |
| Nomor berulang setelah reset atau putaran | Dua pelanggan memegang nomor sama | Nomor unik di antara pesanan terbuka (keputusan 10) |
| Banyak Layar mempolling server | Server lambat saat ramai | Respons kecil, satu pembacaan per polling, batas 10 Layar per outlet; Tech Lead memilih cara (Q4) |
| Pelanggan mengira nomor yang belum tampil sudah antre | Mengerubuti kasir | Nomor tampil saat item masuk dapur (setelah lunas); kasir menunggu lunas dulu |

- [asumsi] Waktu lokal outlet sama dengan zona waktu aplikasi (satu zona per instalasi, `config/app.php`).
- [asumsi] Satu pelanggan satu struk: nomor ada di struk thermal; pelanggan tanpa struk bertanya ke kasir.
- [asumsi] Outlet yang memakai fitur ini sudah menandai produk *Perlu dibuat di dapur* dan memakai Layar Dapur.
- [asumsi] TV atau tablet memakai browser modern dengan HTTPS dan akses internet stabil.
- [asumsi] Cakupan 800 sampai 1.500 baris per tiket tercapai dengan memakai ulang pola Layar Dapur,
  pengaturan outlet, dan audit log.

## Open questions

- **Q1:** **Dijawab business, 2026-12-01: default diterima.** Apakah penjualan offline boleh tetap tanpa nomor? — decides: business. Default: ya, tanpa
  nomor dan tidak di layar (keputusan 9); ditinjau bila metrik menunjukkan banyak penjualan offline di
  outlet yang memakai fitur ini.
- **Q2:** **Dijawab business, 2026-12-01: default diterima.** Apakah pesanan *diantar* ikut mendapat nomor? — decides: business. Default: tidak
  (pelanggan tidak menunggu di kasir).
- **Q3:** **Default dipakai sampai Tech Lead memutuskan saat plan T1/T2.** Bagaimana Layar mendapat akses: tautan bertoken acak panjang atau kode pasangan pendek yang
  diketik di TV? — decides: Tech Lead. Default: tautan bertoken (disalin ke perangkat), dengan token
  disimpan sebagai hash dan sekali tampil; kode pasangan menjadi tiket tersendiri bila mengetik tautan di TV
  terlalu menyulitkan.
- **Q4:** **Default dipakai sampai Tech Lead memutuskan saat plan T1/T2.** Pembaruan layar lewat polling 5 detik atau lewat koneksi terus-menerus (SSE atau WebSocket)?
  — decides: Tech Lead. Default: polling 5 detik, tanpa infrastruktur baru (sama dengan Layar Dapur);
  koneksi terus-menerus hanya bila beban polling terbukti bermasalah.
- **Q5:** **Dijawab business, 2026-12-01: default diterima.** Apakah nomor antrean ikut di ekspor penjualan dan struk A4? — decides: business. Default:
  tidak di A4, invoice publik, dan portal; kolom di ekspor ditambahkan hanya bila diminta.
- **Q6:** **Dijawab business, 2026-12-01: default diterima.** Apakah default jam reset 00:00 cocok untuk outlet yang buka lewat tengah malam? — decides:
  business. Default: 00:00 diatur per outlet, dan nomor yang masih terbuka tidak pernah ditimpa
  (keputusan 10), jadi tidak ada tabrakan.
- **Q7:** **Dijawab business, 2026-12-01: default diterima.** Apakah batas waktu *Siap diambil* 15 menit dan batas tampil *Sedang dibuat* 2 jam
  sudah tepat? — decides: business. Default: 15 menit (bisa diatur) dan 2 jam (tetap).
- **Q8:** **Default dipakai sampai Tech Lead memutuskan saat plan T1/T2.** Apakah jumlah maksimal 10 Layar per outlet dan 30 nomor per kolom cukup? — decides: Tech
  Lead (beban) bersama business (tata letak). Default: 10 Layar dan 30 nomor per kolom dengan
  "+N lagi".

## Usulan pemecahan tiket

Tiga tiket, masing-masing satu perjalanan utuh, sekitar 800 sampai 1.500 baris (termasuk tes).
Urutan: T1 sebelum T2 dan T3; T3 bisa digabung ke T2 bila hasilnya kecil.

1. **T1. Nomor antrean di kasir** (J1 langkah 1 sampai 2, J2, J3 langkah 1) — AC-01, AC-02, AC-04
   sampai AC-12, AC-31 (bagian format dan data lama). Pengaturan outlet (nyala, format, reset, batas
   waktu, bunyi) dengan audit, penghitung nomor bebas tabrakan di checkout (web dan API; sinkron
   offline tidak memberi nomor), tampil di struk thermal, detail dan daftar penjualan, kartu dan tiket dapur. Migrasi:
   kolom di `transactions` dan tabel penghitung.
2. **T2. Layar Pesanan Siap: akses dan status** (J1 langkah 3 sampai 5, J3 langkah 2 sampai 5, J4, J5
   langkah 3 sampai 4, J6) — AC-03, AC-13 sampai AC-22, AC-26, AC-27, AC-29, AC-30, AC-31 (nomor tetap
   terbuka setelah perubahan). Tabel dan tautan Layar (buat, cabut, buat ulang) dengan audit, halaman
   publik dan pembacaan keadaan dari `kitchen_items`, aturan pesanan siap semua stasiun, batas waktu,
   batas laju dan keamanan, tes e2e per AC.
3. **T3. Layar Pesanan Siap: kenyamanan dan ketahanan** (J4 langkah 2, J5 langkah 1 sampai 2) —
   AC-23, AC-24, AC-25, AC-28. Dentang dan kedip (nyalakan suara, tanpa *reduce motion*), tata letak
   besar dan aksesibel, bahasa Indonesia dan Inggris, deteksi koneksi putus, percobaan ulang, dan Wake
   Lock. Bisa digabung ke T2 bila ukurannya di bawah sekitar 600 baris.

## Delivered by

<!-- Issues and PRs, filled in as work ships. -->

- **Done 2026-12-18:** every issue naming this item is closed as completed, none is open. Issues: #652, #654, #655, #656, #657, #667, #668, #670, #678. Merged PRs whose body names it: #653, #669, #680, #683, #684, #703, #720, #722, #723, #724.
